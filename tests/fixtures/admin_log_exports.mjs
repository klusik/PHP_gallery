/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/fixtures/admin_log_exports.mjs
 * Module Type: Browser Contract Fixture
 * Purpose: Exercise the production log export handlers at their browser boundaries.
 * Responsibilities:
 *   - Preserve native clipboard transfer, permission fallback and truthful failure feedback.
 *   - Keep delegated controls active after live row replacement without duplicate listeners.
 *   - Allow native HTTP downloads instead of cancelling them for unsupported Blob URLs.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const labels = {selection_count: '{count} selected', select_first: 'Select a log.', copying: 'Copying', copied: 'Copied',
    preparing: 'Download requested', export_failed: 'Export failed', export_queue_busy: 'Another export is active.',
    export_queue_recovery: 'Export storage needs recovery.', export_queue_capacity: 'Export storage is full.',
    export_session_expired: 'Admin session ended. Sign in again.',
    clipboard_limit: 'Narrow the selection or use Complete TXT export.', manual_copy: 'Copy manually', copy_logs: 'Copy logs', close: 'Close'};
const makeNode = (selectors = []) => {
    const listeners = new Map();
    const attributes = new Map();
    const node = {dataset: {}, disabled: false, hidden: false, checked: false, value: '', textContent: '', children: [], listeners, isConnected: true,
        matches: selector => selector.split(',').some(part => selectors.includes(part.trim())),
        closest: selector => node.matches(selector) ? node : null,
        getAttribute: name => attributes.get(name) ?? null,
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: name => attributes.delete(name),
        querySelector: () => null, querySelectorAll: () => [],
        addEventListener: (name, listener) => listeners.set(name, [...(listeners.get(name) || []), listener]),
        append: (...children) => node.children.push(...children), remove: () => {},
        focus: () => {document.activeElement = node;}, select: () => {selectedText = node.value;},
        showModal: () => {openedDialog = node;},
        close: () => {for (const listener of listeners.get('close') || []) listener();}};
    return node;
};
let selectedText = '';
let copiedText = '';
let openedDialog = null;
let allowNative = true;
let allowAsync = false;
let fetchOk = true;
let fetchStatus = 200;
let fetchRedirected = false;
let queueReceipt = null;
let asyncCalls = 0;
let resolveExportText = null;
let deferExportText = false;
let navigatedTo = '';
let currentChoices = [makeNode(['[data-admin-log-export-choice]'])];
currentChoices[0].checked = true;
currentChoices[0].value = 'group:fixture-hash';
currentChoices[0].dataset.exportToken = '260:fixture-hash';
const scope = makeNode(['[data-admin-log-export-scope]']);
scope.value = 'selected';
const state = makeNode();
const count = makeNode();
const pageSelector = makeNode(['[data-admin-log-select-page]']);
const copy = makeNode(['[data-admin-log-copy-selection]']);
const save = makeNode(['[data-admin-log-save-selection]']);
const groupCopy = makeNode(['[data-admin-log-copy-url]']);
groupCopy.dataset = {adminLogCopyUrl: '/?page=admin_log_export&id=260&group=fixture-hash', adminLogCopyGroup: '1'};
const groupRow = makeNode(['[data-admin-log-row]']);
groupRow.querySelector = () => currentChoices[0];
const groupCopyClosest = groupCopy.closest;
groupCopy.closest = selector => selector.includes('data-admin-log-row')
    ? groupRow
    : groupCopyClosest(selector);
const toolbar = makeNode();
toolbar.dataset = {labels: JSON.stringify(labels), exportUrl: '/?page=admin_log_export'};
toolbar.querySelector = selector => selector.includes('scope') ? scope : state;
toolbar.querySelectorAll = () => [copy, save];
const form = makeNode();
const tokenMap = makeNode();
tokenMap.name = 'export_tokens_json';
form.children.push(tokenMap);
form.querySelector = () => form.children.find(child => child.name === 'export_tokens_json') || null;
const results = makeNode();
results.querySelector = selector => selector.includes('select-page') ? pageSelector : selector.includes('selection-count') ? count : currentChoices.find(choice => choice.checked) || null;
results.querySelectorAll = selector => selector.includes('copy-url') ? [groupCopy] : selector.includes('export-choice') ? currentChoices : [];
const document = {activeElement: null, body: makeNode(),
    querySelector: selector => selector.includes('export-toolbar') ? toolbar : selector.includes('log-results') ? results : null,
    getElementById: () => form,
    createElement: () => makeNode(),
    execCommand: command => {
        assert.equal(command, 'copy');
        if (allowNative) copiedText = selectedText;
        return allowNative;
    }};
