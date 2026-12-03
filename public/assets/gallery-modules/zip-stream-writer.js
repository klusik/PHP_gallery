/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/zip-stream-writer.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Writes standards-compliant stored ZIP archives incrementally without retaining file payloads.
 *
 * Responsibilities:
 *   - Emit local headers, data descriptors, central directory records, and ZIP64 metadata
 *   - Calculate CRC-32 incrementally while source bytes are streamed
 *   - Keep archive offsets as BigInt values so files above classic ZIP limits remain valid
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

/**
 * Maximum classic ZIP32 field value, used as the ZIP64 sentinel/boundary.
 * @type {bigint}
 * Type: bigint. Units: bytes or unsigned field value, by use.
 * Scope: ZIP record encoding and ZIP64 boundary selection in this module.
 * Consumers: local/central headers, descriptors, end records and boundary checks.
 * Rationale: classic ZIP fields reserve this all-ones value to signal ZIP64 data.
 */
const ZIP32_MAX = 0xffffffffn;
/**
 * Maximum classic ZIP16 field value and ZIP64 entry-count boundary.
 * @type {number}
 * Type: number. Units: entries or unsigned 16-bit field value, by use.
 * Scope: ZIP record encoding and archive entry-count boundary in this module.
 * Consumers: central-directory count fields and ZIP64 selection.
 * Rationale: classic ZIP16 values cannot represent counts at this boundary.
 */
const ZIP16_MAX = 0xffff;
/**
 * ZIP general-purpose flags for UTF-8 names and trailing data descriptors.
 * @type {number}
 * Type: number. Units: ZIP flag bits.
 * Scope: local and central records for every entry written here.
 * Consumers: localHeader() and centralDirectoryHeader().
 * Rationale: identify UTF-8 names and permit CRC/size values after streamed data.
 */
const UTF8_DATA_DESCRIPTOR_FLAGS = 0x0808;
/**
 * ZIP method identifier for stored, uncompressed entries.
 * @type {number}
 * Type: number. Units: ZIP compression method identifier.
 * Scope: all file entries emitted by this stored-method writer.
 * Consumers: localHeader() and centralDirectoryHeader().
 * Rationale: stream source bytes unchanged without compression or payload buffering.
 */
const STORED_METHOD = 0;
/**
 * Minimum ZIP version required for classic records emitted by this writer.
 * @type {number}
 * Type: number. Units: ZIP version, hundredths.
 * Scope: version fields of classic local and central records.
 * Consumers: localHeader() and centralDirectoryHeader().
 * Rationale: identify the classic feature set used by stored entries and descriptors.
 */
const VERSION_CLASSIC = 20;
/**
 * Minimum ZIP version required for ZIP64 records emitted by this writer.
 * @type {number}
 * Type: number. Units: ZIP version, hundredths.
 * Scope: ZIP64 local, central, and end records.
 * Consumers: localHeader(), centralDirectoryHeader(), and ZIP64 end records.
 * Rationale: mark records that use ZIP64 size, offset, or count fields.
 */
const VERSION_ZIP64 = 45;

/**
 * Lookup table for the reflected CRC-32 polynomial used by ZIP.
 * @type {Uint32Array}
 * Type: Uint32Array.
 * Units: 256 precomputed unsigned accumulator updates, one per byte value.
 * Scope: CRC-32 updates for every streamed ZIP entry in this writer.
 * Consumers: crc32Update().
 * Rationale: avoid recalculating the eight polynomial steps for every source byte.
 * Value: table generated for the reflected ZIP polynomial 0xedb88320.
 */
const CRC32_TABLE = (() => {
    const table = new Uint32Array(256);
    for (let i = 0; i < 256; i += 1) {
        let value = i;
        for (let bit = 0; bit < 8; bit += 1) {
            value = (value & 1) !== 0 ? (0xedb88320 ^ (value >>> 1)) : (value >>> 1);
        }
        table[i] = value >>> 0;
    }
    return table;
})();

/**
 * Update an unfinalized ZIP CRC-32 state with a byte sequence.
 * @param {number} crc Unsigned CRC-32 accumulator before this chunk.
 * @param {Uint8Array} bytes Chunk whose bytes are folded into the accumulator.
 * @returns {number} Unsigned, still-unfinalized CRC-32 accumulator.
 */
