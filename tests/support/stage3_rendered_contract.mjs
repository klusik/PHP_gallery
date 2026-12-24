/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/stage3_rendered_contract.mjs
 * Module Type: Browser Fixture Support
 * Purpose: Check rendered shared component semantics, appearance, and contrast.
 * Responsibilities: Compare audited nodes with canonical references in their active Theme.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/**
 * Inspect a rendered component in the browser, including dynamically mounted markup.
 * @param {Element|null} element Root selected by the audited workflow's independent feature hook.
 * @param {{family:string,state?:string,notice?:boolean,anchored?:boolean,adminScope?:boolean,mode?:string,hidden?:boolean,modal?:boolean}} expected Audited family, variant and observed workflow state expectations.
 * @return {string[]} Deterministic contract violations; empty for a compliant component.
 */
export function stage3Violations(element, expected) {
    const {family, state, notice = false, anchored = false, adminScope = false, mode, hidden, modal} = expected;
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
    if (adminScope) {
        if (!element.hasAttribute('data-ui-admin-scope')) errors.push('scope: expected Admin appearance');
        reference.setAttribute('data-ui-admin-scope', '');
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
 * @param {{family:string,state?:string,notice?:boolean,anchored?:boolean,adminScope?:boolean,mode?:string,hidden?:boolean,modal?:boolean}} expected Expected rendered contract.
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

/**
 * @typedef {object} RenderedPartExpectation
 * @property {string} part Registry class for this element.
 * @property {string[]} [variants] Exact modifier classes for the observed case.
 * @property {string} [tag] Native tag expected by the feature for this variant.
 * @property {Record<string, string|true|null>} [attrs] Exact attribute values, presence (true), or absence (null).
 * @property {boolean} [named] Whether the interactive element needs a nonempty name.
 * @property {boolean} [hidden] Whether native hidden must remove the element from view and layout.
 * @property {boolean} [disabled] Whether the native control must be disabled.
 * @property {boolean|'mixed'} [checked] Expected native checkbox state.
 * @property {'text'|'icon'} [contrast] Applicable contrast criterion for this visible part.
 */

/**
 * @typedef {object} RenderedFamilyContract
 * @property {string} stylesheet Canonical owner stylesheet filename.
 * @property {string[]} classes Supported canonical base, part and variant classes.
 * @property {string[]} owned_declarations Appearance declarations reserved by the family.
 * @property {Record<string, {properties:string[],tags:string[],attributes?:Record<string,string|null>}>} rendered_parts Native tags, required attributes and computed properties for each part.
 */

/**
 * Compare one production part against a reference in the same Theme and state.
 * @param {Element|null} element Node found through an independent feature hook.
 * @param {RenderedFamilyContract} contract Canonical metadata from the PHP component registry.
 * @param {RenderedPartExpectation} expected Feature-specific tag, variant and observed state.
 * @return {string[]} Contract violations naming the missing role or property.
 */
export function componentViolations(element, contract, expected) {
    const {part, variants = [], tag, attrs = {}, named, hidden, disabled, checked, contrast} = expected;
    const definition = contract.rendered_parts?.[part];
    if (!definition || !contract.classes.includes(part)) return ['registry: missing .' + part];
    if (!element?.classList.contains(part)) return ['family: expected .' + part];

    const doc = element.ownerDocument;
    const computed = node => doc.defaultView.getComputedStyle(node);
    const errors = [];
    const modifiers = [...element.classList].filter(token => token.startsWith(part + '--'));
    if (modifiers.some(token => !contract.classes.includes(token) || !variants.includes(token))
        || variants.some(token => !modifiers.includes(token))) {
        errors.push('variant: .' + part + ' expected ' + (variants.join(' ') || 'default'));
    }
    if (!definition.tags.includes(element.localName) || (tag && element.localName !== tag)) {
        errors.push('structure: .' + part + ' has unexpected <' + element.localName + '>');
    }
    if (![...doc.styleSheets].some(sheet =>
        sheet.href && new URL(sheet.href, doc.baseURI).pathname.endsWith('/' + contract.stylesheet)
        && sheet.cssRules.length > 0)) {
        errors.push('stylesheet: missing ' + contract.stylesheet);
    }
    const registryAttrs = Object.fromEntries(Object.entries(definition.attributes || {})
        .map(([attribute, value]) => [attribute, value ?? true]));
    for (const [attribute, value] of Object.entries({...registryAttrs, ...attrs})) {
        const actual = element.getAttribute(attribute);
        if (value === true ? actual === null : actual !== value) {
            errors.push('state: .' + part + ' ' + attribute + ' expected ' + value + ', got ' + actual);
        }
    }
    if (hidden !== undefined && (element.hidden !== hidden
        || (hidden && (computed(element).display !== 'none' || element.getClientRects().length)))) {
        errors.push('visibility: .' + part + ' expected hidden=' + hidden);
    }
    if (disabled !== undefined && element.matches(':disabled') !== disabled) {
        errors.push('state: .' + part + ' expected disabled=' + disabled);
    }
    if (checked !== undefined && (element.indeterminate ? 'mixed' : element.checked) !== checked) {
        errors.push('state: .' + part + ' expected checked=' + checked);
    }

    const reference = element.cloneNode(true);
    if (named) {
        const names = element.getAttribute('aria-labelledby')?.trim().split(/\s+/) || [];
        const labelled = names.some(id => doc.getElementById(id)?.textContent.trim());
        const labelledInput = [...(element.labels || [])].some(label => label.textContent.trim());
        const labelContent = reference.cloneNode(true);
        labelContent.querySelectorAll('[aria-hidden="true"]').forEach(node => node.remove());
        if (!labelled && !labelledInput && !element.getAttribute('aria-label')?.trim()
            && !labelContent.textContent.trim() && !(element.localName === 'input' && element.value)) {
            errors.push('label: .' + part + ' requires an accessible name');
        }
    }
    if ([...element.style].some(property => property.startsWith('--ui-')
        || contract.owned_declarations.some(owner => property === owner || property.startsWith(owner + '-')))) {
        errors.push('inline: .' + part + ' declares owned appearance');
    }

    // Keep platform state for style selectors. Strip IDs and form associations
    // before inserting the temporary sibling to avoid affecting real controls.
    const nativeState = [
        'role', 'href', 'type', 'value', 'required', 'disabled', 'hidden', 'readonly', 'checked', 'open',
        'dir', 'lang', 'aria-current', 'aria-disabled', 'aria-invalid', 'aria-selected', 'aria-pressed', 'data-ui-state',
    ];
    for (const {name} of [...reference.attributes]) {
        if (!nativeState.includes(name)) reference.removeAttribute(name);
    }
    reference.className = [part, ...variants].join(' ');
    if (element.localName === 'input') {
        reference.checked = element.checked;
        reference.indeterminate = element.indeterminate;
    }
    for (const node of reference.querySelectorAll('[id], [name], [form]')) {
        node.removeAttribute('id');
        node.removeAttribute('name');
        node.removeAttribute('form');
    }
    // Read the owning part before the sibling can affect structural selectors.
    const actualValues = definition.properties.map(property => computed(element).getPropertyValue(property));
    element.after(reference);
    try {
        const referenceStyle = computed(reference);
        definition.properties.forEach((property, index) => {
            const canonical = referenceStyle.getPropertyValue(property);
            if (actualValues[index] !== canonical) {
                errors.push('appearance: .' + part + ' ' + property + ' (' + actualValues[index] + ' vs ' + canonical + ')');
            }
        });
    } finally {
        reference.remove();
    }
    if (contrast) {
        const result = componentContrast(element, contrast);
        if (!result.pass) errors.push('contrast: .' + part + ' ' + JSON.stringify(result));
    }
    return errors;
}

/**
 * Measure WCAG 2.2 contrast on the rendered stack of solid and translucent surfaces.
 * A gradient or image without an opaque foreground surface requires separate evidence.
 * @param {Element} element Visible text, icon control, or keyboard-focused control.
 * @param {'text'|'icon'|'focus'} kind Foreground and applicable accessibility criterion.
 * @param {Element} [focusTarget=element] Native focus target when the visible outline belongs to its label.
 * @return {{pass:boolean,ratio:number|null,minimum:number,foreground:string,background:string,unresolved:string}}
 *     Measured pair and requirement, or the reason the rendered pair cannot be resolved.
 */
export function componentContrast(element, kind, focusTarget = element) {
    // Type: number. Units: luminance ratio. Scope: Stage 4 rendered contrast.
    // Consumers: this component check. Rationale: AA 1.4.3 text (4.5:1) and
    // AA 1.4.11 essential icons and focus indicators (3:1).
    const minimum = kind === 'text' ? 4.5 : 3;
    const doc = element.ownerDocument;
    const computed = node => doc.defaultView.getComputedStyle(node);
    const style = computed(element);
    const icon = kind === 'icon' ? element.querySelector('svg') : null;
    const foreground = kind === 'focus' ? style.outlineColor
        : icon ? (computed(icon).stroke === 'none' ? computed(icon).fill : computed(icon).stroke)
        : style.color;
    const unavailable = reason => ({
        pass: false, ratio: null, minimum, foreground, background: '', unresolved: reason,
    });
    if (kind === 'focus' && (!focusTarget.matches(':focus-visible') || style.outlineStyle === 'none'
        || parseFloat(style.outlineWidth) <= 0)) return unavailable('missing visible outline');

    const context = doc.createElement('canvas').getContext('2d');
    const pixel = color => {
        // Normalize a single sRGB pixel from CSS syntax. 255 is the 8-bit channel maximum.
        context.clearRect(0, 0, 1, 1);
        context.fillStyle = 'transparent';
        context.fillStyle = color;
        context.fillRect(0, 0, 1, 1);
        return Array.from(context.getImageData(0, 0, 1, 1).data, channel => channel / 255);
    };
    const over = (front, back) => {
        const alpha = front[3] + back[3] * (1 - front[3]);
        if (alpha === 0) return [0, 0, 0, 0];
        return front.slice(0, 3).map((channel, index) =>
            (channel * front[3] + back[index] * back[3] * (1 - front[3])) / alpha).concat(alpha);
    };
    let text = pixel(foreground);
    let background = [0, 0, 0, 0];
    // A positive outline offset puts the focus color over the surrounding surface.
    const outside = kind === 'focus' && parseFloat(style.outlineOffset) >= 0;
    if (outside) text[3] *= Number(style.opacity);
    for (let node = outside ? element.parentElement : element; node; node = node.parentElement) {
        const layer = computed(node);
        if (background[3] < 1 && layer.backgroundImage !== 'none') {
            return unavailable('non-solid background on ' + node.localName);
        }
        const fill = pixel(layer.backgroundColor);
        background = over(background, fill);
        text = over(text, fill);
        background[3] *= Number(layer.opacity);
        text[3] *= Number(layer.opacity);
    }
    if (background[3] < 1) return unavailable('no opaque page surface');
    const luminance = color => {
        // WCAG 2.2 sRGB transfer function and relative luminance coefficients.
        const [red, green, blue] = color.slice(0, 3).map(channel =>
            channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4);
        return red * 0.2126 + green * 0.7152 + blue * 0.0722;
    };
    const textLuminance = luminance(text);
    const surfaceLuminance = luminance(background);
    const ratio = (Math.max(textLuminance, surfaceLuminance) + 0.05)
        / (Math.min(textLuminance, surfaceLuminance) + 0.05);
    return {
        pass: ratio >= minimum, ratio, minimum, foreground, unresolved: '',
        background: 'rgb(' + background.slice(0, 3).map(channel => Math.round(channel * 255)).join(' ') + ')',
    };
}

/**
 * Serialize a registry-based part check for the existing DevTools fixture.
 * @param {string} selector Independent feature or sample hook.
 * @param {RenderedFamilyContract} contract Canonical metadata from the PHP registry.
 * @param {RenderedPartExpectation} expected The rendered case being verified.
 * @return {string} JavaScript expression yielding the violation list.
 */
export function componentExpression(selector, contract, expected) {
    return '(() => { const componentContrast = ' + componentContrast + '; return ('
        + componentViolations + ')(document.querySelector(' + JSON.stringify(selector) + '), '
        + JSON.stringify(contract) + ', ' + JSON.stringify(expected) + '); })()';
}
