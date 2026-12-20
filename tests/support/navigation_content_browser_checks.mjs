/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/navigation_content_browser_checks.mjs
 * Module Type: Browser Fixture Support
 * Purpose: Exercise production navigation and content components in the catalog journey.
 * Responsibilities: Verify semantics, native interaction, reference appearance,
 * and contrast in the public, Admin, and dynamically mounted editor documents.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {writeFile} from 'node:fs/promises';
import path from 'node:path';
import {componentContrast, componentExpression, componentViolations} from './stage3_rendered_contract.mjs';

/**
 * @typedef {import('./stage3_rendered_contract.mjs').RenderedFamilyContract} RenderedFamilyContract
 */

/**
 * @typedef {object} ContentFixtureOptions
 * @property {Record<string, RenderedFamilyContract>} registry Shared PHP component contracts by family.
 * @property {string} evidence Absolute directory for retained screenshot evidence.
 * @property {string} evidenceName Palette and viewport evidence prefix.
 * @property {boolean} narrow Whether the viewport emulates a narrow coarse-pointer layout.
 * @property {number} minimumTouchTarget Minimum design target height in CSS pixels.
 */

/**
 * @typedef {object} ContentBrowser
 * @property {Evaluate} evaluate Main-document evaluator for the owned fixture.
 * @property {function('keyDown'|'keyUp',string):Promise<void>} key Native DevTools key dispatch.
 * @property {function('mouseMoved',number,number,number):Promise<void>} mouse Native DevTools mouse movement.
 * @property {function({fullPage?:boolean}=):Promise<string>} captureScreenshot Chromium screenshot capture.
 * @property {function(Array<{name:string,value:string}>):Promise<void>} setMediaFeatures Emulated CSS media features.
 */

/**
 * @typedef {function(string): Promise<unknown>} Evaluate Browser evaluator for an owned page.
 */

/**
 * Mount a same-origin production document inside the owned Chromium journey.
 * @param {Evaluate} evaluate Shared fixture evaluation adapter.
 * @param {string} mode Prepared document route without the leading slash.
 * @return {Promise<Evaluate>} Evaluator using the installed production document as scope.
 */
async function openContentFrame(evaluate, mode) {
    await evaluate(`(async () => {
        document.getElementById('fixture-content-frame')?.remove();
        const frame = document.createElement('iframe');
        frame.id = 'fixture-content-frame';
        frame.title = ${JSON.stringify(mode)};
        frame.style.cssText = 'position:fixed;inset:0;width:100%;height:100%;border:0;z-index:10000';
        const loaded = new Promise(resolve => frame.addEventListener('load', resolve, {once:true}));
        frame.src = '/' + frame.title;
        document.body.append(frame);
        await loaded;
    })()`);
    return expression => evaluate(`(async () => {
        const document = window.document.getElementById('fixture-content-frame').contentDocument;
        const view = document.defaultView;
        return (${expression});
    })()`);
}

/**
 * Verify a canonical rendered part through its independent feature hook.
 * @param {Record<string, RenderedFamilyContract>} registry PHP component contracts by family.
 * @param {Evaluate} evaluate Browser evaluator scoped to the production document.
 * @param {string} selector Stable feature hook or sample identity.
 * @param {string} family Registry family key.
 * @param {import('./stage3_rendered_contract.mjs').RenderedPartExpectation} expected Native variant and state.
 * @return {Promise<void>} Asserts that the selected part passes its registry contract.
 */
async function expectPart(registry, evaluate, selector, family, expected) {
    assert.ok(registry[family], 'registered rendered family ' + family);
    assert.deepEqual(await evaluate(componentExpression(selector, registry[family], expected)), [],
        family + ' ' + selector);
}

/**
 * Take a screenshot of the currently displayed isolated production fixture.
 * @param {string} evidence Absolute component evidence directory.
 * @param {function({fullPage?:boolean}=):Promise<string>} captureScreenshot Shared Chromium screenshot capture.
 * @param {string} name Stable evidence filename, including palette and viewport.
 * @return {Promise<void>} Writes the PNG to the existing component evidence directory.
 */
async function saveContentImage(evidence, captureScreenshot, name) {
    await writeFile(path.join(evidence, name), Buffer.from(
        await captureScreenshot({fullPage: false}), 'base64',
    ));
}

/**
 * Collect actual contrast with the applicable criterion under a browser interaction.
 * @param {Evaluate} evaluate Browser evaluator for the document containing the control.
 * @param {string} selector Feature hook for the affected control.
 * @param {'text'|'icon'|'focus'} kind Foreground to measure.
 * @return {Promise<ReturnType<typeof componentContrast>>} Measured foreground/background pair.
 */
async function expectContrast(evaluate, selector, kind) {
    const report = await evaluate(`(${componentContrast})(document.querySelector(
        ${JSON.stringify(selector)}
    ), ${JSON.stringify(kind)})`);
    assert.equal(report.pass, true, selector + ' ' + kind + ' ' + JSON.stringify(report));
    return report;
}

/**
 * Send a native key through the existing headless browser fixture.
 * @param {function('keyDown'|'keyUp',string):Promise<void>} key Native DevTools key dispatch.
 * @param {string} value Key name expected by the feature.
 * @return {Promise<void>} Resolves after key-down and key-up.
 */