function crc32Update(crc, bytes) {
    let value = crc >>> 0;
    for (let i = 0; i < bytes.length; i += 1) {
        value = CRC32_TABLE[(value ^ bytes[i]) & 0xff] ^ (value >>> 8);
    }
    return value >>> 0;
}

/**
 * Store an unsigned 16-bit ZIP field in little-endian byte order.
 * @param {DataView} view Destination record view.
 * @param {number} offset Byte offset of the field in the view.
 * @param {number|bigint|string} value Integer field value convertible to Number.
 * @returns {void} Writes the field into the supplied view.
 */
function writeUint16(view, offset, value) {
    view.setUint16(offset, Number(value), true);
}

/**
 * Store the low 32 bits of an integer ZIP field in little-endian order.
 * @param {DataView} view Destination record view.
 * @param {number} offset Byte offset of the field in the view.
 * @param {number|bigint|string} value Integer value converted to BigInt and masked.
 * @returns {void} Writes the low 32 bits into the supplied view.
 */
function writeUint32(view, offset, value) {
    view.setUint32(offset, Number(BigInt(value) & ZIP32_MAX), true);
}

/**
 * Store the low 64 bits of an integer ZIP field in little-endian order.
 * @param {DataView} view Destination record view.
 * @param {number} offset Byte offset of the field in the view.
 * @param {number|bigint|string} value Integer value converted to BigInt.
 * @returns {void} Writes the low and high 32-bit words into the supplied view.
 */
function writeUint64(view, offset, value) {
    let remaining = BigInt(value);
    view.setUint32(offset, Number(remaining & ZIP32_MAX), true);
    remaining >>= 32n;
    view.setUint32(offset + 4, Number(remaining & ZIP32_MAX), true);
}

/**
 * Concatenate byte arrays into one newly allocated byte array.
 * @param {...Uint8Array} parts Ordered byte arrays to copy.
 * @returns {Uint8Array} A new array containing every input byte in order.
 */
function concatBytes(...parts) {
    const total = parts.reduce((sum, part) => sum + part.length, 0);
    const result = new Uint8Array(total);
    let offset = 0;
    for (const part of parts) {
        result.set(part, offset);
        offset += part.length;
    }
    return result;
}

/**
 * Encode a local Date as the two DOS date/time fields used by ZIP records.
 * @param {Date} [date=new Date()] Local date to encode; years are clamped to ZIP's range.
 * @returns {{time:number,date:number}} Packed DOS time and date field values.
 */
function dosDateTime(date = new Date()) {
    const year = Math.min(2107, Math.max(1980, date.getFullYear()));
    const month = date.getMonth() + 1;
    const day = date.getDate();
    const hours = date.getHours();
    const minutes = date.getMinutes();
    const seconds = Math.floor(date.getSeconds() / 2);
    return {
        time: (hours << 11) | (minutes << 5) | seconds,
        date: ((year - 1980) << 9) | (month << 5) | day,
    };
}

/**
 * Encode ordered 64-bit values as a ZIP64 extended-information extra field.
 * @param {Array<number|bigint|string>} values Integer values in ZIP field order.
 * @returns {Uint8Array} Extra-field header and little-endian 64-bit payload.
 */
function zip64Extra(values) {
    const payloadLength = values.length * 8;
    const bytes = new Uint8Array(4 + payloadLength);
    const view = new DataView(bytes.buffer);
    writeUint16(view, 0, 0x0001);
    writeUint16(view, 2, payloadLength);
    values.forEach((value, index) => writeUint64(view, 4 + index * 8, value));
    return bytes;
}

/**
 * Build a local file header and optional ZIP64 size extra field.
 * @param {Uint8Array} nameBytes UTF-8 encoded safe entry name.
 * @param {bigint} expectedSize Declared uncompressed size used to select ZIP64.
 * @param {{time:number,date:number}} dateParts Packed DOS time/date values.
 * @returns {{bytes:Uint8Array,zip64:boolean}} Header bytes and whether ZIP64 sizes are required.
 */
