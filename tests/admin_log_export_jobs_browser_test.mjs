/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_export_jobs_browser_test.mjs
 * Module Type: Browser Regression Test
 * Purpose: Exercise the Admin export worker coordinator with bounded job responses.
 * Responsibilities: Verify sequential progress, refresh recovery, download and deletion.
 * Author: Rudolf Klusal
 * License: MIT License
 */
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

/**
 * Wait between observations of a pending browser fixture action.
 * Type: number. Units: milliseconds. Scope: Admin export browser test.
 * Consumers: waitFor() in the fixture interaction.
 * Rationale: observe progress without flooding the DevTools connection.
 */
const OBSERVATION_INTERVAL_MILLISECONDS = 25;

const executable = process.argv[2];
if (!executable) {
    console.log('SKIP Admin export jobs browser: no Chromium executable supplied.');
    process.exit(0);
}

const script = (await readFile(new URL('../public/assets/gallery-modules/admin-logs.js', import.meta.url), 'utf8'))
    .replace(/^import .*;\s*$/m, '')
    .replaceAll('export function ', 'function ');
const css = await readFile(new URL('../public/assets/styles/admin-logs.css', import.meta.url), 'utf8');
const labels = {
    job_building: 'Exporting', job_completed: 'Completed', job_pause: 'Pause',
    job_resume: 'Resume', job_estimate: '{rate} records/s · about {seconds} s left',
    job_storage: '{retained}/{limit} retained · {active} active · {used}/{quota} MiB',
    export_failed: 'Unable to export logs.',
};
let checkpoints = 0;
let permittedCheckpoints = 1;
let deleted = false;
let allowDelete = false;
let inFlight = 0;
let maxInFlight = 0;

const server = createServer(async (request, response) => {
    switch (request.url) {
        case '/':
            response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'}).end(`<!doctype html>
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <style>${css}</style><details class="admin-log-export-jobs" open><summary>Export jobs
                <span data-export-job-storage>0/2 retained · 1 active · 0.0/448 MiB</span></summary>
                <form method="post" class="admin-log-export-job" data-export-job data-active="1" action="/batch"
                    data-labels='${JSON.stringify(labels)}'>
                    <input type="hidden" name="process_export_job" value="owned">
                    <input type="hidden" name="csrf_token" value="fixture">
                    <span data-export-job-phase>Preparing</span><span data-export-job-count></span>
                    <span data-export-job-size></span><span data-export-job-expires></span>
                    <progress data-export-job-progress aria-label="Export progress" max="100" value="0"></progress>
                    <span data-export-job-estimate></span><span data-export-job-error role="status"></span>
                    <button type="button" data-export-job-toggle hidden>Pause</button>
                    <a data-export-job-download href="/result?bundle=1" hidden>Download complete ZIP</a>
                    <details data-export-job-parts hidden><summary>ZIP parts</summary>
                        <a href="/result">Download manifest</a><div></div>
                    </details>
                    <button type="submit" value="cancel">Cancel</button>
                    <button type="submit" value="delete" hidden>Delete</button>
                </form></details><div id="results"></div><script>${script}
                setupAdminLogStatusForms();</script>`);
            return;
        case '/batch?export_storage=1': {
            assert.equal(request.method, 'GET');
            response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify({
                retained: deleted ? 0 : 1, active: 0, max_retained: 2,
                bytes: deleted ? 0 : 1048576, max_bytes: 448 * 1048576,
            }));
            return;
        }
        case '/batch': {
            let body = '';
            for await (const chunk of request) body += chunk;
            assert.match(body, /name="csrf_token"\r\n\r\nfixture/);
            if (/name="export_job_action"\r\n\r\ndelete/.test(body)) {
                if (!allowDelete) {
                    response.writeHead(409, {'Content-Type': 'application/json'}).end('{"code":"busy"}');
                    return;
                }
                deleted = true;
                response.writeHead(200, {'Content-Type': 'application/json'}).end('{"code":"ok"}');
                return;
            }
            inFlight++;
            maxInFlight = Math.max(maxInFlight, inFlight);
            const busy = checkpoints >= permittedCheckpoints;
            if (!busy) checkpoints++;
            const done = checkpoints >= 3;
            response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify({
                status: done ? 'completed' : 'building', busy,
                written_rows: checkpoints, expected_rows: 3, output_bytes: 500,
                download_ready: done, rows_per_second: 2, next_batch_rows: 100,
                format: 'zip', parts: done ? 2 : 0,
                progress_percent: done ? 100 : checkpoints * 20,
            }));
            inFlight--;
            return;
        }
        case '/result?bundle=1':
            response.writeHead(deleted ? 404 : 200, {'Content-Type': 'text/plain'}).end(deleted ? '' : 'Verified export');
            return;
        default:
            response.writeHead(404).end();
    }
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
try {
    const {result} = await runHeadlessBrowserFixture(executable,
        `http://127.0.0.1:${server.address().port}/`, 'admin-export-jobs-', {
            timeoutMs: 30000,
            viewport: {width: 1280, height: 800},
            interact: async ({evaluate, readPage, key, setViewport}) => {
                const waitFor = async expression => {
                    const deadline = Date.now() + 5000;
                    while (Date.now() < deadline) {
                        if (await readPage(expression)) return;
                        await new Promise(resolve => setTimeout(resolve, OBSERVATION_INTERVAL_MILLISECONDS));
                    }
                    throw new Error('Export jobs did not reach the expected browser state: ' + expression);
                };
                await waitFor("document.querySelector('[data-export-job-count]')?.textContent === '1 / 3'");
                assert.ok(await evaluate("document.querySelector('progress').value < 100"));
                await evaluate("document.querySelector('[data-export-job-toggle]').focus()");
                await key('keyDown', 'Enter');
                await key('keyUp', 'Enter');
                await waitFor("document.activeElement?.textContent === 'Resume'");
                for (const width of [1920, 1280, 768, 390]) {
                    await setViewport({width, height: 800});
                    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'), true);
                }
                permittedCheckpoints = 3;
                await evaluate('setTimeout(() => location.reload(), 0)');
                await waitFor("document.querySelector('[data-export-job-phase]')?.textContent === 'Completed'");
                await waitFor("document.querySelector('[data-export-job-storage]')?.textContent === '1/2 retained · 0 active · 1.0/448 MiB'");
                assert.equal(await evaluate("document.querySelector('progress').value"), 100);
                assert.equal(await evaluate("document.querySelector('[value=cancel]').hidden"), true);
                assert.equal(await evaluate("document.querySelector('[data-export-job-parts] div a').search"), '?part=1');
                assert.equal(await evaluate("document.querySelector('[data-export-job-parts] > a').search"), '');
                assert.equal(await evaluate("(async () => (await fetch(document.querySelector('[data-export-job-download]').href)).text())()"),
                    'Verified export');
                await evaluate("document.querySelector('[value=delete]').click()");
                await waitFor("document.querySelector('[data-export-job-error]')?.textContent === 'Unable to export logs.'");
                allowDelete = true;
                await evaluate("document.querySelector('[value=delete]').click()");
                await waitFor("!document.querySelector('[data-export-job]')");
                await waitFor("document.querySelector('[data-export-job-storage]')?.textContent === '0/2 retained · 0 active · 0.0/448 MiB'");
                assert.equal(deleted, true);
                assert.equal(maxInFlight, 1);
                await evaluate("document.querySelector('#results').textContent = 'BROWSER PASS Admin export jobs browser'");
            },
        });
    assert.equal(result, 'BROWSER PASS Admin export jobs browser');
    console.log(result);
} finally {
    await new Promise(resolve => server.close(resolve));
}