async function pressContentKey(key, value) {
    await key('keyDown', value);
    await key('keyUp', value);
}

/** Final Custom CSS uses a distinct fill and nine CSS pixels for the public tag spacing probe. */
const publicChipOverride = ':root { --ui-chip-public-gap:9px; }'
    + ':root, .ui-chip { --ui-chip-public-bg:rgb(111, 124, 137); }';

/**
 * Exercise public navigation and real card, hero, and metadata tag rendering.
 * @param {Evaluate} evaluate Browser evaluator scoped to the public document.
 * @param {Pick<ContentBrowser,'key'|'mouse'|'captureScreenshot'>} browser Shared native-input and evidence adapters.
 * @param {ContentFixtureOptions} options Registry, evidence directory, viewport and touch expectations.
 * @return {Promise<object>} Measured current, inactive, hover, and focus evidence.
 */
async function checkPublicContent(evaluate, browser, options) {
    const {key, mouse, captureScreenshot} = browser;
    const {registry, evidence, narrow, evidenceName} = options;
    const breadcrumb = 'nav[aria-label="Gallery path"] li:nth-child(2) > :last-child';
    const current = 'nav[aria-label="Gallery path"] li:nth-child(3) > :last-child';
    const cardLink = '[data-fixture-case=rows-one] [data-hero-tags-content] .tag-list > :first-child';
    const cardDisclosure = '[data-fixture-case=rows-one] [data-hero-tags-disclosure] > :first-child';
    const heroLink = '#fixture-hero [data-hero-tags-content] .tag-list > :first-child';
    const heroDisclosure = '#fixture-hero [data-hero-tags-disclosure] > :first-child';
    const metadataLink = '#fixture-metadata p > :first-child';
    const metadata = '#fixture-metadata p > :nth-child(2)';
    const sortLinks = '.public-subgallery-sort-button';
    const sortCurrent = sortLinks + '[href="#default"]';
    const sortInactive = sortLinks + '[href="#asc"]';
    const pagination = 'nav[aria-label="Gallery pages"]';
    const link = {part: 'ui-chip', tag: 'a', variants: ['ui-chip--link'],
        attrs: {href: true, role: null}, named: true, contrast: 'text'};
    const disclosure = {part: 'ui-chip', tag: 'summary', variants: ['ui-chip--disclosure'],
        attrs: {href: null, role: null}, named: true, contrast: 'text'};

    await expectPart(registry, evaluate, breadcrumb, 'navigation', {
        part: 'breadcrumbs__link', tag: 'a', attrs: {href: '#wetlands', role: null, 'aria-current': null},
        named: true, contrast: 'text',
    });
    await expectPart(registry, evaluate, current, 'navigation', {
        part: 'breadcrumbs__current', tag: 'span', attrs: {'aria-current': 'page', tabindex: null, href: null},
        contrast: 'text',
    });
    await expectPart(registry, evaluate, pagination, 'navigation', {
        part: 'ui-navigation', tag: 'nav', variants: ['ui-navigation--pagination'], named: true,
    });
    await expectPart(registry, evaluate, pagination + ' [aria-current="page"]', 'navigation', {
        part: 'ui-navigation__position', tag: 'span', attrs: {tabindex: null, href: null}, contrast: 'text',
    });
    await expectPart(registry, evaluate, pagination + ' [aria-disabled="true"]', 'navigation', {
        part: 'ui-navigation__position', tag: 'span', attrs: {tabindex: null, href: null},
    });
    await expectPart(registry, evaluate, pagination + ' a[href="#page-two"]', 'navigation', {
        part: 'ui-navigation__link', tag: 'a', named: true, contrast: 'text',
    });
    if (narrow) {
        const heights = await evaluate(`Array.from(document.querySelectorAll(
            ${JSON.stringify(pagination + ' > :is(a, [aria-current], [aria-disabled])')}
        ), item => item.getBoundingClientRect().height)`);
        assert.ok(heights.every(height => height >= options.minimumTouchTarget), 'pagination keeps touch geometry');
    }
    for (const selector of [cardLink, heroLink, metadataLink]) {
        await expectPart(registry, evaluate, selector, 'chip', link);
    }
    for (const selector of [cardDisclosure, heroDisclosure]) {
        await expectPart(registry, evaluate, selector, 'chip', disclosure);
    }
    await expectPart(registry, evaluate, metadata, 'chip', {
        part: 'ui-chip', tag: 'span', variants: ['ui-chip--metadata'],
        attrs: {role: null, tabindex: null, href: null}, contrast: 'text',
    });
    await expectPart(registry, evaluate, '.public-subgallery-sort-actions > nav', 'tabs', {
        part: 'ui-tabs', tag: 'nav', variants: ['ui-tabs--segments'], named: true,
    });
    for (const [selector, active] of [[sortCurrent, 'true'], [sortInactive, null]]) {
        await expectPart(registry, evaluate, selector, 'tabs', {
            part: 'ui-tabs__item', tag: 'a', attrs: {href: true, role: null, 'aria-current': active},
            named: true, contrast: 'text',
        });
    }
    assert.equal(await evaluate('document.documentElement.scrollWidth <= view.innerWidth'), true,
        'long public labels fit without page overflow');
    const report = {
        activeSort: await expectContrast(evaluate, sortCurrent, 'text'),
        inactiveSort: await expectContrast(evaluate, sortInactive, 'text'),
        breadcrumb: await expectContrast(evaluate, breadcrumb, 'text'),
        link: await expectContrast(evaluate, heroLink, 'text'),
        metadata: await expectContrast(evaluate, metadata, 'text'),
    };

    const negatives = await evaluate(`(() => {
        const componentContrast = ${componentContrast};
        const verify = ${componentViolations};
        const contract = ${JSON.stringify(registry.chip)};
        const expected = ${JSON.stringify(link)};
        const element = document.querySelector(${JSON.stringify(metadataLink)});
        const check = () => verify(element, contract, expected);
        const failures = [];
        element.classList.remove('ui-chip');
        failures.push(check());
        element.classList.add('ui-chip', 'ui-chip--invented');
        failures.push(check());
        element.classList.remove('ui-chip--invented');
        const invalidTag = document.createElement('span');
        invalidTag.className = element.className;
        invalidTag.textContent = element.textContent;
        element.after(invalidTag);
        failures.push(verify(invalidTag, contract, expected));
        invalidTag.remove();
        element.style.color = 'red';
        failures.push(check());
        element.removeAttribute('style');
        const override = document.head.appendChild(document.createElement('style'));
        element.dataset.fixtureCompeting = '';
        override.textContent = '[data-fixture-competing] { color: red !important; }';
        failures.push(check());
        override.textContent = '#fixture-metadata .ui-chip--link {'
            + ' color:#ddd!important; background:rgba(255,255,255,.92)!important; }';
        failures.push(check());
        override.remove();
        delete element.dataset.fixtureCompeting;
        return failures;
    })()`);
    ['family:', 'variant:', 'structure:', 'inline:', 'appearance:', 'contrast:'].forEach((reason, index) => {
        assert.ok(negatives[index].some(error => error.startsWith(reason)), reason);
    });
    assert.ok(!negatives.at(-1).some(error => error.startsWith('appearance:')),
        'matching computed palettes still fail when their composited contrast is too low');

    assert.equal(await evaluate(`(() => {
        const chip = document.querySelector(${JSON.stringify(metadataLink)});
        const group = document.querySelector('#fixture-hero [data-hero-tags-content] .tag-list');
        const before = view.getComputedStyle(chip).backgroundColor;
        const initialGap = view.getComputedStyle(group).columnGap;
        const style = document.head.appendChild(document.createElement('style'));
        style.textContent = ${JSON.stringify(publicChipOverride)};
        const changed = view.getComputedStyle(chip).backgroundColor;
        const gap = view.getComputedStyle(group).columnGap;
        style.remove();
        return before !== changed && changed === 'rgb(111, 124, 137)' && initialGap !== gap && gap === '9px';
    })()`), true, 'final Custom CSS can set public chip fill and group spacing');

    await evaluate('document.querySelector(\'nav[aria-label="Gallery path"] li:first-child a\').focus()');
    await pressContentKey(key, 'Tab');
    report.focus = await expectContrast(evaluate, breadcrumb, 'focus');
    await evaluate(`document.querySelector(${JSON.stringify(heroDisclosure)}).focus()`);
    await pressContentKey(key, 'Enter');
    assert.equal(await evaluate(`document.querySelector(${JSON.stringify(heroDisclosure)}).parentElement.open`),
        true, 'native keyboard opens hero tag disclosure');
    await pressContentKey(key, 'Enter');

    if (!narrow) {
        const point = await evaluate(`(() => {
            const node = document.querySelector(${JSON.stringify(cardLink)});
            node.scrollIntoView({block:'center', behavior:'instant'});
            const box = node.getBoundingClientRect();
            return {x: box.left + box.width / 2, y: box.top + box.height / 2};
        })()`);
        await mouse('mouseMoved', point.x, point.y, 0);
        assert.equal(await evaluate(`document.querySelector(${JSON.stringify(cardLink)}).matches(':hover')`),
            true, 'native pointer reaches the linked card tag');
        report.hover = await expectContrast(evaluate, cardLink, 'text');
        await mouse('mouseMoved', 0, 0, 0);
    }

    assert.equal(await evaluate(`(async () => {
        const navigated = new Promise(resolve => view.addEventListener('hashchange', resolve, {once:true}));
        document.querySelector(${JSON.stringify(sortInactive)}).click();
        await navigated;
        return view.location.hash;
    })()`), '#asc', 'sort URLs remain native navigation targets');
    await evaluate('view.scrollTo(0, 0)');
    await saveContentImage(evidence, captureScreenshot, evidenceName + '-public.png');
    return report;
}