function localHeader(nameBytes, expectedSize, dateParts) {
    const zip64 = expectedSize >= ZIP32_MAX;
    const extra = zip64 ? zip64Extra([expectedSize, expectedSize]) : new Uint8Array(0);
    const bytes = new Uint8Array(30);
    const view = new DataView(bytes.buffer);
    writeUint32(view, 0, 0x04034b50);
    writeUint16(view, 4, zip64 ? VERSION_ZIP64 : VERSION_CLASSIC);
    writeUint16(view, 6, UTF8_DATA_DESCRIPTOR_FLAGS);
    writeUint16(view, 8, STORED_METHOD);
    writeUint16(view, 10, dateParts.time);
    writeUint16(view, 12, dateParts.date);
    writeUint32(view, 14, 0);
    writeUint32(view, 18, zip64 ? ZIP32_MAX : 0);
    writeUint32(view, 22, zip64 ? ZIP32_MAX : 0);
    writeUint16(view, 26, nameBytes.length);
    writeUint16(view, 28, extra.length);
    return {bytes: concatBytes(bytes, nameBytes, extra), zip64};
}

/**
 * Build a data descriptor containing the finalized CRC and file sizes.
 * @param {number} crc Final unsigned CRC-32 value.
 * @param {bigint} size Actual uncompressed size.
 * @param {boolean} zip64 Whether sizes use ZIP64 64-bit fields.
 * @returns {Uint8Array} Little-endian descriptor record.
 */
function dataDescriptor(crc, size, zip64) {
    const bytes = new Uint8Array(zip64 ? 24 : 16);
    const view = new DataView(bytes.buffer);
    writeUint32(view, 0, 0x08074b50);
    writeUint32(view, 4, crc >>> 0);
    if (zip64) {
        writeUint64(view, 8, size);
        writeUint64(view, 16, size);
    } else {
        writeUint32(view, 8, size);
        writeUint32(view, 12, size);
    }
    return bytes;
}

/**
 * Build a central-directory record with ZIP64 extras when size or offset requires them.
 * @param {{size:bigint,offset:bigint,crc:number,nameBytes:Uint8Array,time:number,date:number}} entry Completed entry metadata.
 * @returns {Uint8Array} Central-directory header, name, and optional ZIP64 extra field.
 */
function centralDirectoryHeader(entry) {
    const needsSize64 = entry.size >= ZIP32_MAX;
    const needsOffset64 = entry.offset >= ZIP32_MAX;
    const extraValues = [];
    if (needsSize64) {
        extraValues.push(entry.size, entry.size);
    }
    if (needsOffset64) {
        extraValues.push(entry.offset);
    }
    const extra = extraValues.length > 0 ? zip64Extra(extraValues) : new Uint8Array(0);
    const bytes = new Uint8Array(46);
    const view = new DataView(bytes.buffer);
    writeUint32(view, 0, 0x02014b50);
    writeUint16(view, 4, VERSION_ZIP64);
    writeUint16(view, 6, (needsSize64 || needsOffset64) ? VERSION_ZIP64 : VERSION_CLASSIC);
    writeUint16(view, 8, UTF8_DATA_DESCRIPTOR_FLAGS);
    writeUint16(view, 10, STORED_METHOD);
    writeUint16(view, 12, entry.time);
    writeUint16(view, 14, entry.date);
    writeUint32(view, 16, entry.crc);
    writeUint32(view, 20, needsSize64 ? ZIP32_MAX : entry.size);
    writeUint32(view, 24, needsSize64 ? ZIP32_MAX : entry.size);
    writeUint16(view, 28, entry.nameBytes.length);
    writeUint16(view, 30, extra.length);
    writeUint16(view, 32, 0);
    writeUint16(view, 34, 0);
    writeUint16(view, 36, 0);
    writeUint32(view, 38, 0);
    writeUint32(view, 42, needsOffset64 ? ZIP32_MAX : entry.offset);
    return concatBytes(bytes, entry.nameBytes, extra);
}

/**
 * Build the ZIP64 end-of-central-directory record.
 * @param {bigint} entryCount Number of completed archive entries.
 * @param {bigint} centralSize Byte size of the central directory.
 * @param {bigint} centralOffset Byte offset where the central directory begins.
 * @returns {Uint8Array} ZIP64 end-of-central-directory record bytes.
 */
function zip64EndOfCentralDirectory(entryCount, centralSize, centralOffset) {
    const bytes = new Uint8Array(56);
    const view = new DataView(bytes.buffer);
    writeUint32(view, 0, 0x06064b50);
    writeUint64(view, 4, 44n);
    writeUint16(view, 12, VERSION_ZIP64);
    writeUint16(view, 14, VERSION_ZIP64);
    writeUint32(view, 16, 0);
    writeUint32(view, 20, 0);
    writeUint64(view, 24, entryCount);
    writeUint64(view, 32, entryCount);
    writeUint64(view, 40, centralSize);
    writeUint64(view, 48, centralOffset);
    return bytes;
}

