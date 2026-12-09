/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/seo_tag_pagination_browser.mjs
 * Module Type: Browser Regression Test
 * Purpose: Follow the generated anonymous tag pagination link in Chromium.
 * Responsibilities:
 *   - Verify native next-link navigation and canonical page identity.
 *   - Verify valid page HEAD requests share the GET guard policy.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

/**
 * Space DOM observations while Chrome commits the next tag page.
 * Type: number. Units: milliseconds. Scope: the SEO tag navigation probe.
 * Consumers: the bounded page-transition polling loop.
 * Rationale: 50 ms avoids spinning while the observed document is loading.
 */
const TAG_PAGINATION_NAVIGATION_POLL_MS = 50;

const [rawOrigin, rawSlug, rawFirstId, rawSecondId, executable, mode = 'enabled'] = process.argv.slice(2);
const safeId = value => /^[1-9][0-9]{0,15}$/.test(value || '') ? Number(value) : 0;
const firstId = safeId(rawFirstId);
const secondId = safeId(rawSecondId);
if (!/^http:\/\/127\.0\.0\.1:[1-9][0-9]{3,4}$/.test(rawOrigin || '')
    || !/^[a-z0-9-]{8,120}$/.test(rawSlug || '')
    || firstId === 0 || secondId === 0 || firstId === secondId
    || !['enabled', 'disabled'].includes(mode)) {
    console.log('FAIL SEO tag pagination invalid fixture input');
    process.exit(1);
}

const origin = new URL(rawOrigin).origin;
const initialUrl = `${origin}/index.php?page=tag&slug=${encodeURIComponent(rawSlug)}`
    + (mode === 'disabled' ? '&tag_gallery_page=2' : '');
