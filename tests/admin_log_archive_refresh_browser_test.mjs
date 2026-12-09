/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_refresh_browser_test.mjs
 * Module Type: Browser Regression Test
 * Purpose: Exercise maintenance archive polling and stable workspace interaction.
 * Responsibilities:
 *   - Load the production Admin log browser module in an owned Chromium page.
 *   - Verify nonoverlapping polling, truthful progress, result review, and state retention.
 * Author: Rudolf Klusal
 * License: MIT License
 */
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const executable = process.argv[2];
if (!executable) {
    console.log('SKIP Admin log archive refresh browser: no Chromium executable supplied.');
    process.exit(0);
}
/**
 * Browser deadline for the delayed first poll plus refresh-state assertions.
 * Type: number. Units: milliseconds. Scope: one isolated browser run.
 * Consumers: runHeadlessBrowserFixture(). Rationale: the fixture uses scaled
 * poll timers and a bounded delayed response. Value: 30000.
 */
const BROWSER_TIMEOUT_MS = 30000;
/**
 * Shorten only the production polling intervals inside the isolated test page.
 * Type: {active:number,waiting:number}. Units: milliseconds. Scope: test page.
 * Consumers: window.setTimeout test adapter. Rationale: exercise both poll
 * phases without making ordinary browser regression slow. Values: 40, 80.
 */
const TEST_POLL_INTERVALS = {active: 40, waiting: 80};
/**
 * Hold the first status response longer than the scaled active interval.
 * Type: number. Units: milliseconds. Scope: first synthetic status response.
 * Consumers: loopback status endpoint. Rationale: expose accidental interval
 * overlap while one request remains in flight. Value: 220.
 */
const FIRST_RESPONSE_DELAY_MS = 220;
/**
 * Wait inside an in-flight response before asserting request cardinality.
 * Type: number. Units: milliseconds. Scope: overlap observation.
 * Consumers: browser interaction phase. Rationale: spans multiple scaled poll
 * intervals while the first request is deliberately pending. Value: 120.
 */
const OVERLAP_OBSERVATION_MS = 120;
/**
 * Bound browser observation of an expected completed status response.
 * Type: number. Units: milliseconds. Scope: one poll transition assertion.
 * Consumers: waitForState(). Rationale: local JSON delivery and browser task
 * dispatch should settle inside this window without masking a missing response.
 * Value: 3000.
 */
const STATE_TRANSITION_TIMEOUT_MS = 3000;
/**
 * Pace passive page-state observations while awaiting a response commit.
 * Type: number. Units: milliseconds. Scope: one browser state transition.
 * Consumers: waitForState(). Rationale: avoid a busy protocol loop while
 * keeping failure diagnosis responsive. Value: 10.
 */
const STATE_OBSERVATION_INTERVAL_MS = 10;

const moduleSource = (await readFile(path.join(root, 'public/assets/gallery-modules/admin-logs.js'), 'utf8'))
    .replace(/^import .*;\s*$/m, '')
    .replaceAll('export function ', 'function ');
let requestsSeen = 0;
let inFlight = 0;
let maximumInFlight = 0;
let firstRequestStarted;
let firstResponseSent;
const firstRequestStartedPromise = new Promise(resolve => { firstRequestStarted = resolve; });
const firstResponseSentPromise = new Promise(resolve => { firstResponseSent = resolve; });
let secondResponseSent;
const secondResponseSentPromise = new Promise(resolve => { secondResponseSent = resolve; });
let sendSecondResponse;
const secondResponseReady = new Promise(resolve => { sendSecondResponse = resolve; });

const html = `<!doctype html><html><head><meta charset="utf-8"><style>
    body{min-height:1800px;font:16px sans-serif;margin:0;padding:24px}
    [data-archive-show-results-slot]{height:40px}
    [data-archive-activity]{display:inline-block;width:12px;height:12px;background:#888}
    [data-archive-activity][hidden]{display:none}
    [data-archive-pagination]{height:36px}
    [data-admin-log-archive-more-panel]{padding:8px}
    #results{position:fixed;left:0;bottom:0;background:#eee}
  </style></head><body>
  <div data-archive-workspace data-archive-refresh-url="/refresh" data-archive-revision="1" data-archive-poll="waiting">
    <p data-archive-inventory aria-busy="true"><span data-archive-inventory-label aria-live="polite" aria-atomic="true">Looking for archives</span><span data-archive-activity></span></p>
    <span data-archive-metric="storage">Unknown</span><span data-archive-metric="days">Unknown</span>
    <span data-archive-metric="backlog">Unknown</span><span data-archive-metric="maintenance">Waiting</span>
    <p data-archive-maintenance-note>Waiting note</p>
    <form><label>Keep days <input id="retention" value="30"></label></form>
    <div data-archive-pagination><nav>Page 1</nav></div>
    <div data-archive-show-results-slot><button data-archive-show-results hidden>Show updated results</button></div>
    <div data-archive-results>
      <div data-archive-row data-archive-key="day-1"><a data-archive-focus-key="open-day-1">Old archive</a>
        <details data-admin-log-archive-segments data-archive-key="day-1"><summary>Parts</summary><a>Part one</a></details>
        <details data-admin-log-archive-details data-archive-key="day-1"><summary data-archive-focus-key="more-day-1">More</summary>
          <div data-admin-log-archive-more-panel><a>View JSON</a></div>
        </details>
      </div>
    </div>
  </div>
  <div id="results"></div>
  <script>const nativeTimeout=window.setTimeout.bind(window);window.__requestedPolls=[];
    window.setTimeout=(callback,delay,...args)=>{window.__requestedPolls.push(delay);
      const scaled=delay===5000?${TEST_POLL_INTERVALS.active}:delay===15000?${TEST_POLL_INTERVALS.waiting}:delay;
      return nativeTimeout(callback,scaled,...args);};</script>
  <script>${moduleSource}\nsetupAdminLogStatusForms();</script>
  </body></html>`;