/**
 * Build the locator pointing to the ZIP64 end-of-central-directory record.
 * @param {bigint} zip64EocdOffset Byte offset of the ZIP64 end record.
 * @returns {Uint8Array} ZIP64 locator record bytes.
 */
function zip64Locator(zip64EocdOffset) {
    const bytes = new Uint8Array(20);
    const view = new DataView(bytes.buffer);
    writeUint32(view, 0, 0x07064b50);
    writeUint32(view, 4, 0);
    writeUint64(view, 8, zip64EocdOffset);
    writeUint32(view, 16, 1);
    return bytes;
}

/**
 * Build the classic end-of-central-directory record, using sentinels for ZIP64.
 * @param {bigint} entryCount Number of completed archive entries.
 * @param {bigint} centralSize Byte size of the central directory.
 * @param {bigint} centralOffset Byte offset where the central directory begins.
 * @param {boolean} useZip64 Whether classic fields must contain ZIP64 sentinels.
 * @returns {Uint8Array} Classic end-of-central-directory record bytes.
 */
function endOfCentralDirectory(entryCount, centralSize, centralOffset, useZip64) {
    const bytes = new Uint8Array(22);
    const view = new DataView(bytes.buffer);
    writeUint32(view, 0, 0x06054b50);
    writeUint16(view, 4, 0);
    writeUint16(view, 6, 0);
    writeUint16(view, 8, useZip64 ? ZIP16_MAX : entryCount);
    writeUint16(view, 10, useZip64 ? ZIP16_MAX : entryCount);
    writeUint32(view, 12, useZip64 ? ZIP32_MAX : centralSize);
    writeUint32(view, 16, useZip64 ? ZIP32_MAX : centralOffset);
    writeUint16(view, 20, 0);
    return bytes;
}

/**
 * Decide whether ZIP64 records are needed for archive totals or any entry.
 * @param {number|bigint|string} entryCount Number of archive entries.
 * @param {number|bigint|string} centralSize Central-directory byte size.
 * @param {number|bigint|string} centralOffset Central-directory byte offset.
 * @param {Array<{size:number|bigint|string,offset:number|bigint|string}>} entries Completed entry sizes and local-header offsets; defaults to an empty list.
 * @returns {boolean} True when classic count, size, offset, or entry fields overflow.
 */
export function zip64RequiredForArchive(entryCount, centralSize, centralOffset, entries = []) {
    return BigInt(entryCount) >= BigInt(ZIP16_MAX)
        || BigInt(centralSize) >= ZIP32_MAX
        || BigInt(centralOffset) >= ZIP32_MAX
        || entries.some((entry) => BigInt(entry.size) >= ZIP32_MAX || BigInt(entry.offset) >= ZIP32_MAX);
}

/**
 * Incrementally write stored ZIP entries and their directory records to a sink.
 * @class
 */
export class ZipStreamWriter {
    /**
     * Create a writer for an asynchronous or synchronous byte sink.
     * @param {{write:function(Uint8Array): (void|Promise<void>)}} sink Destination that accepts each complete ZIP byte chunk.
     * @returns {ZipStreamWriter} The initialized ZIP writer.
     * @throws {TypeError} If the sink does not expose a callable write method.
     */
    constructor(sink) {
        if (!sink || typeof sink.write !== 'function') {
            throw new TypeError('ZIP sink must provide write(Uint8Array).');
        }
        this.sink = sink;
        this.offset = 0n;
        this.entries = [];
        this.closed = false;
        this.encoder = new TextEncoder();
    }

    /**
     * Write one byte sequence and advance the archive offset after sink completion.
     * @param {Uint8Array|ArrayBuffer|ArrayLike<number>} bytes Bytes to append.
     * @returns {Promise<void>} Resolves after the sink accepts the bytes.
     * @throws {Error} Rejects if the sink's write operation rejects or throws.
     */
    async write(bytes) {
        if (!(bytes instanceof Uint8Array)) {
            bytes = new Uint8Array(bytes);
        }
        await this.sink.write(bytes);
        this.offset += BigInt(bytes.byteLength);
    }

