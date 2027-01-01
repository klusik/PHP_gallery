/**
 * Project: PHP Gallery
 * Module Type: Regression Test
 * Purpose: Verify browser ZIP archive construction.
 * Responsibilities:
 *   - Check entry metadata, byte layout and archive completion.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/gallery_download_zip_test.mjs
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 */
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import crypto from 'node:crypto';
import {ZipStreamWriter, crc32ForBytes, zip64RequiredForArchive} from '../public/assets/gallery-modules/zip-stream-writer.js';

const output = process.argv[2];
if (!output) throw new Error('Output ZIP path required.');

/**
 * Small default chunk size for the deterministic readable stream fixture.
 * Type: number.
 * Units: bytes per stream pull.
 * Scope: default source chunking in this ZIP writer regression test.
 * Consumers: readable().
 * Rationale: exercise multi-pull ZIP streaming with tiny source chunks. Value: 3.
 */
const ZIP_FIXTURE_DEFAULT_READ_CHUNK_BYTES = 3;

/** Collect streamed ZIP bytes for deterministic archive assertions. */
class FileSink {
    /**
     * Store the output file handle used for streamed ZIP chunks.
     * @param {import('node:fs/promises').FileHandle} handle Open archive destination.
     * @returns {void} Initializes the sink around the supplied file handle.
     */
    constructor(handle) { this.handle = handle; }
    /**
     * Write one byte chunk to the underlying output file.
     * @param {Uint8Array} bytes Chunk emitted by the ZIP stream writer.
     * @returns {Promise<void>} Resolves after the file handle accepts the chunk.
     */
    async write(bytes) { await this.handle.write(bytes); }
}

/**
 * Create a readable byte stream split into fixed-size chunks.
 * @param {Uint8Array} bytes Source bytes yielded without modification.
 * @param {number} chunkSize Maximum number of bytes enqueued per pull; defaults to the small fixture chunk policy.
 * @returns {ReadableStream<Uint8Array>} Stream yielding ordered slices of the source.
 */
function readable(bytes, chunkSize = ZIP_FIXTURE_DEFAULT_READ_CHUNK_BYTES) {
    let offset = 0;
    return new ReadableStream({
        /**
         * Enqueue the next configured byte chunk or close at end of input.
         * @param {ReadableStreamDefaultController<Uint8Array>} controller Stream controller supplied by the platform.
         * @returns {void} Enqueues one slice or closes the stream.
         */
        pull(controller) {
            if (offset >= bytes.length) {
                controller.close();
                return;
            }
            const end = Math.min(bytes.length, offset + chunkSize);
            controller.enqueue(bytes.slice(offset, end));
            offset = end;
        },
    });
}

// The CRC-32 check vector has nine bytes, emitted by readable() in three pulls.
const crcVectorBytes = new TextEncoder().encode('123456789');
const expectedVectorCrc = 0xcbf43926;

const fixtures = [
    ['folder/crc-vector.txt', crcVectorBytes],
    ['folder/hello.txt', new TextEncoder().encode('hello gallery')],
    ['folder/žluťoučký.txt', new TextEncoder().encode('UTF-8 filename')],
    ['folder/duplicate.txt', new Uint8Array([0, 1, 2, 3, 4, 5])],
    ['folder/duplicate-2.txt', new Uint8Array([9, 8, 7, 6])],
];

const handle = await fs.open(output, 'w');
try {
    const writer = new ZipStreamWriter(new FileSink(handle));
    let progress = 0;
    const progressValues = [];
    for (const [name, bytes] of fixtures) {
        await writer.addReadable(name, bytes.byteLength, readable(bytes), (count) => {
            progress += count;
            progressValues.push(progress);
        });
    }
    await writer.finalize();
    const expectedProgress = fixtures.reduce((sum, [, bytes]) => sum + bytes.length, 0);
    assert.equal(progress, expectedProgress);
    assert.deepEqual(progressValues.slice(0, 3), [3, 6, 9], 'CRC vector must span three three-byte writes');
    assert.equal(progressValues.every((value, index) => value > (progressValues[index - 1] ?? 0) && value <= expectedProgress), true);
} finally {
    await handle.close();
}

const archive = await fs.readFile(output);
// This small ZIP has a 22-byte end record with no archive comment. Its field at
// byte 16 points to the central directory, whose first entry is the CRC vector.
const endRecord = archive.length - 22;
assert.equal(archive.readUInt32LE(endRecord), 0x06054b50, 'ZIP end record signature');
const centralRecord = archive.readUInt32LE(endRecord + 16);
assert.equal(archive.readUInt32LE(centralRecord), 0x02014b50, 'ZIP central directory signature');