const requests = [];
const formFields = [
    ['csrf_token', 'fixture-csrf'],
    ['export_scope', 'selected'],
    ['log_ids[]', 'group:fixture-hash'],
    ['category', 'system'],
    ['severities[]', 'info'],
    ['q', 'Message 260'],
];
const context = vm.createContext({document, console, HTMLElement: Object, WeakMap, JSON, Array, Object, URL,
    window: {location: {href: 'https://fixture.invalid/admin_logs', origin: 'https://fixture.invalid', assign: url => { navigatedTo = url; }}},
    FormData: function (target) {
        const values = target === form
            ? [...formFields, [tokenMap.name, tokenMap.value]]
            : [];
        return {
            entries: () => values[Symbol.iterator](),
            delete: name => {
                for (let index = values.length - 1; index >= 0; index--) {
                    if (values[index][0] === name) values.splice(index, 1);
                }
            },
            set: (name, value) => {
                for (let index = values.length - 1; index >= 0; index--) {
                    if (values[index][0] === name) values.splice(index, 1);
                }
                values.push([name, value]);
            },
            append: (name, value) => values.push([name, value]),
        };
    },
    fetch: async (url, options) => {
        requests.push({url, options});
        const receipt = queueReceipt;
        queueReceipt = null;
        return {
            ok: fetchOk,
            status: fetchStatus,
            redirected: fetchRedirected,
            headers: {get: () => receipt ? 'application/json; charset=utf-8' : 'text/plain; charset=utf-8'},
            json: async () => receipt,
            text: async () => deferExportText
                ? new Promise(resolve => {resolveExportText = resolve;})
                : 'Complete Unicode context: Příliš žluťoučký',
        };
    },
    navigator: {clipboard: {writeText: async text => {
        asyncCalls++;
        if (!allowAsync) throw new Error('Clipboard permission denied');
        copiedText = text;
    }}}});
const source = readFileSync('public/assets/gallery-modules/admin-logs.js', 'utf8').replace(/^import .*;$/m, '').replaceAll('export function ', 'function ');
vm.runInContext(source, context);
vm.runInContext('setupAdminLogExports()', context);
const click = async target => {
    let prevented = false;
    for (const listener of results.listeners.get('click')) listener({target, preventDefault: () => {prevented = true;}});
    await new Promise(setImmediate);
    return prevented;
};
assert.equal(await click(copy), true);
assert.equal(copiedText, 'Complete Unicode context: Příliš žluťoučký');
assert.equal(asyncCalls, 0, 'Native clipboard transfer must not silently rely on a browser-session-only Clipboard API.');
assert.equal(state.textContent, labels.copied);
assert.equal(state.dataset.uiState, 'success');
assert.equal(requests[0].options.method, 'POST');
assert.deepEqual([...requests[0].options.body.entries()], [
    ...formFields,
    ['export_tokens_json', JSON.stringify({'group:fixture-hash': '260:fixture-hash'})],
    ['clipboard', '1'],
],
    'Clipboard POST must preserve CSRF, exact selected group token and active filters.');
assert.equal(requests[0].options.headers.Accept, 'application/json, text/plain');
assert.equal(await click(groupCopy), true);
assert.equal(requests[1].options.method, 'POST', 'Grouped row clipboard requests must carry CSRF and active filters through the bulk route.');
assert.deepEqual([...requests[1].options.body.entries()], [
    ['csrf_token', 'fixture-csrf'],
    ['category', 'system'],
    ['severities[]', 'info'],
    ['q', 'Message 260'],
    ['export_tokens_json', JSON.stringify({'group:fixture-hash': '260:fixture-hash'})],
    ['export_scope', 'selected'],
    ['clipboard', '1'],
    ['log_ids[]', 'group:fixture-hash'],
], 'Grouped copy must send only its exact group token, active filters, and CSRF token.');