let result = '';
try {
    const {result: marker} = await runHeadlessBrowserFixture(
        executable,
        initialUrl,
        'seo-tag-pagination-profile-',
        {
            timeoutMs: 30000,
            viewport: {width: 1280, height: 900},
            readResult: async () => result,
            interact: async ({evaluate, readPage, mouse}) => {
                const firstPage = await evaluate(`(() => {
                    const tag = document.querySelector('[data-public-tag-page]');
                    const cards = [...document.querySelectorAll('.gallery-card[data-gallery-id]')]
                        .map(card => Number(card.dataset.galleryId));
                    const canonical = document.querySelector('link[rel="canonical"]')?.href || '';
                    const next = [...document.querySelectorAll('a.pagination-link')]
                        .find(link => link.textContent.trim() === 'Next');
                    const rect = next?.getBoundingClientRect();
                    return {
                        ready: document.readyState,
                        href: location.href,
                        anonymous: !document.querySelector('.public-tag-admin-actions'),
                        count: Number(tag?.dataset.publicTagGalleryCount || 0),
                        cards,
                        canonical,
                        nextHref: next?.href || '',
                        clickPoint: rect ? {x: rect.left + rect.width / 2, y: rect.top + rect.height / 2} : null,
                    };
                })()`);
                if (mode === 'disabled') {
                    if (!firstPage?.anonymous || firstPage.count !== 2
                        || firstPage.cards.length !== 2
                        || !firstPage.cards.includes(firstId)
                        || !firstPage.cards.includes(secondId)
                        || !firstPage.canonical.includes(`/tag/${rawSlug}`)
                        || firstPage.canonical.includes('tag_gallery_page')
                        || firstPage.nextHref) {
                        throw new Error('Disabled tag pagination did not emit all results with the base canonical.');
                    }
                    const head = await evaluate(`fetch(location.href, {
                        method: 'HEAD', credentials: 'omit', cache: 'no-store',
                    }).then(response => ({status: response.status, url: response.url}))`);
                    if (head?.status !== 200 || head.url !== firstPage.href) {
                        throw new Error('Disabled pagination HEAD request did not share the successful GET policy.');
                    }
                    result = 'BROWSER PASS SEO tag pagination disabled canonical';
                    return;
                }
                if (!firstPage?.anonymous || firstPage.count !== 2
                    || firstPage.cards.length !== 1
                    || !firstPage.cards.includes(firstId)
                    || !firstPage.canonical.includes(`/tag/${rawSlug}`)
                    || firstPage.canonical.includes('tag_gallery_page')
                    || !firstPage.nextHref || !firstPage.clickPoint) {
                    throw new Error('Generated anonymous tag page mismatch count '
                        + Number(firstPage?.count || 0) + ' cards '
                        + Number(firstPage?.cards?.length || 0) + ' next '
                        + Boolean(firstPage?.nextHref) + ' canonical '
                        + firstPage?.canonical.includes('tag_gallery_page'));
                }
                const generatedTarget = new URL(firstPage.nextHref);
                if (generatedTarget.origin !== origin
                    || generatedTarget.searchParams.get('tag_gallery_page') !== '2') {
                    throw new Error('Generated next link did not preserve the canonical page parameter.');
                }

                await mouse('mousePressed', firstPage.clickPoint.x, firstPage.clickPoint.y, 1, 1);
                await mouse('mouseReleased', firstPage.clickPoint.x, firstPage.clickPoint.y, 0, 1);

                const deadline = Date.now() + 15000;
                let pageTwo;
                while (Date.now() < deadline) {
                    // This is a passive read only. The shared helper retries only
                    // its exact -32000 navigation transient for the same owned
                    // page target and verifies the loopback origin before retry.
                    pageTwo = await readPage(`(() => {
                        const tag = document.querySelector('[data-public-tag-page]');
                        return {
                            ready: document.readyState,
                            href: location.href,
                            count: Number(tag?.dataset.publicTagGalleryCount || 0),
                            cards: [...document.querySelectorAll('.gallery-card[data-gallery-id]')]
                                .map(card => Number(card.dataset.galleryId)),
                            canonical: document.querySelector('link[rel="canonical"]')?.href || '',
                            anonymous: !document.querySelector('.public-tag-admin-actions'),
                        };
                    })()`);
                    if (pageTwo?.ready === 'complete'
                        && new URL(pageTwo.href).searchParams.get('tag_gallery_page') === '2') break;
                    await new Promise(resolve => setTimeout(resolve, TAG_PAGINATION_NAVIGATION_POLL_MS));
                }
                const pageTwoUrl = new URL(pageTwo?.href || initialUrl);
                if (pageTwo?.ready !== 'complete'
                    || pageTwoUrl.searchParams.get('tag_gallery_page') !== '2'
                    || !pageTwo.anonymous || pageTwo.count !== 2
                    || pageTwo.cards.length !== 1
                    || !pageTwo.cards.includes(secondId)
                    || pageTwo.cards.includes(firstId)) {
                    throw new Error('Native next-link navigation did not render the second tag result page.');
                }
                const canonical = new URL(pageTwo.canonical);
                const canonicalPage = canonical.searchParams.get('tag_gallery_page') || 'missing';
                if (canonical.origin !== origin
                    || canonical.pathname !== pageTwoUrl.pathname
                    || canonicalPage !== '2') {
                    throw new Error('Second tag page canonical URL mismatch origin '
                        + (canonical.origin === origin) + ' path '
                        + (canonical.pathname === pageTwoUrl.pathname) + ' page '
                        + canonicalPage.replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 12) + '.');
                }
                const outOfRangeTarget = new URL(pageTwo.href);
                outOfRangeTarget.searchParams.set('tag_gallery_page', '999');
                const clamped = await evaluate(`fetch(${JSON.stringify(outOfRangeTarget.href)}, {
                    credentials: 'omit', cache: 'no-store',
                }).then(async response => {
                    const html = await response.text();
                    const parsed = new DOMParser().parseFromString(html, 'text/html');
                    return {
                        status: response.status,
                        canonical: parsed.querySelector('link[rel="canonical"]')?.href || '',
                    };
                })`);
                const clampedCanonical = new URL(clamped?.canonical || initialUrl);
                if (clamped?.status !== 200
                    || clampedCanonical.searchParams.get('tag_gallery_page') !== '2'
                    || clampedCanonical.pathname !== pageTwoUrl.pathname) {
                    throw new Error('Out-of-range tag page did not canonicalize to the effective last page.');
                }
                const head = await evaluate(`fetch(location.href, {
                    method: 'HEAD', credentials: 'omit', cache: 'no-store',
                }).then(response => ({status: response.status, url: response.url}))`);
                if (head?.status !== 200 || head.url !== pageTwo.href) {
                    throw new Error('A valid tag page HEAD request did not share the successful GET policy.');
                }
                result = 'BROWSER PASS SEO tag pagination generated next link and clamp';
            },
        },
    );
    console.log(marker);
    if (!marker.startsWith('BROWSER PASS')) process.exitCode = 1;
} catch (error) {
    const message = error instanceof Error ? error.message : 'browser fixture failure';
    console.log('BROWSER FAIL SEO tag pagination ' + message.replace(/[^a-zA-Z0-9 .:_()-]/g, ' ').slice(0, 240));
    process.exitCode = 1;
}