// The central record's byte 42 field points to the local file header. Its
// 30-byte fixed portion and two variable lengths at bytes 26 and 28 precede
// the stored payload. The descriptor follows the payload and starts with its signature.
const localRecord = archive.readUInt32LE(centralRecord + 42);
assert.equal(archive.readUInt32LE(localRecord), 0x04034b50, 'ZIP local header signature');
const payload = localRecord + 30 + archive.readUInt16LE(localRecord + 26) + archive.readUInt16LE(localRecord + 28);
const descriptor = payload + crcVectorBytes.byteLength;
assert.equal(archive.readUInt32LE(descriptor), 0x08074b50, 'ZIP data descriptor signature');
assert.equal(archive.readUInt32LE(descriptor + 4), expectedVectorCrc, 'Known CRC in ZIP data descriptor');
assert.equal(archive.readUInt32LE(centralRecord + 16), expectedVectorCrc, 'Known CRC in ZIP central directory');

assert.equal(crc32ForBytes(crcVectorBytes), expectedVectorCrc);
assert.equal(zip64RequiredForArchive(10, 1000, 500, []), false);
assert.equal(zip64RequiredForArchive(65535, 1000, 500, []), true);
assert.equal(zip64RequiredForArchive(1, 0xffffffffn, 500, []), true);
assert.equal(zip64RequiredForArchive(1, 1000, 0xffffffffn, []), true);
assert.equal(zip64RequiredForArchive(1, 1000, 500, [{size: 0xffffffffn, offset: 0n}]), true);

const hashes = Object.fromEntries(fixtures.map(([name, bytes]) => [name, crypto.createHash('sha256').update(bytes).digest('hex')]));
console.log(JSON.stringify({ok: true, hashes}));

const mismatchWriter = new ZipStreamWriter({write: async () => {}});
await assert.rejects(
    mismatchWriter.addReadable('short.bin', 5, readable(new Uint8Array([1, 2, 3, 4]))),
    /length did not match/
);

let sinkWrites = 0;
const failingSinkWriter = new ZipStreamWriter({
    write: async () => {
        sinkWrites += 1;
        if (sinkWrites === 2) throw new Error('synthetic sink failure');
    },
});
await assert.rejects(
    failingSinkWriter.addReadable('sink.bin', 4, readable(new Uint8Array([1, 2, 3, 4]), 4)),
    /synthetic sink failure/
);

/**
 * Generate a deterministic byte stream without retaining a full source buffer.
 * @param {number} totalBytes Total number of zero bytes to produce.
 * @param {number} chunkSize Maximum bytes produced by one pull.
 * @returns {ReadableStream<Uint8Array>} Stream containing the requested byte count.
 */
function generatedReadable(totalBytes, chunkSize) {
    let remaining = totalBytes;
    return new ReadableStream({
        /**
         * Enqueue the next configured byte chunk or close at end of input.
         * @param {ReadableStreamDefaultController<Uint8Array>} controller Stream controller supplied by the platform.
         * @returns {void} Enqueues one slice or closes the stream.
         */
        pull(controller) {
            if (remaining === 0) {
                controller.close();
                return;
            }
            const size = Math.min(chunkSize, remaining);
            controller.enqueue(new Uint8Array(size));
            remaining -= size;
        },
    });
}

let maxSinkWrite = 0;
let streamedBytes = 0;
const boundedWriter = new ZipStreamWriter({
    write: async (bytes) => {
        maxSinkWrite = Math.max(maxSinkWrite, bytes.byteLength);
        streamedBytes += bytes.byteLength;
    },
});
const boundedPayloadBytes = 8 * 1024 * 1024;
await boundedWriter.addReadable('bounded.bin', boundedPayloadBytes, generatedReadable(boundedPayloadBytes, 64 * 1024));
await boundedWriter.finalize();
assert.equal(maxSinkWrite <= 64 * 1024, true, 'Streaming writer should write at most the current source chunk, not the whole payload.');
assert.equal('data' in boundedWriter.entries[0] || 'bytes' in boundedWriter.entries[0], false, 'Central-directory metadata must not retain file payloads.');
assert.equal(streamedBytes > boundedPayloadBytes, true, 'ZIP framing should be emitted around the streamed payload.');