/**
 * Validate real table, list, icon actions, and bulk selection in the Admin document.
 * @param {Evaluate} evaluate Browser evaluator scoped to the Admin document.
 * @param {Pick<ContentBrowser,'key'|'captureScreenshot'>} browser Shared native-input and evidence adapters.
 * @param {ContentFixtureOptions} options Registry, evidence directory, viewport and touch expectations.
 * @return {Promise<object>} Measured default and selected content contrast.
 */
async function checkAdminContent(evaluate, browser, options) {
    const {key, captureScreenshot} = browser;
    const {registry, evidence, narrow, evidenceName, minimumTouchTarget} = options;
    const table = '[data-admin-gallery-order-table]';
    const row = table + ' [data-gallery-row][data-gallery-id="1"]';
    const cell = row + ' .admin-gallery-title-cell';
    const edit = row + ' .is-edit-action';
    const thumbnail = row + ' [name="thumbnail_gallery_id"]';
    const tagBadge = '.admin-tags-list li:first-child .admin-tag-media-type';
    const currentTag = '.admin-tags-list li:first-child > :first-child';
    const inactiveTag = '.admin-tags-list li:nth-child(2) > :first-child';
    const icon = {part: 'ui-button', variants: ['ui-button--quiet', 'ui-button--icon'],
        named: true, contrast: 'icon'};

    await expectPart(registry, evaluate, table, 'table', {part: 'ui-table', tag: 'table'});
    await expectPart(registry, evaluate, table + ' thead tr > :nth-child(2)', 'table', {
        part: 'ui-table__heading', tag: 'th', attrs: {scope: 'col'}, contrast: 'text',
    });
    await expectPart(registry, evaluate, row, 'table', {part: 'ui-table__row', tag: 'tr'});
    await expectPart(registry, evaluate, cell, 'table', {part: 'ui-table__cell', tag: 'td', contrast: 'text'});
    await expectPart(registry, evaluate, row + ' .gallery-row-action-set', 'table', {
        part: 'ui-table__actions', tag: 'div', attrs: {role: 'group'}, named: true,
    });
    await expectPart(registry, evaluate, edit, 'button', {...icon, tag: 'a', attrs: {href: true, role: null}});
    await expectPart(registry, evaluate, thumbnail, 'button', {
        ...icon, tag: 'button', attrs: {type: 'submit', formaction: true}, disabled: false,
    });
    await expectPart(registry, evaluate, '.admin-tags-list', 'table', {part: 'ui-list', tag: 'ul'});
    for (const [selector, current] of [[currentTag, 'true'], [inactiveTag, null]]) {
        await expectPart(registry, evaluate, selector, 'table', {
            part: 'ui-list__row', tag: 'a', attrs: {href: true, 'aria-current': current, role: null},
            named: true, contrast: 'text',
        });
    }

    await expectPart(registry, evaluate, tagBadge, 'chip', {
        part: 'ui-chip-badge', tag: 'span', attrs: {'data-ui-state': 'neutral', role: null}, contrast: 'text',
    });

    const selection = await evaluate(`(() => {
        const row = document.querySelector(${JSON.stringify(row)});
        const cell = document.querySelector(${JSON.stringify(cell)});
        const select = row.querySelector('[name="gallery_ids[]"]');
        const before = view.getComputedStyle(cell).backgroundColor;
        select.checked = true;
        return {
            semantics: select.type === 'checkbox' && select.getAttribute('aria-label')
                && !select.classList.contains('ui-switch'),
            selected: new view.FormData(select.form).getAll('gallery_ids[]'),
            visual: view.getComputedStyle(cell).backgroundColor !== before,
        };
    })()`);
    assert.deepEqual(selection, {semantics: true, selected: ['1'], visual: true},
        'native bulk selection changes presentation and keeps its form payload');
    await expectPart(registry, evaluate, cell, 'table', {part: 'ui-table__cell', tag: 'td', contrast: 'text'});
    const report = {
        tableSelected: await expectContrast(evaluate, cell, 'text'),
        listSelected: await expectContrast(evaluate, currentTag, 'text'),
        icon: await expectContrast(evaluate, edit, 'icon'),
    };
    await evaluate(`document.querySelector(${JSON.stringify(edit)}).focus()`);
    await pressContentKey(key, 'Tab');
    report.iconFocus = await expectContrast(evaluate, thumbnail, 'focus');
    await evaluate('document.querySelector(\'[data-admin-gallery-order-table]\').scrollIntoView({block:"start"})');
    await saveContentImage(evidence, captureScreenshot, evidenceName + '-gallery-table.png');

    const listGeometry = await evaluate(`(() => {
        const list = document.querySelector('.admin-tags-list');
        const first = list.firstElementChild.firstElementChild.getBoundingClientRect();
        list.scrollIntoView({block:'center'});
        return {height: first.height, fits: list.scrollWidth <= list.clientWidth};
    })()`);
    assert.ok(listGeometry.fits, 'long Admin Tags names stay within their list');
    if (narrow) assert.ok(listGeometry.height >= minimumTouchTarget, 'Admin Tags rows meet coarse targets');
    await saveContentImage(evidence, captureScreenshot, evidenceName + '-admin-tags.png');

    const renamer = '[data-admin-media-renamer-form]';
    const group = renamer + ' [role="radiogroup"]';
    const checkedScope = group + ' input[name="renamer_scope"][value="selected"]';
    const singleScope = group + ' input[name="renamer_scope"][value="single"]';
    const scopeChoice = singleScope + ' + span';
    await expectPart(registry, evaluate, group, 'tabs', {
        part: 'ui-tabs', tag: 'div', variants: ['ui-tabs--segments'], attrs: {role: 'radiogroup'}, named: true,
    });
    await expectPart(registry, evaluate, checkedScope, 'tabs', {
        part: 'ui-tabs__radio', tag: 'input', attrs: {type: 'radio'}, checked: true, named: true,
    });
    await expectPart(registry, evaluate, scopeChoice, 'tabs', {
        part: 'ui-tabs__item', tag: 'span', attrs: {role: null}, contrast: 'text',
    });
    const initialIndicator = await evaluate(
        `view.getComputedStyle(document.querySelector(${JSON.stringify(scopeChoice)})).borderBottomColor`,
    );
    await evaluate(`document.querySelector(${JSON.stringify(checkedScope)}).focus()`);
    await pressContentKey(key, 'ArrowLeft');
    assert.deepEqual(await evaluate(`(() => {
        const radio = document.querySelector(${JSON.stringify(singleScope)});
        const label = document.querySelector(${JSON.stringify(scopeChoice)});
        return {
            focus: document.activeElement === radio,
            checked: radio.checked && new view.FormData(radio.form).get('renamer_scope') === 'single',
            indicator: view.getComputedStyle(label).borderBottomColor !== ${JSON.stringify(initialIndicator)},
        };
    })()`), {focus: true, checked: true, indicator: true}, 'native segmented radio updates checked state and its form value');
    report.segmented = await expectContrast(evaluate, scopeChoice, 'text');
    report.segmentedFocus = await evaluate(`(${componentContrast})(
        document.querySelector(${JSON.stringify(scopeChoice)}), 'focus',
        document.querySelector(${JSON.stringify(singleScope)})
    )`);
    assert.ok(report.segmentedFocus.pass, 'segmented radio focus is visible on the adjacent label');
    return report;
}

