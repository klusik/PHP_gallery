/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/chromium_watchdog_cleanup.mjs
 * Module Type: Browser Test Support
 * Purpose: Recover one owned Linux Chromium fixture after its Node owner disappears.
 * Responsibilities:
 *   - Acknowledge a private IPC lease before the browser can start.
 *   - Recover the fixture's exact process identities and original profile when the lease is lost.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {lstat, readFile, rename, rm, writeFile} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {observeChromiumLaunchGroup, recoverAbandonedChromium} from './headless_browser_fixture.mjs';

/**
 * Bound post-watchdog recovery after the outer audit already classified the child.
 * Type: integer. Units: milliseconds. Scope: one abandoned Linux fixture.
 * Consumers: recoverAbandonedChromium and profile cleanup.
 * Rationale: allow process verification and profile removal without keeping a detached worker alive indefinitely.
 */
const recoveryTimeoutMs = 8000;
const cacheRoot = fileURLToPath(new URL('../../cache/', import.meta.url)).replace(/\/$/, '');
const profile = process.argv[2] ?? '';
const directory = path.basename(profile);

if (process.platform !== 'linux' || !process.send || path.dirname(profile) !== cacheRoot
    || !/^[a-z0-9-]+-[a-zA-Z0-9]+$/.test(directory)) {
    throw new Error('Chromium recovery requires a private Linux fixture IPC lease');
}

const ownerPid = process.ppid;
const armDeadline = performance.now() + recoveryTimeoutMs;
const armStop = setTimeout(() => process.exit(1), recoveryTimeoutMs);
let released = false;
const disconnected = new Promise(resolve => process.once('disconnect', resolve));
const received = new Promise(resolve => {
    process.on('message', message => {
        if (message === 'release') {
            released = true;
            if (process.connected) process.disconnect();
        } else resolve(message);
    });
});
const marker = await Promise.race([received, disconnected]);
if (typeof marker === 'string') {
    const original = await lstat(profile);
    const metadata = JSON.parse(await readFile(path.join(profile, 'cache-owner.json'), 'utf8'));
    if (!original.isDirectory() || original.uid !== process.getuid()
        || metadata.producer !== 'php_gallery_browser_fixture' || metadata.directory !== directory
        || !/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(marker)) {
        throw new Error('Chromium recovery refused the profile ownership record');
    }
    const launchGroup = await observeChromiumLaunchGroup(ownerPid, armDeadline);
    clearTimeout(armStop);
    if (process.connected) process.send('armed');
    await disconnected;

    if (!released) {
        const deadline = performance.now() + recoveryTimeoutMs;
        const checkpoint = path.join(cacheRoot, 'test-audit', 'browser-fixture-' + directory + '-watchdog.json');
        const record = {
            schema_version: 1, identity: directory, stage: 'watchdog-cleanup', outcome: 'failed',
            timestamp_utc: new Date().toISOString(), process_settled: false, profile_removed: false, processes_observed: null,
        };
        // This detached worker has its own hard stop. The original audit watchdog
        // independently retains the fixture's timeout classification.
        const hardStop = setTimeout(() => process.exit(1), recoveryTimeoutMs);
        const publish = async () => {
            const temporary = checkpoint + '.tmp';
            await writeFile(temporary, JSON.stringify(record) + '\n');
            await rename(temporary, checkpoint);
        };
        try {
            record.processes_observed = await recoverAbandonedChromium(profile, marker, launchGroup, deadline);
            record.process_settled = true;
            const current = await lstat(profile).catch(error => {
                if (error.code === 'ENOENT') return null;
                throw error;
            });
            if (current && (!current.isDirectory() || current.dev !== original.dev || current.ino !== original.ino)) {
                throw new Error('Chromium recovery refused a replacement profile');
            }
            if (current) await rm(profile, {recursive: true, force: true});
            record.profile_removed = true;
            record.outcome = 'settled';
        } finally {
            // Evidence I/O cannot prevent process or profile recovery.
            await publish().catch(() => {});
            clearTimeout(hardStop);
        }
    }
}
clearTimeout(armStop);
