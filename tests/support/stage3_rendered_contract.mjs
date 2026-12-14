/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/stage3_rendered_contract.mjs
 * Module Type: Browser Fixture Support
 * Purpose: Check rendered Stage 3 component semantics and appearance.
 * Responsibilities: Compare audited nodes with canonical references in their active Theme.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/**
 * Inspect a rendered component in the browser, including dynamically mounted markup.
 * @param {Element|null} element Root selected by the audited workflow's independent feature hook.
 * @param {{family:string,state?:string,notice?:boolean,anchored?:boolean,mode?:string,hidden?:boolean,modal?:boolean}} expected Audited family, variant and observed workflow state expectations.
 * @return {string[]} Deterministic contract violations; empty for a compliant component.
 */
export function stage3Violations(element, expected) {
    const {family, state, notice = false, anchored = false, mode, hidden, modal} = expected;
    const owner = 'ui-' + family;
    const errors = [];
    if (!element?.classList.contains(owner)) return ['family: expected .' + owner];

    const doc = element.ownerDocument;
    const view = doc.defaultView;
    if (![...doc.styleSheets].some(sheet =>
        sheet.href && new URL(sheet.href, doc.baseURI).pathname.endsWith('/' + owner + '.css')
        && sheet.cssRules.length > 0)) {
        errors.push('stylesheet: missing canonical ' + family + ' owner');
    }
    const computed = (node, pseudo) => view.getComputedStyle(node, pseudo);
    const parts = [[element, owner, []]];
    const part = (suffix, tag, properties) => {
        const name = owner + '__' + suffix;
        const nodes = [...element.querySelectorAll('.' + name)];
        if (nodes.length !== 1 || (tag && nodes[0]?.localName !== tag)) {
            errors.push('structure: expected one ' + name);
            return null;
        }
        parts.push([nodes[0], name, properties]);
        return nodes[0];
    };
    const resolves = (node, attribute, scope = doc) => {
        const ids = node.getAttribute(attribute)?.trim().split(/\s+/) || [];
        return ids.length > 0 && ids.every(id => {
            const target = doc.getElementById(id);
            return target?.textContent.trim() && scope.contains(target);
        });
    };
    const surface = [
        'background-color', 'border-radius', 'border-top-color',
        'border-top-style', 'border-top-width',
    ];
    const properties = ['color'];
    parts[0][2] = properties;
    if (state !== undefined && element.dataset.uiState !== state) {
        errors.push('state: expected ' + state + ', got ' + element.dataset.uiState);
    }
    if (hidden !== undefined && (element.hidden !== hidden
        || (hidden && computed(element).display !== 'none'))) {
        errors.push('visibility: expected hidden=' + hidden);
    }

    const variants = [...element.classList].filter(token => token.startsWith(owner + '--'));
    const variant = notice ? 'ui-feedback--notice' : anchored ? 'ui-dialog--anchored' : null;
    if (variants.length !== Number(variant !== null) || (variant && !variants.includes(variant))) {
        errors.push('variant: expected ' + (variant ?? 'default'));
    }
    if (family === 'feedback') {
        if (element.hasAttribute('aria-live') && !['off', 'polite', 'assertive']
            .includes(element.getAttribute('aria-live'))) {
            errors.push('live region: invalid aria-live');
        }

        properties.push(
            ...surface, 'border-inline-start-color', 'border-inline-start-width',
            'font-size', 'line-height', 'overflow-wrap',
        );
    }
    if (family === 'progress') {
        properties.push('display');
        const bar = part('bar', 'progress', [
            ...surface, 'appearance', 'background-image', 'color',
        ]);
        if (bar) {
            if (!(bar.getAttribute('aria-label')?.trim() || resolves(bar, 'aria-labelledby')
                || [...bar.labels].some(label => label.textContent.trim()))) {
                errors.push('label: progress requires an accessible name');
            }
            if (mode && bar.hasAttribute('value') !== (mode === 'determinate')) {
                errors.push('measurement: expected ' + mode);
            }
            if (bar.hasAttribute('value')) {
                const value = Number(bar.getAttribute('value'));
                if (!bar.getAttribute('value').trim() || !Number.isFinite(value)
                    || value < 0 || value > bar.max || value !== bar.value) {
                    errors.push('measurement: invalid progress value');
                }
            }
        }
    }
    if (family === 'dialog') {
        properties.push(...surface, 'box-shadow', 'backdrop-filter');
        const title = part('title', null, []);
        part('body', null, []);
        part('actions', null, ['display', 'flex-wrap']);
        if (element.localName !== 'dialog') errors.push('structure: expected native dialog');
        if (title && (element.getAttribute('aria-labelledby') !== title.id
            || !resolves(element, 'aria-labelledby', element))) {
            errors.push('label: dialog must reference its canonical title');
        }
        if (modal !== undefined && (element.matches(':modal') !== modal
            || element.hasAttribute('open') !== modal)) {
            errors.push('modality: expected modal=' + modal);
        }
        const descriptionIds = element.getAttribute('aria-describedby');
        if (descriptionIds && !descriptionIds.trim().split(/\s+/)
            .every(id => element.contains(doc.getElementById(id)))) {
            errors.push('description: unresolved aria-describedby');
        }
    }

    // The sibling inherits the same Theme, typography and direction. Remove private
    // feature hooks and presentation overrides while preserving native state.
    const reference = element.cloneNode(true);
    const sourceNodes = [element, ...element.querySelectorAll('*')];
    const referenceNodes = [reference, ...reference.querySelectorAll('*')];
    for (const [index, node] of referenceNodes.entries()) {
        const source = sourceNodes[index];
        const allowed = parts.find(([partNode]) => partNode === source)?.[1];
        for (const {name} of [...node.attributes]) {
            if (!['data-ui-state', 'hidden', 'value', 'max', 'disabled', 'readonly', 'lang', 'dir']
                .includes(name)) node.removeAttribute(name);
        }
        if (allowed) node.className = allowed;
    }
    if (variant) reference.classList.add(variant);
    if (element.hasAttribute('open')) reference.setAttribute('open', '');
    element.after(reference);
    try {
        for (const [node, role, owned] of parts) {
            const inline = [...node.style].some(property =>
                owned.includes(property) || /^(--ui-|--feedback-indicator$|background|border|font)/.test(property));
            if (inline) errors.push('inline: ' + role);
            const canonical = referenceNodes[sourceNodes.indexOf(node)];
            for (const property of owned) {
                const actual = computed(node).getPropertyValue(property);
                const wanted = computed(canonical).getPropertyValue(property);
                if (actual !== wanted) {
                    errors.push('appearance: ' + role + ' ' + property + ' (' + actual + ' vs ' + wanted + ')');
                }
            }
        }
        if (element.matches(':modal')
            && computed(element, '::backdrop').backgroundColor
                !== computed(reference, '::backdrop').backgroundColor) {
            errors.push('appearance: dialog backdrop');
        }
    } finally {
        reference.remove();
    }
    return errors;
}