allowNative = false;
allowAsync = true;
await click(copy);
assert.equal(asyncCalls, 1, 'The standard Clipboard API remains available when native copying is unavailable.');
allowAsync = false;
await click(copy);
assert.ok(openedDialog, 'Denied clipboard access must expose complete manually selectable text.');
assert.equal(state.textContent, labels.manual_copy);
assert.equal(openedDialog.className, 'ui-dialog admin-log-copy-dialog');
assert.equal(openedDialog.getAttribute('aria-labelledby'), openedDialog.children[0].id);
const dialogBody = openedDialog.children.find(child => child.className === 'ui-dialog__body');
assert.ok(dialogBody.children.some(child => child.value === 'Complete Unicode context: Příliš žluťoučký' && child.readOnly));
openedDialog.close();
assert.equal(document.activeElement, copy, 'Dismissal returns focus to the export control.');
fetchOk = false;
fetchStatus = 503;
await click(copy);
assert.equal(state.textContent, labels.export_failed, 'An HTTP failure must never be reported as a successful copy.');
assert.equal(state.dataset.uiState, 'error');
fetchStatus = 413;
queueReceipt = {code: 'clipboard_limit'};
await click(copy);
assert.equal(state.textContent, labels.clipboard_limit);
assert.equal(state.dataset.uiState, 'error');
fetchOk = true;
fetchStatus = 202;
queueReceipt = {status: 'queued', url: '/?page=admin_logs&export_job=fixture-job'};
await click(copy);
assert.equal(navigatedTo, 'https://fixture.invalid/?page=admin_logs&export_job=fixture-job',
    'A queued exact export must navigate to its authenticated progress and download page.');
fetchOk = false;
fetchStatus = 409;
queueReceipt = {status: 'error', code: 'busy'};
await click(copy);
assert.equal(state.textContent, labels.export_queue_busy,
    'A busy queue response must remain a useful, safe status instead of a clipboard error.');
fetchOk = true;
fetchStatus = 200;
fetchRedirected = true;
await click(copy);
assert.equal(state.textContent, labels.export_session_expired,
    'An authentication redirect must explain that the Admin session needs renewal.');
fetchRedirected = false;
allowNative = true;

const replacement = makeNode(['[data-admin-log-copy-url]']);
replacement.dataset.adminLogCopyUrl = '/?page=admin_log_export&id=11';
vm.runInContext('setupAdminLogExports()', context);
assert.equal(results.listeners.get('click').length, 1, 'Reinitializing live rows must not duplicate export requests.');
await click(replacement);
assert.equal(requests.at(-1).url, replacement.dataset.adminLogCopyUrl, 'Newly rendered row controls must use delegated handling.');
const download = makeNode(['[data-admin-log-save-url]']);
assert.equal(await click(download), false, 'The browser must handle native file downloads without a cancelled default action.');
let preventedSave = false;
for (const listener of form.listeners.get('submit')) listener({submitter: save, preventDefault: () => {preventedSave = true;}});
assert.equal(preventedSave, false, 'Scoped downloads must retain their native POST response.');
// The browser must reserve the write during the original click, before a slow export resolves.
context.Blob = Blob;
/** Minimal ClipboardItem adapter that exposes the deferred MIME payload. */
class FixtureClipboardItem {
    /**
     * Retain the deferred clipboard payload for the fixture's write method.
     * @param {Record<string, Promise<Blob>>} payload Clipboard MIME payload.
     * @returns {void} Stores the deferred payload.
     */
    constructor(payload) {
        this.payload = payload;
    }
}
context.ClipboardItem = FixtureClipboardItem;
let pendingWrites = 0;
context.navigator.clipboard.write = async ([item]) => {
    pendingWrites++;
    assert.equal(resolveExportText, null, 'Clipboard.write must run before awaiting the export body.');
    copiedText = await (await item.payload['text/plain']).text();
};
deferExportText = true;
await click(copy);
assert.equal(pendingWrites, 1);
assert.equal(state.textContent, labels.copying);
assert.ok(resolveExportText);
resolveExportText('Delayed Unicode export: Příliš žluťoučký');
await new Promise(setImmediate);
assert.equal(copiedText, 'Delayed Unicode export: Příliš žluťoučký');
assert.equal(state.textContent, labels.copied);
assert.equal(copy.disabled, false);
deferExportText = false;
resolveExportText = null;
fetchRedirected = true;
await click(copy);
assert.equal(copiedText, 'Delayed Unicode export: Příliš žluťoučký', 'An expired session cannot overwrite clipboard contents.');
assert.equal(state.textContent, labels.export_session_expired);
fetchRedirected = false;
console.log('Admin log export browser contracts: PASS');


