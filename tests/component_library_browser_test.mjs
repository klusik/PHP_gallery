/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/component_library_browser_test.mjs
 * Module Type: Browser Regression Test
 * Purpose: Verify real shared UI controls under the production stylesheet cascade.
 * Responsibilities: Compare catalog and pilot presentation, native states and retained screenshots.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdir, readFile, writeFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

import {
    componentExpression, componentViolations, stage3Contrast, stage3Expression, stage3Violations,
} from './support/stage3_rendered_contract.mjs';
import {checkNavigationAndContent} from './support/navigation_content_browser_checks.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const executable = process.argv[2];
const php = process.argv[3] || process.env.PHP_BINARY || 'php';
if (!executable || executable === 'disabled') {
    console.log('SKIP component library browser: Chromium executable unavailable.');
    process.exit(0);
}

/**
 * Desktop and narrow sample viewports.
 * Type: objects with width and height in CSS pixels. Units: pixels.
 * Scope: the two owned catalog screenshot journeys. Consumers: Chromium fixture.
 * Rationale: compare a normal Admin viewport to a 390px mobile/coarse viewport.
 */
const viewports = {desktop: {width: 1280, height: 900}, narrow: {width: 390, height: 844}};
/**
 * Bound one fixture journey.
 * Type: integer. Units: milliseconds. Scope: one browser startup and assertion sequence.
 * Consumers: runHeadlessBrowserFixture(). Rationale: allow confined iframe loads,
 *   production help activation and screenshot capture with room for cleanup.
 */
const deadlineMs = 25000;
/**
 * Minimum coarse-pointer target and test override to distinguish shared role geometry.
 * Type: integers. Units: CSS pixels. Scope: fixture control size assertions.
 * Consumers: catalog and pilot geometry check. Rationale: 44 is the design minimum;
 *   52 is an intentionally distinguishable Custom CSS token value above that minimum.
 */
const minimumTouchTarget = 44;
const overrideControlHeight = 52;
/**
 * WCAG AA minimum contrast for normal-size text.
 * Type: number. Units: foreground/background luminance ratio.
 * Scope: rendered registration completion notice under either Theme.
 * Consumers: legacy notice browser assertion. Rationale: WCAG 2.2 criterion 1.4.3.
 */
const minimumNoticeContrast = 4.5;

const evidence = path.join(root, 'cache', 'test-audit', 'component-library');
const fixture = path.join(root, 'tests/support/component_library_render_fixture.php');
const registry = JSON.parse(execFileSync(php, [fixture, 'stage3-registry'], {
    encoding: 'utf8', windowsHide: true,
}));
const galleryTable = execFileSync(php, [
    path.join(root, 'tests/support/admin_gallery_tree_render_fixture.php'),
], {encoding: 'utf8', windowsHide: true});
const pages = new Map();
for (const mode of [
    'catalog-light', 'catalog-dark', 'settings', 'mounted', 'standalone',
    'anonymous-login', 'authenticated-login', 'preview-login',
    'legacy-notice-light', 'legacy-notice-dark',
    'content-editor', 'content-admin-light', 'content-admin-dark',
    'content-public-light', 'content-public-dark',
]) {
    let markup = execFileSync(php, [fixture, mode], {encoding: 'utf8', windowsHide: true});
    if (mode.startsWith('content-admin-')) {
        markup = markup.replace('<!-- PRODUCTION_GALLERY_TABLE -->', galleryTable);
    }
    pages.set(`/${mode}`, markup);
}

const localizedTitles = {
    en: {
        title: 'Review sample',
        tab: 'Photographs and artwork from the northern shoreline',
        subtab: 'Grid',
        trail: 'Breadcrumb navigation',
    },
    cs: {
        title: 'Zkontrolovat ukázku',
        tab: 'Fotografie a výtvarná díla ze severního pobřeží',
        subtab: 'Mřížka',
        trail: 'Drobečková navigace',
    },
    de: {
        title: 'Beispiel prüfen',
        tab: 'Fotografien und Kunstwerke von der nördlichen Küste',
        subtab: 'Raster',
        trail: 'Brotkrumennavigation',
    },
    sv: {
        title: 'Granska exemplet',
        tab: 'Fotografier och konstverk från den norra stranden',
        subtab: 'Rutnät',
        trail: 'Brödsmulenavigering',
    },
};
for (const locale of Object.keys(localizedTitles)) {
    pages.set('/localized-' + locale, execFileSync(php, [fixture, 'catalog-dark', locale], {
        encoding: 'utf8', windowsHide: true,
    }));
}