const refreshedRows = `<div data-archive-row data-archive-key="day-1">
    <a hidden href="#day-1" data-archive-focus-key="open-day-1">Desktop archive action</a>
    <a href="#day-1" data-archive-focus-key="date-day-1">Archive date</a>
    <details data-admin-log-archive-segments data-archive-key="day-1"><summary>Parts</summary><a>Part one</a></details>
    <details data-admin-log-archive-details data-archive-key="day-1"><summary data-archive-focus-key="more-day-1">More</summary>
      <div data-admin-log-archive-more-panel><a>View JSON</a></div>
    </details>
  </div><div data-archive-row data-archive-key="day-2"><a href="#day-2" data-archive-focus-key="date-day-2">New archive</a></div>`;

const server = createServer(async (request, response) => {
    if (new URL(request.url, 'http://127.0.0.1').pathname === '/') {
        response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'}).end(html);
        return;
    }
    if (new URL(request.url, 'http://127.0.0.1').pathname !== '/refresh') {
        response.writeHead(404).end();
        return;
    }
    const requestIndex = ++requestsSeen;
    inFlight++;
    maximumInFlight = Math.max(maximumInFlight, inFlight);
    if (requestIndex === 1) firstRequestStarted();
    try {
        if (requestIndex === 1) {
            await new Promise(resolve => setTimeout(resolve, FIRST_RESPONSE_DELAY_MS));
        }
        if (requestIndex === 2) await secondResponseReady;
        const activeResponse = requestIndex === 1;
        const result = {
            ok: true,
            poll: activeResponse ? 'active' : 'idle',
            revision: activeResponse ? '2' : '3',
            inventory_busy: activeResponse,
            inventory_label: 'Two archives found so far',
            maintenance_note: 'Maintenance is continuing.',
            metrics: {storage: '12 KB', days: '2', backlog: '3 logs', maintenance: 'Working'},
            results_html: refreshedRows,
            pagination_html: activeResponse ? '<nav>Page 2</nav>' : null,
        };
        response.writeHead(200, {
            'Cache-Control': 'no-store',
            'Content-Type': 'application/json; charset=utf-8',
        }).end(JSON.stringify(result));
        if (requestIndex === 1) firstResponseSent();
        if (requestIndex === 2) secondResponseSent();
    } finally {
        inFlight--;
    }
});

