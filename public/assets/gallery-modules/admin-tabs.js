/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/admin-tabs.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Provides admin tab behavior shared by full pages and side-panel fragments.
 *
 * Responsibilities:
 *   - Attach behavior to existing server-rendered markup
 *   - Keep DOM interaction predictable and readable
 *   - Avoid unnecessary layout work in performance-sensitive paths
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-09-25
 */

import { i18n } from './admin-core.js?v=20260512-modular-admin-v1-20261203-r1';
import { setupAdminNestedTabs } from './admin-nested-tabs.js?v=20261027-appearance-state-v1-20261203-r1';

import {startGalleryImagesPreload} from './admin-gallery-images-preload.js?v=20261016-cover-in-place-v1';

const adminSidePanelTabObservers = new WeakMap();

/**
 * Keep sticky drawer tabs below the real header height, including wrapped titles.
 *
 * The reusable panel header stays mounted while server-rendered bodies are replaced.
 * One observer per panel therefore updates every current marked tab strip without
 * retaining removed fragments or changing standalone Admin pages.
 *
 * @param {HTMLElement} tabsRoot Tab strip inside a dynamically injected drawer.
 * @return {void} Applies the current offset and installs the panel observer once.
 */
function setupAdminSidePanelTabOffset(tabsRoot) {
    const panel = tabsRoot.closest('[data-admin-side-panel]');
    const header = panel?.querySelector('.admin-side-panel-header');
    if (!(panel instanceof HTMLElement) || !(header instanceof HTMLElement)) {
        return;
    }
    tabsRoot.dataset.adminSidePanelStickyOffset = '1';
    let state = adminSidePanelTabObservers.get(panel);
    if (!state) {
        /** Synchronize every current marked drawer tab strip with the live header height. @return {void} Updates sticky positions only. */
        const sync = () => {
            const liveHeader = panel.querySelector('.admin-side-panel-header');
            if (!(liveHeader instanceof HTMLElement)) {
                return;
            }
            const offset = Math.ceil(liveHeader.getBoundingClientRect().height);
            panel.querySelectorAll('[data-admin-tabs][data-admin-side-panel-sticky-offset="1"]').forEach(/** Offset only live drawer tab strips; removed server fragments are no longer queried. @param {Element} tabStrip Current marked tab strip. @return {void} Updates its sticky position from the reusable header. */ (tabStrip) => {
                if (tabStrip instanceof HTMLElement) {
                    tabStrip.style.top = String(offset) + 'px';
                }
            });
        };
        const observer = typeof ResizeObserver === 'function'
            ? new ResizeObserver(/** Recompute after title wrapping, viewport changes or workflow heading replacement. @return {void} Updates current drawer strips only. */ () => sync())
            : null;
        observer?.observe(header);
        state = {sync, observer};
        adminSidePanelTabObservers.set(panel, state);
    }
    state.sync();
}
const legacyAdminTabHashes = new Map([
    ['#admin-galleries', '#admin-tab-galleries'],
    ['#admin-ordering', '#admin-tab-galleries'],
    ['#admin-thumbnails', '#admin-tab-maintenance'],
    ['#admin-cache', '#admin-tab-maintenance'],
    ['#admin-migrations', '#admin-tab-maintenance'],
    ['#admin-appearance', '#admin-tab-overview'],
]);

// Function `normalizedAdminTabHash` executes this focused behavior.
/**
 * Handle normalized admin tab hash.
 *
 * Used by browser-side gallery behavior.
 *
 * @param {boolean} hash Hash value.
 * @return {string} Text result for the caller.
 */
function normalizedAdminTabHash(hash) {
    if (!hash) {
        return '';
    }
    return legacyAdminTabHashes.get(hash) || hash;
}


/**
 * Set admin panel visibility.
 *
 * Used by browser-side gallery behavior.
 *
 * @param {HTMLElement} panel Panel value.
 * @param {boolean} isVisible Is visible flag.
 * @return {void} Shows or hides the panel and schedules removal of its entrance class when needed.
 */
function setAdminPanelVisibility(panel, isVisible) {
    panel.classList.remove('is-admin-panel-entering');
    if (!isVisible) {
        panel.hidden = true;
        panel.classList.remove('is-active');
        return;
    }

    const wasHidden = panel.hidden;
    panel.hidden = false;
    panel.classList.add('is-active');
    if (wasHidden && typeof window.requestAnimationFrame === 'function') {
        panel.classList.add('is-admin-panel-entering');
        window.requestAnimationFrame(() => {
            panel.classList.remove('is-admin-panel-entering');
        });
    }
}