// Keep native asynchronous response ordering observable without any installation data.
const filterSearch = makeNode();
filterSearch.value = '';
const filterPage = makeNode();
filterPage.value = '1';
const filterForm = makeNode();
filterForm.dataset = {adminLogSearchingText:'Searching...',adminLogUpdatedText:'Updated.',adminLogFailedText:'Failed'};
filterForm.querySelector = selector => selector.includes('live-search') ? filterSearch : selector.includes('page-input') ? filterPage : null;
filterForm.querySelectorAll = () => [];
filterForm.getAttribute = () => '/index.php';
const filterBody = makeNode();
filterBody.innerHTML = 'initial rows';
const filterState = makeNode();
const filterCount = makeNode();
const filterEmpty = makeNode();
const filterRequests = [];
let filterTimer = null;
const filterWindow = {location:{href:'http://fixture.test/index.php?page=admin_logs'},
    setTimeout: callback => {filterTimer=callback;return 1;},clearTimeout:()=>{filterTimer=null;},
    history:{replaceState:(_state,_title,url)=>{filterWindow.location.href=url;}}};
const filterDocument = {querySelector: selector => ({
    '[data-admin-log-filter-form]':filterForm,'[data-admin-log-tbody]':filterBody,
    '[data-admin-log-live-state]':filterState,'[data-admin-log-count]':filterCount,
    '[data-admin-log-empty]':filterEmpty,
})[selector] || null, addEventListener:()=>{}};
const filterContext = vm.createContext({document:filterDocument,window:filterWindow,console,URL,URLSearchParams,AbortController,i18n:(_key,fallback)=>fallback,
    FormData:function(form){return [['q',filterSearch.value],['log_page',filterPage.value],['grouped','1']];},
    fetch:(url,options)=>new Promise(resolve=>{filterRequests.push({url,options,resolve});})});
vm.runInContext(source,filterContext);
vm.runInContext('setupAdminLogGroupMembers=()=>{};setupAdminLogExports=()=>{};setupAdminLogStatusForms=()=>{};setupAdminLogLiveFilters();',filterContext);
const filterInput = value => {
    filterSearch.value=value;
    for(const listener of filterSearch.listeners.get('input')) listener();
};
const runFilterTimer = () => {const callback=filterTimer;assert.ok(callback);callback();};
const filterResponse = (html,count) => ({ok:true,rows_html:html,count,total:count,count_text:`${count} matching groups`,log_page:1,time_sort:'desc'});
filterInput('cache');
runFilterTimer();
filterInput('inventory');
assert.equal(filterRequests[0].options.signal.aborted,true,'Typing must invalidate an older request before the debounce expires.');
filterRequests[0].resolve({ok:true,json:async()=>filterResponse('stale cache rows',8)});
await new Promise(setImmediate);
assert.equal(filterBody.innerHTML,'initial rows','A superseded response must not replace rows during the next debounce.');
runFilterTimer();
filterRequests[1].resolve({ok:true,json:async()=>filterResponse('inventory rows',1)});
await new Promise(setImmediate);
assert.equal(filterBody.innerHTML,'inventory rows');
assert.equal(new URL(filterWindow.location.href).searchParams.get('q'),'inventory');
assert.equal(filterRequests[1].options.credentials,'same-origin');

filterInput('cache');
runFilterTimer();
let finishOldJson;
filterRequests[2].resolve({ok:true,json:()=>new Promise(resolve=>{finishOldJson=resolve;})});
await new Promise(setImmediate);
filterInput('no-match');
runFilterTimer();
filterRequests[3].resolve({ok:true,json:async()=>filterResponse('',0)});
await new Promise(setImmediate);
finishOldJson(filterResponse('late parsed cache rows',8));
await new Promise(setImmediate);
assert.equal(filterBody.innerHTML,'','An older parsed response must not restore unrelated rows after newer empty results.');
assert.equal(new URL(filterWindow.location.href).searchParams.get('q'),'no-match','The URL must describe the committed result snapshot.');
assert.equal(filterState.textContent,'Updated.');
assert.equal(filterEmpty.hidden,false);
console.log('Admin log live filter ordering and result snapshots: PASS');