await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const url = `http://127.0.0.1:${server.address().port}/`;
try {
    const {result, exitCode} = await runHeadlessBrowserFixture(executable, url, 'admin-archive-refresh-', {
        timeoutMs: BROWSER_TIMEOUT_MS,
        viewport: {width: 1280, height: 800},
        interact: async ({evaluate, key}) => {
            /**
             * Read the current archive fixture state after an expected transition.
             * @returns {Promise<Record<string,unknown>>} Visible list, status, focus, form and scroll state.
             */
            const state = () => evaluate(`(() => {
              const root=document.querySelector('[data-archive-workspace]');
              const results=root.querySelector('[data-archive-results]');
              const show=root.querySelector('[data-archive-show-results]');
              const slot=root.querySelector('[data-archive-show-results-slot]');
              return {poll:root.dataset.archivePoll,revision:root.dataset.archiveRevision,
                label:root.querySelector('[data-archive-inventory-label]').textContent,
                spinnerHidden:root.querySelector('[data-archive-activity]').hidden,
                ariaBusy:root.querySelector('[data-archive-inventory]').getAttribute('aria-busy'),
                rows:[...results.querySelectorAll('[data-archive-row]')].map(row=>row.dataset.archiveKey),
                page:root.querySelector('[data-archive-pagination]').textContent.trim(),
                showHidden:show.hidden,slotRect:slot.getBoundingClientRect().toJSON(),
                form:root.querySelector('#retention').value,
                moreOpen:!!results.querySelector('[data-admin-log-archive-details][open]'),
                segmentsOpen:!!results.querySelector('[data-admin-log-archive-segments][open]'),
                focus:document.activeElement?.getAttribute('data-archive-focus-key')||'',activeId:document.activeElement?.id||'',scrollY,
                pollMutation:window.__requestedPolls.length};
            })()`);
            /**
             * Wait for a concrete terminal page state while retaining a fixed deadline.
             * @param {function(Record<string,unknown>):boolean} isReady State predicate.
             * @returns {Promise<Record<string,unknown>>} First observed matching page state.
             */
            const waitForState = async isReady => {
                const deadline = Date.now() + STATE_TRANSITION_TIMEOUT_MS;
                while (Date.now() < deadline) {
                    const current = await state();
                    if (isReady(current)) return current;
                    await new Promise(resolve => setTimeout(resolve, STATE_OBSERVATION_INTERVAL_MS));
                }
                throw new Error('Expected archive refresh browser state did not arrive before its deadline.');
            };
            await firstRequestStartedPromise;
            await evaluate(`(() => {
              scrollTo(0,480);
              const root=document.querySelector('[data-archive-workspace]');
              const more=root.querySelector('[data-admin-log-archive-details]');more.open=true;
              const segments=root.querySelector('[data-admin-log-archive-segments]');segments.open=true;
              const editor=root.querySelector('#retention');editor.value='17';editor.focus();
            })()`);
            const initial = await state();
            await new Promise(resolve => setTimeout(resolve, OVERLAP_OBSERVATION_MS));
            assert.equal(requestsSeen, 1, 'Only one status request may be in flight.');
            assert.equal(initial.form, '17');
            await firstResponseSentPromise;
            const afterPoll = await waitForState(current => current.poll === 'active');
            assert.equal(afterPoll.poll, 'active');
            assert.equal(afterPoll.label, 'Two archives found so far');
            assert.equal(afterPoll.spinnerHidden, false, 'Active work shows its activity cue.');
            assert.equal(afterPoll.ariaBusy, 'true');
            assert.deepEqual(afterPoll.rows, ['day-1'], 'New rows wait for the user while the list is populated.');
            assert.equal(afterPoll.showHidden, false, 'The toolbar exposes the pending result action.');
            assert.equal(afterPoll.page, 'Page 1');
            assert.equal(afterPoll.form, '17', 'Polling preserves a dirty retention value.');
            assert.equal(afterPoll.moreOpen, true, 'Polling leaves the More actions disclosure open.');
            assert.equal(afterPoll.segmentsOpen, true, 'Polling leaves segment details open.');
            assert.equal(afterPoll.scrollY, initial.scrollY, 'Status refresh preserves page scroll.');
            assert.equal(afterPoll.activeId, 'retention', 'Status refresh keeps keyboard focus in the editor.');
            assert.deepEqual(afterPoll.slotRect, initial.slotRect, 'Showing the new-results action does not move toolbar geometry.');

            await evaluate(`(() => {const button=document.querySelector('[data-archive-show-results]');button.focus();button.click();})()`);
            const afterApply = await state();
            assert.deepEqual(afterApply.rows, ['day-1', 'day-2'], 'Explicit refresh applies the new archive fragment.');
            assert.equal(afterApply.page, 'Page 2', 'Explicit refresh applies the new pagination fragment.');
            assert.equal(afterApply.showHidden, true);
            assert.equal(afterApply.form, '17');
            assert.equal(afterApply.scrollY, afterPoll.scrollY, 'Applying results preserves scroll.');
            assert.equal(afterApply.moreOpen, true, 'The matching More disclosure is restored: ' + JSON.stringify(afterApply));
            assert.equal(afterApply.segmentsOpen, true, 'The matching segment disclosure is restored: ' + JSON.stringify(afterApply));
            assert.equal(afterApply.focus, 'more-day-1', 'Focus returns to the restored contextual disclosure.');

            await key('keyDown', 'Escape');
            await key('keyUp', 'Escape');
            const afterEscape = await state();
            assert.equal(afterEscape.moreOpen, false, 'Escape dismisses More actions.');
            assert.equal(afterEscape.segmentsOpen, true, 'Escape preserves independently expanded archive parts.');
            assert.equal(afterEscape.focus, 'more-day-1', 'Escape returns focus to the More trigger.');
            await evaluate(`document.querySelector('[data-admin-log-archive-details] summary').click()`);
            await evaluate(`document.querySelector('#retention').click()`);
            assert.equal((await state()).moreOpen, false, 'An outside click dismisses More actions.');

            sendSecondResponse();
            await secondResponseSentPromise;
            const complete = await waitForState(current => current.poll === 'idle');
            assert.equal(complete.poll, 'idle');
            assert.equal(complete.spinnerHidden, true, 'Completed work hides the activity cue.');
            assert.equal(complete.ariaBusy, 'false');
            assert.equal(maximumInFlight, 1, 'Status requests never overlap.');
            assert.equal(complete.form, '17');
            await evaluate(`(() => {const button=document.querySelector('[data-archive-show-results]');button.focus();button.click();})()`);
            assert.equal((await state()).focus, 'date-day-1', 'Focus skips the hidden desktop action and returns to the visible archive date.');
            await evaluate(`document.getElementById('results').textContent='BROWSER PASS archive refresh';`);
        },
    });
    assert.equal(exitCode, 0, 'Owned browser must exit cleanly.');
    assert.match(result, /^BROWSER PASS archive refresh/);
    console.log(result);
} finally {
    sendSecondResponse();
    await new Promise(resolve => server.close(resolve));
}