/**
 * Exercise the production drawer with real editor, media tabs and tag controls.
 * @param {Evaluate} evaluate Browser evaluator scoped to the Admin document.
 * @param {Pick<ContentBrowser,'key'|'captureScreenshot'|'setMediaFeatures'>} browser Shared input, evidence, and media adapters.
 * @param {ContentFixtureOptions} options Registry and viewport-specific evidence destination.
 * @return {Promise<object>} Measured top-level and nested tab, tag, and focus evidence.
 */
async function checkMountedContent(evaluate, browser, options) {
    const {key, captureScreenshot, setMediaFeatures} = browser;
    const {registry, evidence, evidenceName, narrow, minimumTouchTarget} = options;
    const drawer = '[data-admin-side-panel-body]';
    const heading = '[data-admin-side-panel] [data-admin-side-panel-title]';
    const save = drawer + ' [data-admin-gallery-settings-save]';
    const topSave = drawer + ' .admin-gallery-top-save';
    const identity = drawer + ' [data-admin-tab-target="admin-edit-identity"]';
    const media = drawer + ' [data-admin-tab-target="admin-edit-media"]';
    const disabledTab = drawer + ' [data-admin-tab-target="admin-edit-access"]';
    const nested = drawer + ' [data-admin-subtabs]';
    const images = nested + ' [data-admin-subtab-target="admin-gallery-media-images"]';
    const documents = nested + ' [data-admin-subtab-target="admin-gallery-media-pdf"]';
    const pill = drawer + ' .tag-selected-pills > :first-child';
    const suggestionList = drawer + ' .tag-input-editor > [role="listbox"]';
    const option = suggestionList + ' > :first-child';
    const input = drawer + ' [data-tag-input]';
    const initialHash = await evaluate('view.location.href');
    const mountError = await evaluate(`new Promise(resolve => {
        const opener = document.getElementById('fixture-open-editor');
        const watch = new view.MutationObserver(() => {
            const body = document.querySelector('[data-admin-side-panel-body]');
            const error = body?.querySelector('.notice.is-alert');
            if (error || (body?.querySelector('[data-admin-tabs]')?.dataset.adminTabsBound === '1'
                && body?.querySelector('[data-tag-input]')?.dataset.tagSuggestionsBound === '1')) {
                watch.disconnect();
                resolve(error?.textContent || '');
            }
        });
        watch.observe(document.body, {subtree:true, childList:true, attributes:true});
        opener.focus();
        opener.click();
    })`);
    assert.equal(mountError, '', 'actual production editor fragment mounts');
    await evaluate(`(async () => {
        const dialog = document.querySelector('.admin-side-panel-dialog');
        await new Promise(resolve => view.requestAnimationFrame(resolve));
        const transitions = dialog.getAnimations().filter(animation => animation instanceof view.CSSTransition);
        await Promise.all(transitions.map(animation => animation.finished));
    })()`);

    const activeTab = {part: 'ui-tabs__item', named: true, contrast: 'text',
        attrs: {role: 'tab', 'aria-selected': 'true', tabindex: '0', 'aria-controls': true}};
    const inactiveTab = {...activeTab,
        attrs: {...activeTab.attrs, 'aria-selected': 'false', tabindex: '-1'}};
    await evaluate('document.activeElement?.blur()');
    assert.deepEqual(await evaluate(`(() => {
        const title = document.querySelector(${JSON.stringify(heading)});
        const dialog = title.closest('[role="dialog"]');
        return {
            name: title.localName === 'h2' && Boolean(title.textContent.trim())
                && dialog?.getAttribute('aria-labelledby') === title.id,
            modal: dialog?.getAttribute('aria-modal') === 'true',
        };
    })()`), {name: true, modal: true}, 'visible drawer title names the active dialog');
    await expectPart(registry, evaluate, save, 'button', {
        part: 'ui-button', tag: 'button', variants: ['ui-button--icon'],
        attrs: {type: 'submit', 'aria-label': 'Save gallery'}, named: true, contrast: 'icon',
    });
    assert.deepEqual(await evaluate(`(() => {
        const button = document.querySelector(${JSON.stringify(save)});
        const box = button.getBoundingClientRect();
        const target = ${narrow} ? ${minimumTouchTarget} : parseFloat(
            view.getComputedStyle(document.documentElement).getPropertyValue('--ui-control-height')
        );
        return {
            target: box.width === target && box.height === target,
            form: button.form?.getAttribute('id') === 'admin-gallery-settings-42',
            icon: button.querySelector('svg')?.getAttribute('aria-hidden') === 'true',
        };
    })()`), {target: true, form: true, icon: true}, 'Save keeps its native form and shared icon target');
    await expectPart(registry, evaluate, identity, 'tabs', {...activeTab, tag: 'a'});
    await expectPart(registry, evaluate, media, 'tabs', {...inactiveTab, tag: 'a'});
    await expectPart(registry, evaluate, disabledTab, 'tabs', {
        part: 'ui-tabs__item', tag: 'a', named: true,
        attrs: {role: 'tab', 'aria-disabled': 'true', 'aria-selected': 'false', tabindex: '-1', href: null},
    });
    await expectPart(registry, evaluate, pill, 'chip', {
        part: 'ui-chip-pill', tag: 'button', attrs: {type: 'button', 'aria-label': 'Remove shore'},
        named: true, contrast: 'text',
    });
    await expectPart(registry, evaluate, suggestionList, 'chip', {
        part: 'ui-chip-suggestions', tag: 'div', attrs: {role: 'listbox'}, hidden: false,
    });
    const suggestionPart = {part: 'ui-chip-suggestions__option', tag: 'button',
        attrs: {type: 'button', role: 'option'}, named: true, contrast: 'text'};
    await expectPart(registry, evaluate, option, 'chip', suggestionPart);
    assert.equal(await evaluate(`(() => {
        const field = document.querySelector(${JSON.stringify(input)});
        const suggestions = document.querySelector(${JSON.stringify(suggestionList)});
        return field.getAttribute('role') === 'combobox'
            && field.getAttribute('aria-autocomplete') === 'list'
            && field.getAttribute('aria-controls') === suggestions.id
            && field.getAttribute('aria-expanded') === 'true';
    })()`), true, 'the real enhanced field exposes its popup relationship');

    const rejected = await evaluate(`(() => {
        const componentContrast = ${componentContrast};
        const verify = ${componentViolations};
        const button = document.querySelector(${JSON.stringify(pill)});
        const oldClass = button.className;
        button.className = 'tag-selected-pill ui-chip ui-chip--link';
        const scope = verify(button, ${JSON.stringify(registry.chip)}, {part:'ui-chip-pill'});
        button.className = oldClass;
        const tab = document.querySelector(${JSON.stringify(identity)});
        tab.setAttribute('aria-selected', 'false');
        const state = verify(tab, ${JSON.stringify(registry.tabs)}, ${JSON.stringify(activeTab)});
        tab.setAttribute('aria-selected', 'true');
        return {scope, state};
    })()`);
    assert.ok(rejected.scope.some(error => error.startsWith('family:')),
        'dynamically rendered Admin pill fails with the public link family');
    assert.ok(rejected.state.some(error => error.startsWith('state:')),
        'wrong active representation fails despite a canonical class');
    assert.equal(await evaluate(`(() => {
        const nodes = [${JSON.stringify(pill)}, ${JSON.stringify(option)}, ${JSON.stringify(suggestionList)}].map(
            selector => document.querySelector(selector)
        );
        const read = node => {
            const style = view.getComputedStyle(node);
            return style.backgroundColor + ' ' + style.columnGap;
        };
        const before = nodes.map(read);
        const style = document.head.appendChild(document.createElement('style'));
        style.textContent = ${JSON.stringify(publicChipOverride)};
        const after = nodes.map(read);
        style.remove();
        return before.every((color, index) => color === after[index]);
    })()`), true, 'public tag appearance tokens leave Admin fill and spacing unchanged');

    const report = {
        heading: await expectContrast(evaluate, heading, 'text'),
        saveIcon: await expectContrast(evaluate, save, 'icon'),
        activeTab: await expectContrast(evaluate, identity, 'text'),
        inactiveTab: await expectContrast(evaluate, media, 'text'),
        pill: await expectContrast(evaluate, pill, 'text'),
        suggestion: await expectContrast(evaluate, option, 'text'),
    };
    await saveContentImage(evidence, captureScreenshot, evidenceName + '-mounted-tags.png');
    await evaluate(`document.querySelector(${JSON.stringify(input)}).focus()`);
    await pressContentKey(key, 'Escape');
    await expectPart(registry, evaluate, suggestionList, 'chip', {
        part: 'ui-chip-suggestions', tag: 'div', attrs: {role: 'listbox'}, hidden: true,
    });
    assert.equal(await evaluate(`(() => {
        const field = document.querySelector(${JSON.stringify(input)});
        return document.activeElement === field && field.getAttribute('aria-expanded') === 'false'
            && !document.querySelector('[data-admin-side-panel]').hidden;
    })()`), true, 'Escape dismisses suggestions and keeps the editor and native field focus');
    await pressContentKey(key, 'ArrowDown');
    assert.equal(await evaluate(`(() => {
        const field = document.querySelector(${JSON.stringify(input)});
        const active = document.querySelector(${JSON.stringify(option)});
        return document.activeElement === field && active.getAttribute('aria-selected') === 'true'
            && field.getAttribute('aria-activedescendant') === active.id;
    })()`), true, 'keyboard moves active suggestion without leaving the native field');
    await expectPart(registry, evaluate, option, 'chip', {
        ...suggestionPart, attrs: {...suggestionPart.attrs, 'aria-selected': 'true'},
    });
    report.activeSuggestion = await expectContrast(evaluate, option, 'text');
    await pressContentKey(key, 'Enter');
    assert.equal(await evaluate(`(() => {
        const field = document.querySelector(${JSON.stringify(input)});
        return field.form.elements.namedItem('tags').value === 'shore, marsh'
            && document.activeElement === field;
    })()`), true, 'native option activation updates the existing form payload and returns focus');
    await evaluate(`document.querySelector(${JSON.stringify(pill)}).focus()`);
    await pressContentKey(key, 'Enter');
    assert.equal(await evaluate(`(() => {
        const field = document.querySelector(${JSON.stringify(input)});
        return field.form.elements.namedItem('tags').value === 'marsh'
            && document.activeElement === field;
    })()`), true, 'native remove action preserves the remaining selected tag and returns focus');

    await evaluate(`document.querySelector(${JSON.stringify(identity)}).focus()`);
    await pressContentKey(key, 'ArrowRight');
    assert.equal(await evaluate(`document.activeElement === document.querySelector(${JSON.stringify(media)})
        && document.querySelector('#admin-edit-identity').hidden
        && !document.querySelector('#admin-edit-media').hidden`), true,
        'mounted top-level arrow key switches focus and panel state');
    assert.equal(await evaluate(`(() => {
        const sticky = document.querySelector(${JSON.stringify(save)});
        const top = document.querySelector(${JSON.stringify(topSave)});
        return sticky.getClientRects().length === 0 && top.getClientRects().length > 0
            && top.type === 'submit' && top.form === sticky.form;
    })()`), true, 'Media retains the visible native submit attached to the same settings form');
    report.focus = await expectContrast(evaluate, media, 'focus');
    await expectPart(registry, evaluate, nested, 'tabs', {
        part: 'ui-tabs', tag: 'div', variants: ['ui-tabs--nested'], attrs: {role: 'tablist'}, named: true,
    });
    await expectPart(registry, evaluate, images, 'tabs', {...activeTab, tag: 'button'});
    await expectPart(registry, evaluate, documents, 'tabs', {...inactiveTab, tag: 'button'});
    const subtabHeights = await evaluate(`[${JSON.stringify(images)}, ${JSON.stringify(documents)}].map(
        selector => document.querySelector(selector).getBoundingClientRect().height
    )`);
    if (narrow) {
        assert.ok(subtabHeights.every(height => height >= minimumTouchTarget),
            'mounted Media subtabs meet coarse-pointer hit heights: ' + subtabHeights.join(', '));
    }
    await evaluate(`document.querySelector(${JSON.stringify(images)}).focus()`);
    await pressContentKey(key, 'ArrowRight');
    assert.equal(await evaluate(`(() => {
        const selected = document.querySelector(${JSON.stringify(documents)});
        const panel = document.getElementById(selected.getAttribute('aria-controls'));
        return document.activeElement === selected && selected.getAttribute('aria-selected') === 'true'
            && panel.getAttribute('role') === 'tabpanel' && panel.getAttribute('aria-labelledby') === selected.id
            && !panel.hidden && document.getElementById('admin-gallery-media-images').hidden
            && document.querySelector('input[name="return_media_section"]').value === 'pdf'
            && document.querySelector('#admin-gallery-settings-42').elements.namedItem('tags').value === 'marsh';
    })()`), true, 'nested activation retains the actual payload, focus, and tabpanel associations');
    assert.equal(await evaluate('view.location.href'), initialHash, 'mounted tabs preserve the host location');
    report.nestedFocus = await expectContrast(evaluate, documents, 'focus');
    await saveContentImage(evidence, captureScreenshot, evidenceName + '-mounted-tabs.png');

    await setMediaFeatures([
        {name: 'forced-colors', value: 'active'},
        {name: 'prefers-reduced-motion', value: 'reduce'},
    ]);
    try {
        assert.equal(await evaluate(`(() => {
            const item = document.querySelector(${JSON.stringify(documents)});
            const style = view.getComputedStyle(item);
            return view.matchMedia('(forced-colors: active)').matches
                && view.matchMedia('(prefers-reduced-motion: reduce)').matches
                && style.outlineStyle !== 'none' && style.transitionDuration === '0s'
                && style.borderBottomColor !== style.backgroundColor;
        })()`), true, 'mounted active tab keeps focus and indicator under forced colors and reduced motion');
    } finally {
        await setMediaFeatures([]);
    }
    return report;
}