/**
 * Serialize a production fixture check for isolated DevTools evaluation.
 * @param {string} selector Independent feature or catalog hook selecting the audited component.
 * @param {{family:string,state?:string,notice?:boolean,anchored?:boolean,mode?:string,hidden?:boolean,modal?:boolean}} expected Expected rendered contract.
 * @return {string} JavaScript expression yielding the violation list.
 */
export function stage3Expression(selector, expected) {
    return '(' + stage3Violations + ')(document.querySelector('
        + JSON.stringify(selector) + '), ' + JSON.stringify(expected) + ')';
}

/**
 * Measure WCAG 2.2 contrast between two computed CSS colors.
 * @param {string} foreground Computed text color.
 * @param {string} background Computed background color.
 * @param {Document} [doc=document] Document providing the sRGB canvas.
 * @return {{foreground:string,background:string,opaque:boolean,darkerSurface:boolean,contrast:number}} Color pair and contrast ratio.
 */
export function stage3Contrast(foreground, background, doc = document) {
    const canvas = doc.createElement('canvas');
    const context = canvas.getContext('2d');
    const measure = color => {
        // Normalize CSS syntax to an sRGB pixel before applying WCAG 2.2 luminance.
        context.clearRect(0, 0, 1, 1);
        context.fillStyle = color;
        context.fillRect(0, 0, 1, 1);
        const [red, green, blue, alpha] = context.getImageData(0, 0, 1, 1).data;
        const linear = [red, green, blue].map(channel => {
            const srgb = channel / 255;
            return srgb <= 0.04045 ? srgb / 12.92 : ((srgb + 0.055) / 1.055) ** 2.4;
        });
        return {alpha, luminance: linear[0] * 0.2126 + linear[1] * 0.7152 + linear[2] * 0.0722};
    };
    const text = measure(foreground);
    const surface = measure(background);
    return {
        foreground, background,
        opaque: text.alpha === 255 && surface.alpha === 255,
        darkerSurface: surface.luminance < 0.5,
        contrast: (Math.max(text.luminance, surface.luminance) + 0.05)
            / (Math.min(text.luminance, surface.luminance) + 0.05),
    };
}