    /**
     * Stream one declared-size file into the archive and record its metadata.
     * @param {string} name Relative ZIP entry path; absolute, empty, dot, traversal, control-character, backslash, colon, and overlong UTF-8 names are rejected.
     * @param {number|bigint|string} expectedSize Declared nonnegative source byte count.
     * @param {ReadableStream<Uint8Array>} readable Response body stream to consume.
     * @param {function(number):void|null} [onChunk=null] Optional callback receiving each written chunk's byte length.
     * @returns {Promise<void>} Resolves after the complete file and descriptor are written and its entry metadata is recorded.
     * @throws {Error} Rejects for a finalized writer, invalid stream/name/size, size mismatch, overrun, or sink/reader failure.
     */
    async addReadable(name, expectedSize, readable, onChunk = null) {
        if (this.closed) {
            throw new Error('ZIP writer is already finalized.');
        }
        if (!readable || typeof readable.getReader !== 'function') {
            throw new Error('Response body streaming is not available.');
        }
        const size = BigInt(expectedSize);
        if (size < 0n) {
            throw new Error('Invalid expected file size.');
        }
        const parts = String(name).split('/');
        if (String(name).startsWith('/')
            || String(name).includes('\\')
            || String(name).includes(':')
            || /[\u0000-\u001f\u007f]/u.test(String(name))
            || parts.some((part) => part === '' || part === '.' || part === '..')) {
            throw new Error('ZIP entry name is unsafe.');
        }
        const nameBytes = this.encoder.encode(String(name));
        if (nameBytes.length === 0 || nameBytes.length > 0xffff) {
            throw new Error('ZIP entry name is invalid or too long.');
        }
        const startedAt = this.offset;
        const dateParts = dosDateTime();
        const header = localHeader(nameBytes, size, dateParts);
        await this.write(header.bytes);

        let actualSize = 0n;
        let crc = 0xffffffff;
        const reader = readable.getReader();
        try {
            while (true) {
                const {done, value} = await reader.read();
                if (done) {
                    break;
                }
                const bytes = value instanceof Uint8Array ? value : new Uint8Array(value);
                actualSize += BigInt(bytes.byteLength);
                if (actualSize > size) {
                    throw new Error('Downloaded file exceeded the declared size.');
                }
                crc = crc32Update(crc, bytes);
                await this.write(bytes);
                if (typeof onChunk === 'function') {
                    onChunk(bytes.byteLength);
                }
            }
        } finally {
            reader.releaseLock();
        }
        if (actualSize !== size) {
            throw new Error('Downloaded file length did not match the manifest.');
        }
        crc = (crc ^ 0xffffffff) >>> 0;
        await this.write(dataDescriptor(crc, actualSize, header.zip64));
        this.entries.push({
            nameBytes,
            size: actualSize,
            crc,
            offset: startedAt,
            time: dateParts.time,
            date: dateParts.date,
        });
    }

    /**
     * Write central-directory and end records, then mark the writer finalized.
     * @returns {Promise<void>} Resolves after all directory records are accepted; repeated calls after success are no-ops.
     * @throws {Error} Rejects if a sink write fails while finalizing.
     */
    async finalize() {
        if (this.closed) {
            return;
        }
        const centralOffset = this.offset;
        for (const entry of this.entries) {
            await this.write(centralDirectoryHeader(entry));
        }
        const centralSize = this.offset - centralOffset;
        const entryCount = BigInt(this.entries.length);
        const useZip64 = zip64RequiredForArchive(entryCount, centralSize, centralOffset, this.entries);
        if (useZip64) {
            const zip64EocdOffset = this.offset;
            await this.write(zip64EndOfCentralDirectory(entryCount, centralSize, centralOffset));
            await this.write(zip64Locator(zip64EocdOffset));
        }
        await this.write(endOfCentralDirectory(entryCount, centralSize, centralOffset, useZip64));
        this.closed = true;
    }
}

/**
 * Calculate the finalized ZIP CRC-32 value for one complete byte array.
 * @param {Uint8Array} bytes Complete input bytes.
 * @returns {number} Unsigned finalized CRC-32 value.
 */
export function crc32ForBytes(bytes) {
    return (crc32Update(0xffffffff, bytes) ^ 0xffffffff) >>> 0;
}