const server = createServer(async (request, response) => {
    const pathname = new URL(request.url, 'http://127.0.0.1').pathname;
    if (pages.has(pathname) && request.method === 'GET') {
        response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'}).end(pages.get(pathname));
        return;
    }
    if (!/^\/public\/assets\/[\w/-]+\.(?:css|js|jpg)$/.test(pathname)) {
        response.writeHead(404).end();
        return;
    }
    try {
        const type = pathname.endsWith('.css') ? 'text/css'
            : (pathname.endsWith('.js') ? 'text/javascript' : 'image/jpeg');
        const bytes = await readFile(path.join(root, pathname.slice(1)));
        response.writeHead(200, {'Content-Type': type}).end(bytes);
    } catch (error) {
        response.writeHead(error.code === 'ENOENT' ? 404 : 500).end();
    }
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
await mkdir(evidence, {recursive: true});


try {
    for (const [mode, viewport] of Object.entries(viewports)) {
        const narrow = mode === 'narrow';
        const palette = narrow ? 'dark' : 'light';
        const {result} = await runHeadlessBrowserFixture(executable,
            `${origin}/catalog-${palette}`, 'component-library-', {
                viewport, timeoutMs: deadlineMs, touchEmulation: narrow,
                identity: `component-library-${mode}`,
                interact: async ({evaluate, key, mouse, captureScreenshot, setMediaFeatures}) => {
                    const initial = await evaluate(`(async () => {
                        if (document.readyState !== 'complete') {
                            await new Promise(resolve => window.addEventListener('load', resolve, {once:true}));
                        }
                        await document.querySelector('.component-catalog-photo img').decode();
                        const field = document.getElementById('catalog-email');
                        const required = document.getElementById('catalog-required');
                        const hidden = document.querySelector('[data-catalog-section=actions] button[hidden]');
                        const help = document.querySelector('[data-catalog-section=help] button.ui-help__trigger');
                        const checks = {
                            palette: document.querySelector('[data-catalog-palette]').dataset.catalogPalette,
                            height: field.getBoundingClientRect().height,
                            helpWidth: help.getBoundingClientRect().width,
                            helpHeight: help.getBoundingClientRect().height,
                            hidden: getComputedStyle(hidden).display === 'none',
                            disabled: document.getElementById('catalog-disabled').disabled,
                            readonly: document.getElementById('catalog-readonly').readOnly,
                            invalid: field.getAttribute('aria-invalid') === 'true' && !field.validity.valid,
                            required: required.validity.valueMissing && required.labels.length === 1,
                            description: field.getAttribute('aria-describedby').split(' ').every(id => !!document.getElementById(id)),
                            lacksForms: document.querySelector('[data-component-catalog] form') === null,
                            nativeSelect: document.querySelector('#catalog-select').options.length,
                            fits: document.documentElement.scrollWidth <= innerWidth,
                        };
                        required.focus();
                        return checks;
                    })()`);
                    assert.equal(initial.palette, palette);
                    for (const key of ['hidden', 'disabled', 'readonly', 'invalid', 'required', 'description', 'lacksForms', 'fits']) {
                        assert.equal(initial[key], true, `${mode} ${key}`);
                    }
                    assert.ok(initial.nativeSelect > 1, 'select lists real options');
                    const catalogField = {part: 'ui-field__control', tag: 'input', named: true,
                        attrs: {'aria-invalid': 'true'}};
                    assert.deepEqual(await evaluate(componentExpression(
                        '#catalog-email', registry.field, catalogField,
                    )), [], 'invalid field keeps the shared appearance in its native state');
                    assert.deepEqual(await evaluate(componentExpression(
                        '[data-catalog-section=disclosure] .ui-disclosure--flat', registry.disclosure,
                        {part: 'ui-disclosure', tag: 'details', variants: ['ui-disclosure--flat']},
                    )), [], 'flat disclosure uses the registered native variant');
                    const fieldProbes = await evaluate(`(() => {
                        const verify = ${componentViolations};
                        const field = document.getElementById('catalog-email');
                        const contract = ${JSON.stringify(registry.field)};
                        const expected = ${JSON.stringify(catalogField)};
                        const layout = field.style.cssText;
                        const override = document.head.appendChild(document.createElement('style'));
                        try {
                            field.style.insetInlineStart = '0px';
                            const layoutOnly = verify(field, contract, expected);
                            field.style.cssText = layout;
                            field.style.setProperty('border-radius', '21px');
                            const inline = verify(field, contract, expected);
                            field.style.cssText = layout;
                            override.textContent = '#catalog-email { background-color: rgb(1, 2, 3); }';
                            const appearance = verify(field, contract, expected);
                            return {layoutOnly, inline, appearance};
                        } finally {
                            field.style.cssText = layout;
                            override.remove();
                        }
                    })()`);
                    assert.deepEqual(fieldProbes.layoutOnly, [], 'feature-owned inline placement remains valid');
                    assert.ok(fieldProbes.inline.some(error => error.startsWith('inline:')),
                        'owned inline field appearance is rejected');
                    assert.ok(fieldProbes.appearance.some(error => error.startsWith('appearance:')
                        && error.includes('background-color')), 'the actual CSS cascade mismatch is rejected');
                    for (const state of registry.feedback.states) {
                        const selector = '[data-catalog-section="feedback"] [data-ui-state="' + state + '"]';
                        assert.deepEqual(await evaluate(stage3Expression(selector, {
                            family: 'feedback', state, notice: ['warning', 'error'].includes(state),
                        })), [], 'catalog feedback ' + state);
                    }
                    for (const state of registry.progress.states) {
                        const selector = '[data-catalog-section="progress"] [data-ui-state="' + state + '"]';
                        const measured = ['transferring', 'complete', 'running', 'paused'].includes(state);
                        assert.deepEqual(await evaluate(stage3Expression(selector, {
                            family: 'progress', state,
                            mode: measured ? 'determinate' : 'indeterminate',
                        })), [], 'catalog progress ' + state);
                        assert.equal(await evaluate(`document.querySelector(${JSON.stringify(selector)} + ' progress').hidden`),
                            ['ready', 'failed', 'cancelled'].includes(state), 'catalog progress visibility ' + state);
                    }
                    assert.deepEqual(await evaluate(stage3Expression('#catalog-example-dialog', {
                        family: 'dialog', modal: false,
                    })), [], 'closed catalog dialog');
                    await evaluate(`(() => {
                        const opener = document.querySelector('[data-catalog-dialog-open]');
                        opener.focus();
                        opener.click();
                    })()`);
                    assert.deepEqual(await evaluate(stage3Expression('#catalog-example-dialog', {
                        family: 'dialog', modal: true,
                    })), [], 'open catalog dialog');
                    await writeFile(path.join(evidence, `${palette}-${mode}-dialog.png`),
                        Buffer.from(await captureScreenshot(), 'base64'));
                    await key('keyDown', 'Escape');
                    await key('keyUp', 'Escape');
                    assert.equal(await evaluate(`
                        !document.getElementById('catalog-example-dialog').open
                        && document.activeElement.matches('[data-catalog-dialog-open]')
                    `), true, 'native Escape closes dialog and returns focus to opener');
                    const rejected = await evaluate(`(() => {
                        const verify = ${stage3Violations};
                        const host = document.createElement('div');
                        document.body.append(host);
                        const template = document.querySelector(
                            '[data-catalog-section=feedback] [data-ui-state=warning]'
                        );
                        const specimen = template.cloneNode(true);
                        host.append(specimen);
                        const expected = {family:'feedback', state:'warning', notice:true};
                        const results = [verify(specimen, expected)];
                        specimen.classList.remove('ui-feedback');
                        results.push(verify(specimen, expected));
                        specimen.classList.add('ui-feedback');
                        specimen.classList.remove('ui-feedback--notice');
                        results.push(verify(specimen, expected));
                        specimen.classList.add('ui-feedback--notice');
                        specimen.dataset.uiState = 'invented';
                        results.push(verify(specimen, expected));
                        specimen.dataset.uiState = 'warning';
                        specimen.style.color = 'red';
                        results.push(verify(specimen, expected));
                        specimen.removeAttribute('style');
                        const override = document.createElement('style');
                        override.textContent = '[data-fixture-competing] { background: red !important; }';
                        host.append(override);
                        specimen.dataset.fixtureCompeting = '';
                        results.push(verify(specimen, expected));
                        host.insertAdjacentHTML('beforeend',
                            '<div class="ui-progress" data-ui-state="confirming"><div class="ui-progress__bar"></div></div>');
                        results.push(verify(host.lastElementChild, {family:'progress', state:'confirming'}));
                        host.remove();
                        document.getElementById('catalog-required').focus();
                        return results;
                    })()`);
                    const reasons = ['family:', 'variant:', 'state:', 'inline:', 'appearance:', 'structure:'];
                    assert.deepEqual(rejected[0], [], 'canonical dynamically inserted feedback');
                    for (const [index, reason] of reasons.entries()) {
                        assert.ok(rejected[index + 1].some(error => error.startsWith(reason)), reason);
                    }
                    if (narrow) {
                        assert.ok(initial.height >= minimumTouchTarget, 'field meets touch geometry');
                        assert.ok(Math.min(initial.helpWidth, initial.helpHeight) >= minimumTouchTarget, 'help meets touch geometry');
                    }
                    await key('keyDown', 'Tab');
                    await key('keyUp', 'Tab');
                    assert.ok(await evaluate(`document.activeElement.matches('.ui-field__control:focus-visible') && parseFloat(getComputedStyle(document.activeElement).outlineWidth) > 0`), 'native tab shows focus');
                    await evaluate(`document.querySelector('[data-catalog-section=help] button').click()`);
                    assert.equal(await evaluate(`document.getElementById('catalog-layout-help').matches(':popover-open')`), true);
                    await key('keyDown', 'Escape');
                    await key('keyUp', 'Escape');
                    assert.equal(await evaluate(`document.getElementById('catalog-layout-help').matches(':popover-open')`), false);
                    await writeFile(path.join(evidence, `${palette}-${mode}.png`), Buffer.from(await captureScreenshot(), 'base64'));

                    await setMediaFeatures([
                        {name: 'forced-colors', value: 'active'},
                        {name: 'prefers-reduced-motion', value: 'reduce'},
                    ]);
                    const accessible = await evaluate(`(() => {
                        const progress = document.querySelector(
                            '[data-catalog-section=progress] [data-ui-state=confirming] progress'
                        );
                        const dialog = document.getElementById('catalog-example-dialog');
                        const notice = document.querySelector(
                            '[data-catalog-section=feedback] [data-ui-state=warning]'
                        );
                        dialog.showModal();
                        const dialogStyle = getComputedStyle(dialog);
                        const bar = getComputedStyle(progress);
                        const noticeStyle = getComputedStyle(notice);
                        return {
                            media: matchMedia('(forced-colors: active)').matches
                                && matchMedia('(prefers-reduced-motion: reduce)').matches,
                            contrast: noticeStyle.color !== noticeStyle.backgroundColor
                                && bar.color !== bar.backgroundColor,
                            steady: bar.animationName === 'none' && bar.backgroundImage.includes('gradient'),
                            dialog: dialogStyle.boxShadow === 'none'
                                && dialogStyle.scrollBehavior === 'auto' && dialogStyle.borderTopWidth === '2px',
                        };
                    })()`);
                    assert.deepEqual(accessible, {media: true, contrast: true, steady: true, dialog: true});
                    await evaluate(`document.getElementById('catalog-example-dialog').close()`);
                    await setMediaFeatures([]);

                    if (narrow) {
                        const localized = await evaluate(`(async () => {
                            const verify = ${stage3Violations};
                            return Promise.all(${JSON.stringify(Object.keys(localizedTitles))}.map(async locale => {
                                const frame = document.createElement('iframe');
                                frame.title = locale;
                                frame.style.width = '100%';
                                frame.style.border = '0';
                                const loaded = new Promise(resolve => frame.addEventListener('load', resolve, {once:true}));
                                frame.src = '/localized-' + locale;
                                document.body.append(frame);
                                await loaded;
                                const doc = frame.contentDocument;
                                const dialog = doc.getElementById('catalog-example-dialog');
                                const report = {
                                    locale: doc.documentElement.lang,
                                    title: dialog.querySelector('.ui-dialog__title').textContent,
                                    tab: doc.querySelector('[data-admin-tab-target="catalog-tab-layout"]').textContent.trim(),
                                    subtab: doc.querySelector('[data-admin-subtab-target="catalog-subtab-grid"]').textContent.trim(),
                                    trail: doc.querySelector('[data-catalog-section=navigation] nav').getAttribute('aria-label'),
                                    violations: verify(dialog, {family:'dialog', modal:false}),
                                    fits: doc.documentElement.scrollWidth <= frame.contentWindow.innerWidth,
                                };
                                frame.remove();
                                return report;
                            }));
                        })()`);
                        assert.deepEqual(localized, Object.entries(localizedTitles).map(([locale, titles]) => ({
                            locale, ...titles, violations: [], fits: true,
                        })));
                    }

                    const legacyNotice = await evaluate(`(async () => {
                        const frame = document.createElement('iframe');
                        frame.title = 'Legacy registration notice';
                        const loaded = new Promise(resolve => frame.addEventListener('load', resolve, {once:true}));
                        frame.src = '/legacy-notice-${palette}';
                        document.body.append(frame);
                        await loaded;
                        try {
                            const doc = frame.contentDocument;
                            const notice = doc.querySelector('.notice');
                            const style = frame.contentWindow.getComputedStyle(notice);
                            const foreground = style.color;
                            const background = style.backgroundColor;
                            return (${stage3Contrast})(foreground, background, doc);
                        } finally {
                            frame.remove();
                        }
                    })()`);
                    assert.ok(legacyNotice.opaque, 'Legacy notice text and surface resolve to opaque colors');
                    assert.equal(legacyNotice.darkerSurface, palette === 'dark', 'Legacy notice uses the expected Theme');
                    assert.ok(legacyNotice.contrast >= minimumNoticeContrast,
                        `Legacy notice ${palette} contrast ${legacyNotice.contrast} is below WCAG AA`);

                    const pilotStyles = await evaluate(`(async () => {
                        const read = async (mode, selector) => {
                            const frame = document.createElement('iframe');
                            frame.title = mode;
                            const ready = new Promise(resolve => frame.addEventListener('load', resolve, {once:true}));
                            frame.src = '/' + mode;
                            document.body.append(frame);
                            await ready;
                            const doc = frame.contentDocument;
                            const control = doc.querySelector(selector);
                            const submit = mode.endsWith('-login')
                                ? control.form.querySelector('button.ui-button[type="submit"]') : null;
                            const verifyPart = ${componentViolations};
                            const controlAppearance = submit ? [
                                ...verifyPart(control, ${JSON.stringify(registry.field)}, {
                                    part: 'ui-field__control', tag: 'input', named: true,
                                }),
                                ...verifyPart(submit, ${JSON.stringify(registry.button)}, {
                                    part: 'ui-button', tag: 'button', named: true,
                                }),
                            ] : [];
                            const appearance = () => {
                                const css = frame.contentWindow.getComputedStyle(control);
                                return [css.color, css.backgroundColor, css.borderColor, css.borderRadius,
                                    css.fontFamily, css.getPropertyValue('--ui-surface-bg')];
                            };
                            const beforeAppearance = appearance();
                            const before = control.getBoundingClientRect().height;
                            const submitBefore = submit?.getBoundingClientRect().height;
                            const style = doc.createElement('style');
                            style.textContent = ':root { --ui-control-height: ${overrideControlHeight}px;'
                                + ' --ui-surface-bg: #dae4ef; --ui-surface-subtle: #182028; }';
                            doc.head.append(style);
                            const afterAppearance = appearance();
                            const after = control.getBoundingClientRect().height;
                            const submitAfter = submit?.getBoundingClientRect().height;
                            const assets = [...doc.querySelectorAll('link[rel=stylesheet]')].map(link => link.getAttribute('href'));
                            const validation = mode.endsWith('-login')
                                ? control.validity.valueMissing && control.labels.length === 1
                                    && !!doc.querySelector('input[name=viewer_csrf_token]') : true;
                            let settingsHelp;
                            let settingsStage3;

                            if (mode === 'settings') {
                                const verify = ${stage3Violations};
                                settingsStage3 = ['changes', 'feedback'].flatMap(hook => verify(
                                    doc.querySelector('[data-admin-settings-' + hook + ']'),
                                    {family:'feedback', state:'info', hidden:hook === 'feedback'}
                                ));
                                const trigger = doc.querySelector('.ui-help__trigger');
                                const panel = doc.querySelector('.ui-help__panel');
                                const toggled = new Promise(resolve => panel.addEventListener('toggle', resolve, {once:true}));
                                trigger.click();
                                await toggled;
                                const bounds = panel.getBoundingClientRect();
                                const workspace = doc.querySelector('.admin-settings-page').getBoundingClientRect();
                                settingsHelp = bounds.left >= workspace.left && bounds.right <= workspace.right;
                            }
                            const surfaceSelector = mode === 'settings' ? 'fieldset.form-grid'
                                : mode.endsWith('-login') ? '.viewer-login' : null;
                            let surfaceMatch = null;
                            if (surfaceSelector) {
                                const surface = control.closest(surfaceSelector);
                                const reference = doc.body.appendChild(doc.createElement('div'));
                                const variant = mode === 'settings' ? '' : 'ui-surface--subtle';
                                reference.className = variant ? 'ui-surface ' + variant : 'ui-surface';
                                const modifiers = surface && Array.from(surface.classList).filter(name => name.startsWith('ui-surface--'));
                                const expectedModifiers = variant ? [variant] : [];
                                const actual = surface && frame.contentWindow.getComputedStyle(surface);
                                const canonical = frame.contentWindow.getComputedStyle(reference);
                                surfaceMatch = Boolean(surface?.classList.contains('ui-surface')
                                    && JSON.stringify(modifiers) === JSON.stringify(expectedModifiers)
                                    && actual.backgroundColor === canonical.backgroundColor
                                    && actual.borderRadius === canonical.borderRadius
                                    && actual.borderColor === canonical.borderColor
                                    && actual.backdropFilter === canonical.backdropFilter
                                    && actual.color === canonical.color);
                            }
                            frame.remove();
                            return {before, after, submitBefore, submitAfter, assets, validation,
                                settingsHelp, settingsStage3, surfaceMatch, controlAppearance,
                                beforeAppearance, afterAppearance};
                        };
                        return Promise.all([
                            read('settings', '#admin-setting-site_name'),
                            read('mounted', '.ui-disclosure__summary'),
                            read('anonymous-login', '#viewer-login-email'),
                            read('authenticated-login', '#viewer-login-email'),
                            read('preview-login', '#viewer-login-email'),
                            read('standalone', '.ui-disclosure__summary'),
                        ]);
                    })()`);
                    const [settings, mounted, anonymous, authenticated, preview, standalone] = pilotStyles;
                    assert.deepEqual(mounted.beforeAppearance, standalone.beforeAppearance, 'mounted Admin uses standalone roles in saturated green');
                    assert.deepEqual(mounted.afterAppearance, mounted.beforeAppearance, 'public root override does not recolor the mounted control');
                    assert.equal(mounted.after, mounted.before, 'public root override does not resize the mounted control');
                    const publicPilots = [anonymous, authenticated, preview];
                    for (const pilot of [settings, ...publicPilots, standalone]) {
                        assert.ok(pilot.after > pilot.before && pilot.after >= overrideControlHeight, 'one shared token reaches each pilot');
                        assert.ok(pilot.validation, 'viewer form keeps its native validation, label and CSRF');
                    }
                    assert.deepEqual(pilotStyles[2].assets, pilotStyles[4].assets, 'anonymous preview uses public assets');
                    assert.equal(pilotStyles[0].surfaceMatch, true, 'Settings group uses the canonical standard surface');
                    assert.ok(publicPilots.every(pilot => pilot.surfaceMatch),
                        'public login uses the canonical subtle surface in each public context');
                    assert.deepEqual(pilotStyles.flatMap(pilot => pilot.controlAppearance), [],
                        'the three installed public login contexts keep canonical field and action appearance');
                    assert.ok(publicPilots.every(pilot => pilot.submitAfter > pilot.submitBefore
                        && pilot.submitAfter >= overrideControlHeight),
                    'one authored token sizes the field and the native action across public contexts');
                    assert.deepEqual(pilotStyles[0].settingsStage3, [], 'rendered Settings feedback');
                    assert.equal(pilotStyles[0].settingsHelp, true, 'Settings help fits in its usable workspace');
                    assert.ok(pilotStyles[3].assets.includes('/public/assets/styles/side-panel.css'), 'authenticated public carries mounted Admin assets');
                    const content = await checkNavigationAndContent(
                        {evaluate, key, mouse, captureScreenshot, setMediaFeatures}, palette, {
                            registry, evidence, evidenceName: palette + '-' + mode, narrow, minimumTouchTarget,
                        },
                    );
                    await writeFile(path.join(evidence, `${palette}-${mode}.json`), JSON.stringify({
                        initial, pilotStyles, legacyNotice, viewport, ...content,
                    }, null, 2));
                    await evaluate(`document.getElementById('results').textContent = 'BROWSER PASS ${mode} Component Library';`);
                },
            });
        assert.match(result, /^BROWSER PASS /);
    }
} finally {
    await new Promise(resolve => server.close(resolve));
}
console.log('PASS production component library, shared token propagation and responsive browser states');