/**
 * Load a deferred dashboard panel the first time it becomes visible.
 *
 * @param {HTMLElement} panel Dashboard panel.
 * @return {Promise<void>} Completion promise.
 */
async function loadDeferredAdminPanel(panel) {
    if (!(panel instanceof HTMLElement) || panel.dataset.adminPanelLoaded === '1' || panel.dataset.adminPanelLoading === '1') {
        return;
    }
    const placeholder = panel.querySelector('[data-admin-dashboard-maintenance-placeholder], [data-admin-gallery-tool-placeholder]');
    const endpoint = placeholder instanceof HTMLElement ? String(placeholder.dataset.maintenanceEndpoint || placeholder.dataset.endpoint || '') : '';
    if (!endpoint) {
        return;
    }
    panel.dataset.adminPanelLoading = '1';
    let responseStatus = 0;
    let responseContentType = '';
    let responseSnippet = '';
    try {
        const response = await fetch(endpoint, {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
        responseStatus = response.status;
        responseContentType = response.headers.get('content-type') || '';
        const responseText = await response.text();
        responseSnippet = responseText.slice(0, 2000);
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        let payload;
        try {
            payload = JSON.parse(responseText);
        } catch (error) {
            throw new Error(`Invalid JSON response: ${error instanceof Error ? error.message : String(error)}`);
        }
        if (!payload || payload.ok !== true || typeof (payload.html ?? payload.panel_html) !== 'string') {
            throw new Error(`Invalid deferred Admin panel response${payload?.diagnostic_id ? ` (${payload.diagnostic_id})` : ''}`);
        }
        panel.innerHTML = payload.html ?? payload.panel_html;
        panel.dataset.adminPanelLoaded = '1';
        setupAdminTabsInRoot(panel);
        setupAdminNestedTabs(panel);
    } catch (error) {
        const logEndpoint = placeholder.dataset.maintenanceLogEndpoint || '';
        const csrfToken = placeholder.dataset.csrfToken || '';
        if (logEndpoint && csrfToken) {
            const body = new URLSearchParams();
            body.set('csrf_token', csrfToken);
            body.set('endpoint', endpoint);
            body.set('http_status', String(responseStatus));
            body.set('content_type', responseContentType);
            body.set('browser_error', error instanceof Error ? error.message : String(error));
            body.set('response_snippet', responseSnippet);
            body.set('page_url', window.location.href);
            fetch(logEndpoint, {method: 'POST', body, credentials: 'same-origin'}).catch(() => {});
        }
        placeholder.textContent = i18n('admin.dashboard.maintenance_load_failed', 'Unable to load maintenance tools. Please reload the page.');
        placeholder.classList.add('error');
        if (placeholder.hasAttribute('data-admin-gallery-tool-placeholder')) {
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.textContent = i18n('admin.gallery_editor.images_retry', 'Retry images');
            retry.addEventListener('click', () => { void loadDeferredAdminPanel(panel); });
            placeholder.append(retry);
        }
    } finally {
        delete panel.dataset.adminPanelLoading;
    }
}


/**
 * Keep the persistent admin sidebar aligned with hash-selected dashboard tabs.
 *
 * The server cannot read URL fragments, so links that point to the same admin
 * page need a small client-side correction after the dashboard tab module has
 * resolved the active hash. This keeps Dashboard active for the overview tab
 * and All galleries active for #admin-tab-galleries.
 *
 * @param {string} activeHash Normalized URL fragment including the leading #.
 * @return {void} Result value for the caller.
 */
function syncAdminSidebarHashSelection(activeHash) {
    const sidebar = document.querySelector('.admin-sidebar');
    if (!(sidebar instanceof HTMLElement)) {
        return;
    }

    const currentUrl = new URL(window.location.href);
    const currentPage = currentUrl.searchParams.get('page') || '';
    const links = Array.from(sidebar.querySelectorAll('.admin-menu-link'))
        .filter((link) => link instanceof HTMLAnchorElement)
        .filter((link) => {
            try {
                const linkUrl = new URL(link.href, window.location.href);
                const linkPage = linkUrl.searchParams.get('page') || '';

                // Hash-only admin dashboard links can be rendered through rewritten
                // or non-rewritten URLs. Compare the logical page first so the
                // sidebar still updates when /admin and /index.php?page=admin
                // point to the same dashboard.
                if (currentPage === 'admin' && linkPage === 'admin') {
                    return true;
                }

                return linkUrl.origin === currentUrl.origin
                    && linkUrl.pathname === currentUrl.pathname
                    && linkUrl.search === currentUrl.search;
            } catch (error) {
                return false;
            }
        });

    if (!links.length) {
        return;
    }

    const normalizedHash = normalizedAdminTabHash(activeHash || '');
    const targetLink = normalizedHash
        ? links.find((link) => normalizedAdminTabHash(link.hash || '') === normalizedHash)
        : links.find((link) => !link.hash);

    if (!(targetLink instanceof HTMLAnchorElement)) {
        return;
    }

    links.forEach((link) => {
        link.classList.toggle('is-active', link === targetLink);
    });
}

/**
 * Handle setup admin tabs.
 *
 * Used by browser-side gallery behavior.
 *
 * @param {ParentNode} root Document or fragment containing admin tab groups.
 * @return {void} Delegates setup to each admin tab group in the supplied root.
 */
export function setupAdminTabs(root = document) {
    setupAdminTabsInRoot(root);
}

/**
 * Attach admin tab behavior inside one document area.
 *
 * @param {ParentNode} root DOM root that contains admin tab controls.
 * @return {void} Bind each unbound tab group in this root.
 */
export function setupAdminTabsInRoot(root) {
    root.querySelectorAll('[data-admin-tabs]').forEach(/** Bind one tab group in its own document region. @param {Element} tabsRoot Candidate tab strip. @return {void} Installs selection handlers when its panels exist. */ (tabsRoot) => {
        if (!(tabsRoot instanceof HTMLElement) || tabsRoot.dataset.adminTabsBound === '1') {
            return;
        }
        setupAdminSidePanelTabOffset(tabsRoot);
        tabsRoot.dataset.adminTabsBound = '1';
        // tabs stores state or configuration for the admin tab flow.
        const tabs = Array.from(tabsRoot.querySelectorAll('[role="tab"][data-admin-tab-target]'));
        if (!tabs.length) {
            return;
        }
        // Resolve IDs within this editor; the public page may contain an older
        // hidden copy of the same editor outside the dynamically injected drawer.
        const panelScope = tabsRoot.closest('[data-admin-side-panel-body]') || tabsRoot.closest('main') || document;
        const availablePanels = panelScope.querySelectorAll('[data-admin-tab-panel]');
        const panels = [];
        for (const tab of tabs) {
            for (const candidate of availablePanels) {
                if (candidate instanceof HTMLElement && candidate.id === (tab.dataset.adminTabTarget || '')) {
                    panels.push(candidate);
                    break;
                }
            }
        }
        if (!panels.length) {
            return;
        }
        // shouldManageHash stores whether this tab group owns the browser URL hash.
        const shouldManageHash = !tabsRoot.closest('[data-admin-side-panel]');
        // urlMode keeps specialized tab groups synchronized with query parameters as well as hashes.
        const urlMode = String(tabsRoot.dataset.adminTabsUrlMode || 'hash');

        const imageWidget = panelScope.querySelector('[data-gallery-images-preload]');
        const imageTab = tabs.find(tab => tab.dataset.adminTabTarget === 'admin-edit-images');
        // Upload media keeps the original image container as an independent
        // preload target; its siblings remain usable during thumbnail loading.
        const imagePanel = panels.find(panel => panel.id === 'admin-edit-images')
            || panelScope.querySelector('#admin-edit-media #admin-edit-images');
        if (imageWidget && imageTab && imagePanel) {
            imageTab.setAttribute('aria-disabled', 'true');
            imageTab.setAttribute('tabindex', '-1');
            imagePanel.inert = true;
        }

        // activateTab stores behavior for selecting one tab and hiding the other panels.
        /**
         * Handle activate tab.
         *
         * Used by browser-side gallery behavior.
         *
         * @param {number} targetId Target id identifier.
         * @param {object} options Optional behavior flags.
         */
        const activateTab = (targetId, options = {}) => {
            // targetPanel stores the panel selected by the current hash or click.
            const targetPanel = panels.find((panel) => panel.id === targetId) || panels[0];
            if (!targetPanel || tabs.find(tab => tab.dataset.adminTabTarget === targetPanel.id)?.getAttribute('aria-disabled') === 'true') {
                return;
            }
            tabs.forEach((tab) => {
                // isSelected stores whether this control owns the selected panel.
                const isSelected = tab.dataset.adminTabTarget === targetPanel.id;
                tab.classList.toggle('is-active', isSelected);
                tab.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                tab.setAttribute('tabindex', isSelected ? '0' : '-1');
            });
            panels.forEach((panel) => {
                // isSelected stores whether this panel should be visible.
                const isSelected = panel.id === targetPanel.id;
                setAdminPanelVisibility(panel, isSelected);
            });
            if (targetPanel.id === 'admin-tab-maintenance' || targetPanel.querySelector('[data-admin-gallery-tool-placeholder]')) {
                void loadDeferredAdminPanel(targetPanel);
            }
            if (options.focusTab) {
                tabs.find((tab) => tab.dataset.adminTabTarget === targetPanel.id)?.focus();
            }
            if (options.updateHash && shouldManageHash) {
                if (urlMode === 'href') {
                    const selectedTab = tabs.find((tab) => tab.dataset.adminTabTarget === targetPanel.id);
                    if (selectedTab instanceof HTMLAnchorElement) {
                        const nextUrl = new URL(selectedTab.href, window.location.href);
                        const nextLocation = `${nextUrl.pathname}${nextUrl.search}${nextUrl.hash}`;
                        const currentLocation = `${window.location.pathname}${window.location.search}${window.location.hash}`;
                        if (nextLocation !== currentLocation) {
                            window.history.pushState(null, '', nextLocation);
                        }
                    }
                } else {
                    const nextHash = `#${targetPanel.id}`;
                    if (window.location.hash !== nextHash) {
                        window.history.pushState(null, '', nextHash);
                    }
                }
            }
            if (shouldManageHash) {
                syncAdminSidebarHashSelection(`#${targetPanel.id}`);
            }
            tabsRoot.closest('form, [data-admin-side-panel-body], main')?.querySelectorAll('input[type="hidden"][name="return_tab"]').forEach((input) => {
                if (input instanceof HTMLInputElement) {
                    input.value = targetPanel.id;
                }
            });
        };

        // activeHash stores the hash that should select the initial tab.
        const activeHash = shouldManageHash ? normalizedAdminTabHash(window.location.hash) : '';
        if (activeHash && activeHash !== window.location.hash) {
            window.history.replaceState(null, '', activeHash);
        }
        // A Settings result may address a control inside a hidden primary/nested panel.
        const hashTarget = activeHash ? panelScope.querySelector(`#${CSS.escape(activeHash.slice(1))}`) : null;
        const hashPanel = hashTarget ? panels.find((panel) => panel === hashTarget || panel.contains(hashTarget)) : null;
        const initialTargetId = hashPanel?.id || (activeHash || '').replace(/^#/, '') || tabs.find((tab) => tab.getAttribute('aria-selected') === 'true')?.dataset.adminTabTarget || tabs[0].dataset.adminTabTarget || '';
        if (imageWidget && initialTargetId === 'admin-edit-images') imageWidget.dataset.requested = '1';
        activateTab(imageTab?.getAttribute('aria-disabled') === 'true' && initialTargetId === 'admin-edit-images' ? panels[0].id : initialTargetId);
        const revealHashControl = (target) => {
            if (!(target instanceof HTMLElement) || !panels.some((panel) => panel.contains(target))) return;
            // Primary initialization runs before the page's ordinary nested-tab setup.
            setupAdminNestedTabs(panelScope);
            const ancestors = [];
            for (let ancestor = target; ancestor && ancestor !== panelScope; ancestor = ancestor.parentElement) {
                if (ancestor.hasAttribute('data-admin-subtab-panel')) ancestors.unshift(ancestor);
            }
            ancestors.forEach((panel) => {
                panelScope.querySelector(`[data-admin-subtab-target="${CSS.escape(panel.id)}"]`)?.click();
            });
            if (ancestors.length || !panels.includes(target)) {
                window.requestAnimationFrame(() => target.scrollIntoView({block: 'center'}));
            }
        };
        revealHashControl(hashTarget);
        if (imageWidget && imagePanel) {
            imageWidget.addEventListener('php-gallery:images-loading', () => {
                if (imageTab?.getAttribute('aria-selected') === 'true') {
                    imageWidget.dataset.requested = '1';
                    activateTab(panels[0].id);
                }
            });
            startGalleryImagesPreload(imageWidget, imagePanel, () => {
                imagePanel.dispatchEvent(new CustomEvent('php-gallery:images-ready', {bubbles: true}));
                if (imageTab && imageWidget.dataset.requested === '1') {
                    imageWidget.dataset.requested = '0';
                    activateTab('admin-edit-images');
                }
            });
        }
        if (shouldManageHash && urlMode === 'href') {
            const initialTab = tabs.find((tab) => tab.dataset.adminTabTarget === initialTargetId);
            if (initialTab instanceof HTMLAnchorElement) {
                const initialUrl = new URL(initialTab.href, window.location.href);
                const normalizedLocation = `${initialUrl.pathname}${initialUrl.search}${initialUrl.hash}`;
                const currentLocation = `${window.location.pathname}${window.location.search}${window.location.hash}`;
                if (normalizedLocation !== currentLocation) {
                    window.history.replaceState(null, '', normalizedLocation);
                }
            }
        }
        syncAdminSidebarHashSelection(initialTargetId ? `#${initialTargetId}` : '');

        tabs.forEach((tab) => {
            tab.addEventListener('click', (event) => {
                // targetId stores the panel id requested by the clicked tab.
                const targetId = tab.dataset.adminTabTarget || '';
                if (!targetId || !panels.some((panel) => panel.id === targetId)) {
                    return;
                }
                event.preventDefault();
                activateTab(targetId, {updateHash: true});
            });
            tab.addEventListener('keydown', (event) => {
                if (tab.getAttribute('aria-disabled') === 'true') {
                    if (['Enter', ' ', 'ArrowRight', 'ArrowDown', 'ArrowLeft', 'ArrowUp', 'Home', 'End'].includes(event.key)) event.preventDefault();
                    return;
                }
                // currentIndex stores the focused tab position.
                const enabledTabs = tabs.filter(candidate => candidate.getAttribute('aria-disabled') !== 'true');
                const currentIndex = enabledTabs.indexOf(tab);
                if (currentIndex < 0) {
                    return;
                }
                // nextIndex stores the tab position selected by the keyboard.
                let nextIndex = currentIndex;
                if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                    nextIndex = (currentIndex + 1) % enabledTabs.length;
                } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
                    nextIndex = (currentIndex - 1 + enabledTabs.length) % enabledTabs.length;
                } else if (event.key === 'Home') {
                    nextIndex = 0;
                } else if (event.key === 'End') {
                    nextIndex = enabledTabs.length - 1;
                } else if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    activateTab(tab.dataset.adminTabTarget || '', {updateHash: true});
                    return;
                } else {
                    return;
                }
                event.preventDefault();
                activateTab(enabledTabs[nextIndex].dataset.adminTabTarget || '', {updateHash: true, focusTab: true});
            });
        });

        if (!shouldManageHash) {
            return;
        }

        // handleHashNavigation stores behavior shared by hashchange and history traversal.
        /**
         * Handle hash navigation.
         *
         * Used by browser-side gallery behavior.
         * @return {void} Restores the selected tab from hash or query history.
         */
        const handleHashNavigation = () => {
            // hash stores the normalized browser hash after navigation.
            const hash = normalizedAdminTabHash(window.location.hash);
            if (!hash) {
                if (urlMode === 'href') {
                    const current = new URL(window.location.href);
                    const matching = tabs.find(/** Find a query-addressed tab without an anchor. @param {HTMLAnchorElement} tab Current tab. @return {boolean} Whether its query owns this history entry. */ tab => {
                        const url = new URL(tab.href, current);
                        return url.pathname === current.pathname && url.search === current.search;
                    });
                    if (matching) activateTab(matching.dataset.adminTabTarget);
                }
                syncAdminSidebarHashSelection('');
                return;
            }
            if (hash !== window.location.hash) {
                window.history.replaceState(null, '', hash);
            }
            if (imageWidget && hash === '#admin-edit-images' && imageTab?.getAttribute('aria-disabled') === 'true') imageWidget.dataset.requested = '1';
            const target = panelScope.querySelector(`#${CSS.escape(hash.slice(1))}`);
            const owner = target ? panels.find((panel) => panel === target || panel.contains(target)) : null;
            activateTab(owner?.id || hash.replace(/^#/, ''));
            revealHashControl(target);
        };

        window.addEventListener('hashchange', handleHashNavigation);
        window.addEventListener('popstate', handleHashNavigation);
    });
}

/**
 * Return the active tab id inside one injected admin region.
 *
 * @param {ParentNode|null} root DOM root to inspect.
 * @return {string} Active tab target id or an empty string.
 */
export function activeAdminTabId(root) {
    if (!root || typeof root.querySelector !== 'function') {
        return '';
    }
    const selected = root.querySelector('[role="tab"][data-admin-tab-target][aria-selected="true"]');
    return selected instanceof HTMLElement ? String(selected.dataset.adminTabTarget || '') : '';
}

/**
 * Activate one tab after replacing server-rendered panel HTML.
 *
 * @param {ParentNode} root DOM root that contains admin tabs.
 * @param {string} targetId Tab panel id to show.
 * @return {void} Clicks the matching tab when the requested target is present.
 */
export function activateAdminTabInRoot(root, targetId) {
    if (!targetId) {
        return;
    }
    const tab = root.querySelector(`[role="tab"][data-admin-tab-target="${CSS.escape(targetId)}"]`);
    if (tab instanceof HTMLElement) {
        tab.click();
    }
}