/**
 * Check read-only catalog variants and exercise hidden and mixed negative controls.
 * @param {Record<string, RenderedFamilyContract>} registry PHP component contracts by family.
 * @param {Evaluate} evaluate Shared catalog document evaluator.
 * @return {Promise<void>} Asserts native controls, navigation, row headings and contrast.
 */
async function checkContentCatalog(registry, evaluate) {
    const actions = '[data-catalog-section=actions]';
    const switches = '[data-catalog-section=switches]';
    const hidden = actions + ' button[hidden]';
    const disabled = actions + ' button[disabled]';
    const danger = actions + ' [data-catalog-component=danger]';
    const preference = switches + ' input[checked]';
    const badge = '[data-catalog-component=badge]';
    const currentDestination = '[data-catalog-section=navigation] a[href="#catalog-heading-navigation"]';
    const rowHeading = '[data-catalog-section=table] tbody tr:first-child > :first-child';
    const hiddenPart = {part: 'ui-button', tag: 'button', attrs: {type: 'button'}, hidden: true};

    await expectPart(registry, evaluate, hidden, 'button', hiddenPart);
    await expectPart(registry, evaluate, disabled, 'button', {
        part: 'ui-button', tag: 'button', attrs: {type: 'button'}, named: true, disabled: true,
    });
    await expectPart(registry, evaluate, danger, 'button', {
        part: 'ui-button', tag: 'button', variants: ['ui-button--danger'], named: true,
        attrs: {type: 'button'}, contrast: 'text',
    });
    await expectPart(registry, evaluate, currentDestination, 'navigation', {
        part: 'ui-navigation__link', tag: 'a', named: true, contrast: 'text',
        attrs: {href: true, 'aria-current': 'page', role: null},
    });
    await expectPart(registry, evaluate, rowHeading, 'table', {
        part: 'ui-table__row-heading', tag: 'th', attrs: {scope: 'row'}, contrast: 'text',
    });
    await expectPart(registry, evaluate, preference, 'switch', {
        part: 'ui-switch', tag: 'input', attrs: {type: 'checkbox'}, checked: true, named: true,
    });
    await evaluate(`document.querySelector(${JSON.stringify(preference)}).indeterminate = true`);
    await expectPart(registry, evaluate, preference, 'switch', {
        part: 'ui-switch', tag: 'input', attrs: {type: 'checkbox'}, checked: 'mixed', named: true,
    });
    await evaluate(`document.querySelector(${JSON.stringify(preference)}).indeterminate = false`);
    await expectPart(registry, evaluate, badge, 'chip', {
        part: 'ui-chip-badge', tag: 'span', attrs: {'data-ui-state': true, role: null}, contrast: 'text',
    });
    const exposed = await evaluate(`(() => {
        const componentContrast = ${componentContrast};
        const verify = ${componentViolations};
        const sheet = document.head.appendChild(document.createElement('style'));
        const control = document.querySelector(${JSON.stringify(hidden)});
        sheet.textContent = ${JSON.stringify(hidden + ' { display:inline-flex !important; }')};
        const result = verify(control, ${JSON.stringify(registry.button)}, ${JSON.stringify(hiddenPart)});
        sheet.remove();
        return result;
    })()`);
    assert.ok(exposed.some(error => error.startsWith('visibility:')), 'hidden action exposure is rejected');
}

/**
 * Verify the new component families without starting another browser process.
 * @param {ContentBrowser} browser Existing Chromium interaction adapters.
 * @param {string} palette Light or dark Theme applied to the production pages.
 * @param {ContentFixtureOptions} options Registry and evidence inputs for the fixture.
 * @return {Promise<{publicContent:object,adminContent:object,mountedContent:object}>} Rendered contrast reports for all three production contexts.
 */
export async function checkNavigationAndContent(browser, palette, options) {
    const {evaluate} = browser;
    try {
        const publicPage = await openContentFrame(evaluate, 'content-public-' + palette);
        const publicContent = await checkPublicContent(publicPage, browser, options);
        const adminPage = await openContentFrame(evaluate, 'content-admin-' + palette);
        const adminContent = await checkAdminContent(adminPage, browser, options);
        const mountedContent = await checkMountedContent(adminPage, browser, options);
        await evaluate('document.getElementById("fixture-content-frame").remove()');
        await checkContentCatalog(options.registry, evaluate);
        return {publicContent, adminContent, mountedContent};
    } finally {
        await evaluate('document.getElementById("fixture-content-frame")?.remove()');
    }
}
