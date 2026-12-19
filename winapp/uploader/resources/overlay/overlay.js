/*
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: winapp/uploader/resources/overlay/overlay.js
 * Module Type: Flight overlay browser renderer
 * Purpose: Render independent Browser Sources from versioned local snapshots.
 * Responsibilities: Resolve phase layouts, keep stable widget nodes, animate
 *   configuration changes, and draw geographically located offline vectors.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
(() => {
    'use strict';

    /** @typedef {[number, number]} Pair Two numbers, e.g. latitude and longitude or time and value. */
    /** @typedef {Record<string, string|number|boolean|null|undefined>} Fields Scalar canonical measurements. */
    /** @typedef {Record<string, string|number|boolean|null>} Style Allowlisted appearance values. */
    /** @typedef {Record<string, string|number|boolean|null>} Settings Allowlisted widget options. */
    /** @typedef {{x?:number,y?:number,width?:number,height?:number,visible?:boolean,style?:Style,settings?:Settings}} Override Sparse effective fields for a phase. */
    /** @typedef {{id:string,group_id?:string|null,x?:number,y?:number,visible?:boolean,style?:Style}} Group A relative layout group. */
    /** @typedef {Group & {kind:string,name?:string,width:number,height:number,settings?:Settings}} Widget A configured widget. */
    /** @typedef {{fade_in_ms?:number,fade_out_ms?:number,move_ms?:number,easing?:string,overshoot?:number}} Motion Profile transition options. */
    /** @typedef {{id:string,name?:string,width:number,height:number,revision:number,theme?:Style,widgets:Widget[],groups:Group[],overrides?:Record<string,Record<string,Override>>,transitions?:Motion}} Profile One published or draft layout. */
    /** @typedef {{planned?:Pair[],flown?:Pair[],flown_segments?:Pair[][]}} Route Planned and observed geometry. */
    /** @typedef {{id:string,age_seconds?:number,trace?:Pair[]} & Fields} Landing Observed touchdown metrics and trace. */
    /** @typedef {{altitude_profile?:Pair[],altitude_segments?:Pair[][],landing?:Landing,route?:Route} & Fields} Statistics Available completed session values. */
    /** @typedef {{version:number,language?:string,profile:Profile|null,widget_id?:string|null,session_id?:string|null,phase?:string,phase_preview?:boolean,freshness?:string,synthetic?:boolean,telemetry?:Fields,flight?:Fields,route?:Route,landing?:Landing|null,statistics?:Statistics|null}} Snapshot Complete overlay state. */
    /** @typedef {{visible:boolean,x:number,y:number,style:Style}} GroupLayout Resolved geometry and appearance inherited from ancestors. */
    /** @typedef {GroupLayout & {width:number,height:number,settings:Settings,motion:Motion}} WidgetLayout Effective view configuration. */
    /** @typedef {{root:HTMLElement,kind:string,layout:WidgetLayout,label?:HTMLElement,value?:HTMLElement,image?:HTMLImageElement,view?:MapView,metrics?:HTMLElement,trace?:Figure,thumbnail?:Figure,detailKey?:string,asset?:string,assetFailed?:boolean,opacity:number,fade?:Animation,retired:boolean}} WidgetView Retained nodes and animation state for a stable widget UUID. */
    /** @typedef {{svg:SVGSVGElement,planned:SVGPathElement,flown:SVGPathElement,marker:SVGGElement,arrow:SVGPathElement,dot:SVGCircleElement,key?:string}} MapView Retained geographic paths and marker. */
    /** @typedef {{container:HTMLElement,caption:HTMLElement,svg:SVGSVGElement,path:SVGPathElement,key?:string}} Figure Optional SVG chart and its accessible caption. */
    /** @typedef {{planned:Pair[],flown:Pair[][],position:Pair|null,track:number|null,heading:number|null,speed:number|null,key:string}} MapData Shared, bounded geographic snapshot. */

    // Purpose: SVG namespace.
    // Type: string. Units: namespace URI. Scope: flight overlay renderer.
    // Consumers: svgNode. Rationale: Create elements in their standard browser namespace.
    const SVG_NS = 'http://www.w3.org/2000/svg';
    // Purpose: Canonical profile and widget path identifier.
    // Type: string. Units: pattern. Scope: flight overlay renderer.
    // Consumers: eventPath. Rationale: Preserve stable lookup without accepting arbitrary routes.
    const UUID_PATH = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';
    // Purpose: Canonical sanitized raster identity.
    // Type: RegExp. Units: hex digest. Scope: flight overlay renderer.
    // Consumers: drawImage. Rationale: Allow only content-addressed same-origin image assets.
    const ASSET_DIGEST = /^[0-9a-f]{64}$/;
    // Purpose: Allowed literal color values.
    // Type: RegExp. Units: color. Scope: flight overlay renderer.
    // Consumers: color. Rationale: Keep user style values independent of CSS URLs and rules.
    const CSS_COLOR = /^(?:transparent|#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8}))$/i;
    // Purpose: Allowed display font characters.
    // Type: RegExp. Units: family string. Scope: flight overlay renderer.
    // Consumers: layoutElement. Rationale: Support local font names without CSS declaration characters.
    const FONT_FAMILY = /^[\p{L}\p{N} ,_.'"-]+$/u;
    // Purpose: Convert degrees to radians.
    // Type: number. Units: radians per degree. Scope: flight overlay renderer.
    // Consumers: centerOf and project. Rationale: Evaluate spherical positions with trigonometric functions.
    const DEG = Math.PI / 180;
    // Purpose: Convert altitude and vertical speed.
    // Type: number. Units: metres per foot. Scope: flight overlay renderer.
    // Consumers: altitude, speed and landingValues. Rationale: Use the international foot for aviation displays.
    const METRES_PER_FOOT = .3048;
    // Purpose: Convert route distance and linear motion.
    // Type: number. Units: metres per nautical mile. Scope: flight overlay renderer.
    // Consumers: distance and mapFrame. Rationale: Use the international nautical mile for aviation displays.
    const METRES_PER_NAUTICAL_MILE = 1852;
    // Purpose: Convert elapsed intervals and linear rates.
    // Type: number. Units: seconds per hour. Scope: flight overlay renderer.
    // Consumers: duration and KNOTS_PER_MPS. Rationale: Keep telemetry units independent from display formatting.
    const SECONDS_PER_HOUR = 3600;
    // Purpose: Convert elapsed intervals and vertical motion.
    // Type: number. Units: seconds per minute. Scope: flight overlay renderer.
    // Consumers: duration, speed and landingValues. Rationale: Report aviation vertical speed per minute.
    const SECONDS_PER_MINUTE = 60;
    // Purpose: Convert canonical velocity to knots.
    // Type: number. Units: knots per metre per second. Scope: flight overlay renderer.
    // Consumers: speed. Rationale: Match navigation and instrument units.
    const KNOTS_PER_MPS = SECONDS_PER_HOUR / METRES_PER_NAUTICAL_MILE;

    // Keep absent style and motion options useful for an empty/new profile.
    // Type: Style and Motion. Units: px, opacity ratio and milliseconds.
    // Scope: one widget. Consumers: applyLayout, setVisibility and layoutElement.
    // Rationale: legible labels, transparent backing and restrained movement.
    const THEME = Object.freeze({
        font_family: 'sans-serif',
        font_size: 24,
        font_weight: 600,
        color: '#ffffff',
        background: 'transparent',
        opacity: 1,
        padding: 8,
        spacing: 4,
        border_color: 'transparent',
        border_width: 0,
        radius: 0,
        units: 'aviation',
    });
    // Purpose: Default motion for a profile without explicit transitions.
    // Type: Motion. Units: milliseconds and overshoot ratio. Scope: flight overlay renderer.
    // Consumers: applyLayout, layoutElement and setVisibility. Rationale: Use a restrained phase transition while keeping explicit zero values.
    const MOTION = Object.freeze({
        fade_in_ms: 500,
        fade_out_ms: 500,
        move_ms: 500,
        easing: 'spring',
        overshoot: .06,
    });
    // Bound a snapshot's paint work even when a user opens several maps.
    // Type: number. Units: points/channel, segments and groups.
    // Scope: each geographic snapshot and effective group ancestry.
    // Consumers: samplePairs, mapData and groupLayout.
    // Rationale: preserve stable memory and avoid repeating unbounded paths.
    const POINT_LIMIT = 1024;
    // Purpose: Bound discontinuous history rendered in a single view.
    // Type: number. Units: segments. Scope: flight overlay renderer.
    // Consumers: mapData and drawSeries. Rationale: Show recent observation segments without bridging recording gaps.
    const SEGMENT_LIMIT = 32;
    // Purpose: Bound group resolution to one admitted profile.
    // Type: number. Units: groups. Scope: flight overlay renderer.
    // Consumers: groupLayout. Rationale: Match the layout element limit while guarding invalid ancestry.
    const GROUP_DEPTH_LIMIT = 256;
    // Keep rendering CSS and timers within safe application limits.
    // Type: number. Units: pixels, milliseconds and seconds respectively.
    // Scope: one Browser Source. Consumers: applyLayout, layoutElement,
    // setVisibility, landingActive and connect.
    // Rationale: allow 8K/custom layouts and ordinary scene transitions.
    const CANVAS_LIMIT = 16384;
    // Purpose: Constrain relative layout offsets.
    // Type: number. Units: CSS pixels. Scope: flight overlay renderer.
    // Consumers: applyLayout. Rationale: Match the editor coordinate range including negative offsets.
    const POSITION_LIMIT = 32768;
    // Purpose: Constrain numeric appearance sizes.
    // Type: number. Units: CSS pixels. Scope: flight overlay renderer.
    // Consumers: layoutElement. Rationale: Match the persistence limits for font, padding, border and corner sizes.
    const STYLE_SIZE_LIMIT = 1024;
    // Purpose: Constrain configured transition durations.
    // Type: number. Units: milliseconds. Scope: flight overlay renderer.
    // Consumers: layoutElement and setVisibility. Rationale: Bound in-flight compositor effects while matching persisted controls.
    const MOTION_LIMIT_MS = 10000;
    // Purpose: Default time to publish one contact card.
    // Type: number. Units: seconds. Scope: flight overlay renderer.
    // Consumers: landingActive. Rationale: Allow time to read the measurements then free the composition.
    const LANDING_SECONDS = 45;
    // Purpose: Constrain the configured contact card lifetime.
    // Type: number. Units: seconds. Scope: flight overlay renderer.
    // Consumers: landingActive. Rationale: Match the profile limit for the persistent card.
    const MAX_LANDING_SECONDS = 600;
    // Purpose: Retry a stream Chromium refused to reconnect automatically.
    // Type: number. Units: milliseconds. Scope: flight overlay renderer.
    // Consumers: connect. Rationale: Restore an owned source without aggressive polling.
    const RECONNECT_MS = 2000;
    // Define a stable map scale and an automatic moving-map lookahead.
    // Type: number. Units: nautical miles, seconds, zoom ratio and CSS px.
    // Scope: one vector map. Consumers: projectMap and mapFrame.
    // Rationale: keep a nearby position legible without displaying invented geography.
    const EARTH_RADIUS_NM = 3440.065;
    // Purpose: Give fixed map zoom a stable base scale.
    // Type: number. Units: nautical miles. Scope: flight overlay renderer.
    // Consumers: mapFrame. Rationale: Show a 100 nm default span along the short axis.
    const FIXED_RADIUS_NM = 50;
    // Purpose: Pace automatic map scale by measured motion.
    // Type: number. Units: seconds. Scope: flight overlay renderer.
    // Consumers: mapFrame. Rationale: Display nearby route context at typical flight speeds.
    const FOLLOW_LOOKAHEAD_SECONDS = 480;
    // Purpose: Keep minimum automatic map coverage.
    // Type: number. Units: nautical miles. Scope: flight overlay renderer.
    // Consumers: mapFrame. Rationale: Avoid a jump to extreme magnification at low speed.
    const AUTO_MIN_RADIUS_NM = 12;
    // Purpose: Keep automatic follow mode local.
    // Type: number. Units: nautical miles. Scope: flight overlay renderer.
    // Consumers: mapFrame. Rationale: Preserve equal near-route visibility during fast motion.
    const AUTO_MAX_RADIUS_NM = 100;
    // Purpose: Remain readable with no known velocity.
    // Type: number. Units: nautical miles. Scope: flight overlay renderer.
    // Consumers: mapFrame. Rationale: Display a useful local area for static route points.
    const DEFAULT_AUTO_RADIUS_NM = 25;
    // Purpose: Constrain fixed map zoom out.
    // Type: number. Units: scale ratio. Scope: flight overlay renderer.
    // Consumers: mapFrame. Rationale: Match the persisted zoom lower bound.
    const MAP_MIN_ZOOM = .1;
    // Purpose: Constrain fixed map zoom in.
    // Type: number. Units: scale ratio. Scope: flight overlay renderer.
    // Consumers: mapFrame. Rationale: Match the persisted zoom upper bound.
    const MAP_MAX_ZOOM = 50;
    // Purpose: Leave room around fitted geography.
    // Type: number. Units: CSS pixels. Scope: flight overlay renderer.
    // Consumers: mapFrame. Rationale: Keep markers and line endpoints away from clipped edges.
    const MAP_MARGIN_PX = 12;
    // Purpose: Set stable intrinsic chart viewbox width.
    // Type: number. Units: SVG coordinates. Scope: flight overlay renderer.
    // Consumers: drawSeries and drawStatistics. Rationale: Let a small chart scale with the widget without losing relative geometry.
    const SERIES_WIDTH = 160;
    // Purpose: Set stable intrinsic chart viewbox height.
    // Type: number. Units: SVG coordinates. Scope: flight overlay renderer.
    // Consumers: drawSeries and drawStatistics. Rationale: Keep chart lines visible at compact panel sizes.
    const SERIES_HEIGHT = 44;

    // Purpose: Provide captions for supported WinApp locales.
    // Type: Record<string,Record<string,string>>. Units: localized text. Scope: flight overlay renderer.
    // Consumers: label and receive. Rationale: Use a shared locale for browser previews and OBS sources.
    const STRINGS = {
        en: {
            flight: 'Flight', departure: 'Departure', destination: 'Destination',
            aircraft: 'Aircraft', callsign: 'Callsign', airline: 'Airline',
            altitude: 'Altitude', agl: 'Height AGL', ias: 'Indicated airspeed',
            ground_speed: 'Ground speed', mach: 'Mach', vertical_speed: 'Vertical speed',
            heading: 'True heading', track: 'True track', phase: 'Flight phase',
            flight_time: 'Flight time', progress: 'Estimated route progress',
            eta: 'Estimated arrival (UTC)', remaining_time: 'Estimated time remaining',
            remaining_distance: 'Estimated distance remaining', temperature: 'Temperature',
            wind: 'Wind', map: 'Flight map', planned: 'Plan', flown: 'Flown',
            landing: 'Landing analysis', statistics: 'Flight statistics',
            touchdown: 'Touchdown rate', descent_rate: 'Pre-contact descent',
            load_factor: 'Load factor', pitch: 'Pitch', bank: 'Bank',
            runway: 'Runway', crosswind: 'Crosswind', lateral: 'Lateral deviation',
            threshold: 'Distance from threshold', approach_trace: 'Approach trace',
            distance: 'Flown distance', airborne: 'Airborne time', block_time: 'Block time',
            recorded_time: 'Recorded time',
            max_altitude: 'Maximum altitude', altitude_profile: 'Altitude profile',
            route: 'Route', test: 'TEST DATA', calm: 'Calm',
            draft_preview: 'Draft preview', phase_preview: 'Phase preview',
            test_flight: 'Test flight', live_data: 'Live data', preview_unavailable: 'Preview unavailable',
            unknown: 'Unknown', preflight: 'Preflight', taxi: 'Taxi', takeoff: 'Takeoff',
            climb: 'Climb', cruise: 'Cruise', descent: 'Descent', approach: 'Approach',
            parked: 'Parked', landing_phase: 'Landing',
        },
        cs: {
            flight: 'Let', departure: 'Odlet', destination: 'Cíl', aircraft: 'Letadlo',
            callsign: 'Volací znak', airline: 'Dopravce', altitude: 'Nadmořská výška',
            agl: 'Výška nad terénem', ias: 'Indikovaná rychlost', ground_speed: 'Rychlost vůči zemi',
            mach: 'Mach', vertical_speed: 'Vertikální rychlost', heading: 'Skutečný kurz',
            track: 'Skutečná trať', phase: 'Fáze letu', flight_time: 'Doba letu',
            progress: 'Odhad průběhu trasy', eta: 'Odhad příletu (UTC)',
            remaining_time: 'Odhad zbývajícího času', remaining_distance: 'Odhad zbývající vzdálenosti',
            temperature: 'Teplota', wind: 'Vítr', map: 'Mapa letu', planned: 'Plán',
            flown: 'Proletěno', landing: 'Analýza přistání', statistics: 'Statistiky letu',
            touchdown: 'Rychlost dosednutí', descent_rate: 'Klesání před dosednutím',
            load_factor: 'Přetížení', pitch: 'Podélný sklon', bank: 'Náklon', runway: 'Dráha',
            crosswind: 'Boční vítr', lateral: 'Boční odchylka', threshold: 'Vzdálenost od prahu',
            approach_trace: 'Průběh přiblížení', distance: 'Proletěná vzdálenost',
            airborne: 'Doba ve vzduchu', block_time: 'Celková doba letu',
            recorded_time: 'Doba záznamu',
            max_altitude: 'Maximální výška', altitude_profile: 'Výškový profil',
            route: 'Trasa', test: 'TESTOVACÍ DATA', calm: 'Bezvětří',
            draft_preview: 'Náhled úprav', phase_preview: 'Náhled fáze',
            test_flight: 'Testovací let', live_data: 'Živá data', preview_unavailable: 'Náhled není dostupný',
            unknown: 'Neznámá', preflight: 'Před letem', taxi: 'Pojíždění',
            takeoff: 'Vzlet', climb: 'Stoupání', cruise: 'Cestovní let',
            descent: 'Klesání', approach: 'Přiblížení', parked: 'Zaparkováno',
            landing_phase: 'Přistání',
        },
        de: {
            flight: 'Flug', departure: 'Abflug', destination: 'Ziel', aircraft: 'Flugzeug',
            callsign: 'Rufzeichen', airline: 'Fluggesellschaft', altitude: 'Flughöhe',
            agl: 'Höhe über Grund', ias: 'Angezeigte Fluggeschwindigkeit',
            ground_speed: 'Geschwindigkeit über Grund', mach: 'Mach',
            vertical_speed: 'Vertikalgeschwindigkeit', heading: 'Rechtweisender Steuerkurs',
            track: 'Rechtweisender Kurs', phase: 'Flugphase', flight_time: 'Flugzeit',
            progress: 'Geschätzter Streckenfortschritt', eta: 'Geschätzte Ankunft (UTC)',
            remaining_time: 'Geschätzte Restzeit', remaining_distance: 'Geschätzte Reststrecke',
            temperature: 'Temperatur', wind: 'Wind', map: 'Flugkarte', planned: 'Plan',
            flown: 'Geflogen', landing: 'Landeanalyse', statistics: 'Flugstatistik',
            touchdown: 'Aufsetzrate', descent_rate: 'Sinkrate vor dem Aufsetzen',
            load_factor: 'Lastvielfaches', pitch: 'Längsneigung', bank: 'Querneigung',
            runway: 'Landebahn', crosswind: 'Seitenwind', lateral: 'Seitliche Abweichung',
            threshold: 'Entfernung von der Schwelle', approach_trace: 'Anflugverlauf',
            distance: 'Geflogene Strecke', airborne: 'Zeit in der Luft', block_time: 'Blockzeit',
            recorded_time: 'Aufzeichnungszeit',
            max_altitude: 'Maximale Flughöhe', altitude_profile: 'Höhenprofil',
            route: 'Route', test: 'TESTDATEN', calm: 'Windstill',
            draft_preview: 'Entwurfsvorschau', phase_preview: 'Phasenvorschau',
            test_flight: 'Testflug', live_data: 'Livedaten', preview_unavailable: 'Vorschau nicht verfügbar',
            unknown: 'Unbekannt', preflight: 'Vor dem Flug', taxi: 'Rollen',
            takeoff: 'Start', climb: 'Steigflug', cruise: 'Reiseflug', descent: 'Sinkflug',
            approach: 'Anflug', parked: 'Geparkt', landing_phase: 'Landung',
        },
        sv: {
            flight: 'Flygning', departure: 'Avgång', destination: 'Destination',
            aircraft: 'Flygplan', callsign: 'Anropssignal', airline: 'Flygbolag',
            altitude: 'Höjd över havet', agl: 'Höjd över marken', ias: 'Indikerad flygfart',
            ground_speed: 'Markfart', mach: 'Mach', vertical_speed: 'Vertikalfart',
            heading: 'Sann kurs', track: 'Sann färdlinje', phase: 'Flygfas',
            flight_time: 'Flygtid', progress: 'Beräknad ruttförloppsgrad',
            eta: 'Beräknad ankomst (UTC)', remaining_time: 'Beräknad återstående tid',
            remaining_distance: 'Beräknad återstående sträcka', temperature: 'Temperatur',
            wind: 'Vind', map: 'Färdkarta', planned: 'Planerad', flown: 'Flugen',
            landing: 'Landningsanalys', statistics: 'Flygstatistik', touchdown: 'Sättningsfart',
            descent_rate: 'Sjunkhastighet före sättning', load_factor: 'Lastfaktor',
            pitch: 'Tippvinkel', bank: 'Bankningsvinkel', runway: 'Landningsbana',
            crosswind: 'Sidvind', lateral: 'Sidavvikelse', threshold: 'Avstånd från tröskeln',
            approach_trace: 'Inflygningsprofil', distance: 'Flugen sträcka',
            airborne: 'Tid i luften', block_time: 'Blocktid', max_altitude: 'Maxhöjd',
            recorded_time: 'Inspelad tid',
            altitude_profile: 'Höjdprofil', route: 'Rutt', test: 'TESTDATA', calm: 'Vindstilla',
            draft_preview: 'Förhandsvisning av utkast', phase_preview: 'Förhandsvisning av fas',
            test_flight: 'Testflygning', live_data: 'Livedata', preview_unavailable: 'Förhandsvisningen är inte tillgänglig',
            unknown: 'Okänd', preflight: 'Före start', taxi: 'Taxning', takeoff: 'Start',
            climb: 'Stigning', cruise: 'Marschflygning', descent: 'Nedstigning',
            approach: 'Inflygning', parked: 'Parkerad', landing_phase: 'Landning',
        },
    };

    const canvas = document.getElementById('canvas');
    const indicator = document.getElementById('test-indicator');
    const previewPage = location.pathname.startsWith('/preview/');
    const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)');
    const widgets = new Map();
    const formatters = new Map();
    const percentages = new Map();
    let language = 'en';
    let layoutKey = '';
    let last = null;
    let activeLanding = null;
    let expiry = Infinity;
    let expiryTimer = null;

    /**
     * Get one localized caption for the currently displayed state.
     * @param {string} key Internal metric, phase or section name.
     * @returns {string} Known caption, or the unknown-value marker.
     */
    function label(key) {
        const labels = STRINGS[language];
        return Object.hasOwn(labels, key) ? labels[key] : STRINGS.en[key] ?? '—';
    }

    /**
     * Read a provided display string without interpreting its content.
     * @param {string|number|boolean|null|undefined} value Wire value.
     * @returns {string|null} Nonblank string, or null when unavailable.
     */
    function text(value) {
        return typeof value === 'string' && value.trim() ? value : null;
    }

    /**
     * Clamp a finite presentation value while preserving explicit zero.
     * @param {number|string|boolean|null|undefined} value Wire value.
     * @param {number} fallback Replacement for nonnumeric input.
     * @param {number} low Inclusive minimum.
     * @param {number} high Inclusive maximum.
     * @returns {number} Finite value within the supplied interval.
     */
    function bounded(value, fallback, low, high) {
        return Number.isFinite(value) ? Math.min(high, Math.max(low, value)) : fallback;
    }

    /**
     * Select a literal color or use a safe fallback.
     * @param {string|number|boolean|null|undefined} value Configured appearance value.
     * @param {string} fallback Known default CSS color literal.
     * @returns {string} Hex color or transparent.
     */
    function color(value, fallback) {
        return typeof value === 'string' && CSS_COLOR.test(value) ? value : fallback;
    }

    /**
     * Format a finite value with the current language and optional units.
     * @param {number|string|boolean|null|undefined} value Canonical quantity.
     * @param {string} [unit=''] Display unit following the number.
     * @param {number} [digits=0] Fraction digits to display.
     * @returns {string|null} Formatted quantity or null for unavailable data.
     */
    function number(value, unit = '', digits = 0) {
        if (!Number.isFinite(value)) return null;
        const key = language + ':' + digits;
        if (!formatters.has(key)) {
            formatters.set(key, new Intl.NumberFormat(language, {
                maximumFractionDigits: digits,
                minimumFractionDigits: digits,
            }));
        }
        const formatted = formatters.get(key).format(value);
        return unit ? formatted + ' ' + unit : formatted;
    }

    /**
     * Format metres using the widget's aviation or metric units.
     * @param {number|string|boolean|null|undefined} value Altitude or length in metres.
     * @param {boolean} metric Whether to display metres.
     * @returns {string|null} Metres or feet, or null when unavailable.
     */
    function altitude(value, metric) {
        if (!Number.isFinite(value)) return null;
        return metric ? number(value, 'm') : number(value / METRES_PER_FOOT, 'ft');
    }

    /**
     * Format a signed linear rate without conflating speed and height change.
     * @param {number|string|boolean|null|undefined} value Meters per second.
     * @param {boolean} metric Whether to show metric units.
     * @param {boolean} [vertical=false] Whether the rate is vertical.
     * @returns {string|null} Localized speed or an unavailable value.
     */
    function speed(value, metric, vertical = false) {
        if (!Number.isFinite(value)) return null;
        if (vertical) {
            return metric
                ? number(value, 'm/s', 1)
                : number(value * SECONDS_PER_MINUTE / METRES_PER_FOOT, 'ft/min');
        }
        return metric ? number(value * 3.6, 'km/h') : number(value * KNOTS_PER_MPS, 'kt');
    }

    /**
     * Format distance already expressed in nautical miles on the wire.
     * @param {number|string|boolean|null|undefined} value Distance in nautical miles.
     * @param {boolean} metric Whether to display kilometers.
     * @returns {string|null} Localized distance or an unavailable value.
     */
    function distance(value, metric) {
        if (!Number.isFinite(value)) return null;
        return metric ? number(value * METRES_PER_NAUTICAL_MILE / 1000, 'km') : number(value, 'nm');
    }

    /**
     * Format true heading, track or wind direction.
     * @param {number|string|boolean|null|undefined} value Angle in degrees.
     * @returns {string|null} Three-digit compass display or an unavailable value.
     */
    function bearing(value) {
        if (!Number.isFinite(value)) return null;
        return String((Math.round(value) % 360 + 360) % 360).padStart(3, '0') + '°';
    }

    /**
     * Display an elapsed flight interval even when it exceeds one day.
     * @param {number|string|boolean|null|undefined} value Elapsed seconds.
     * @returns {string|null} H:MM:SS or null when unavailable.
     */
    function duration(value) {
        if (!Number.isFinite(value) || value < 0) return null;
        const seconds = Math.floor(value);
        const hours = Math.floor(seconds / SECONDS_PER_HOUR);
        const minutes = Math.floor(seconds / SECONDS_PER_MINUTE) % SECONDS_PER_MINUTE;
        return [hours, String(minutes).padStart(2, '0'), String(seconds % 60).padStart(2, '0')].join(':');
    }

    /**
     * Present wind with both direction and speed where measured.
     * @param {Fields} data Observed wind_velocity_mps and wind_direction_deg.
     * @param {boolean} metric Whether to show metric velocity.
     * @returns {string|null} Wind observation or unavailable.
     */
    function wind(data, metric) {
        if (data.wind_velocity_mps === 0) return label('calm');
        const velocity = speed(data.wind_velocity_mps, metric);
        const direction = bearing(data.wind_direction_deg);
        return [direction, velocity].filter(Boolean).join(' / ') || null;
    }

    /**
     * Combine only the route endpoints present in the record.
     * @param {Fields} flight Published origin, destination and optional names.
     * @returns {string|null} Route or the single known endpoint.
     */
    function routeText(flight) {
        return [text(flight.origin), text(flight.destination)].filter(Boolean).join(' → ') || null;
    }

    /**
     * Present airport code and name together when both are available.
     * @param {string|number|boolean|null|undefined} code Observed or planned code.
     * @param {string|number|boolean|null|undefined} name Optional display name.
     * @returns {string|null} The known airport details, or unavailable.
     */
    function airport(code, name) {
        return [...new Set([text(code), text(name)].filter(Boolean))].join(' · ') || null;
    }

    /**
     * Resolve the metric for one widget from the current snapshot.
     * @param {string} kind Widget library kind.
     * @param {Snapshot} state Current canonical public data.
     * @param {boolean} metric Whether to present metric quantities.
     * @returns {string|null} Display value, or null when unavailable.
     */
    function valueFor(kind, state, metric) {
        const data = state.freshness === 'live' ? state.telemetry ?? {} : {};
        const flight = state.flight ?? {};
        switch (kind) {
            case 'flight':
                return [text(flight.flight_number) ?? text(flight.callsign), routeText(flight)]
                    .filter(Boolean).join(' · ') || null;
            case 'departure': return airport(flight.origin, flight.origin_name);
            case 'destination': return airport(flight.destination, flight.destination_name);
            case 'aircraft': return text(flight.aircraft);
            case 'callsign': return text(flight.callsign);
            case 'airline': return text(flight.airline);
            case 'altitude': return altitude(data.altitude_m, metric);
            case 'agl': return altitude(data.agl_m, metric);
            case 'ias': return speed(data.indicated_airspeed_mps, metric);
            case 'ground_speed': return speed(data.ground_speed_mps, metric);
            case 'mach': return number(data.mach, '', 2);
            case 'vertical_speed': return speed(data.vertical_speed_mps, metric, true);
            case 'heading': return bearing(data.heading_deg);
            case 'track': return bearing(data.track_deg);
            case 'phase': return label(state.phase === 'landing' ? 'landing_phase' : state.phase ?? 'unknown');
            case 'flight_time':
                return state.freshness === 'live' ? duration(flight.elapsed_seconds) : null;
            case 'progress': {
                if (state.freshness !== 'live' || !Number.isFinite(flight.progress)) return null;
                if (!percentages.has(language)) {
                    percentages.set(language, new Intl.NumberFormat(language, {style: 'percent'}));
                }
                return percentages.get(language).format(flight.progress);
            }
            case 'eta': {
                if (state.freshness !== 'live') return null;
                const eta = text(flight.eta_utc);
                const date = eta && Date.parse(eta);
                if (!Number.isFinite(date)) return null;
                return new Date(date).toISOString().slice(11, 16);
            }
            case 'remaining_time':
                return state.freshness === 'live' ? duration(flight.remaining_seconds) : null;
            case 'remaining_distance':
                return state.freshness === 'live' ? distance(flight.remaining_distance_nm, metric) : null;
            case 'temperature': return number(data.ambient_temperature_c, '°C');
            case 'wind': return wind(data, metric);
            default: return null;
        }
    }

    /**
     * Create an SVG node of a renderer-owned type.
     * @param {string} name SVG element name.
     * @param {string} [style=''] Internal CSS class.
     * @returns {SVGElement} Unattached SVG element.
     */
    function svgNode(name, style = '') {
        const node = document.createElementNS(SVG_NS, name);
        if (style) node.setAttribute('class', style);
        return node;
    }

    /**
     * Add the persistent elements for a geographic view.
     * @param {HTMLElement} parent Widget or route figure.
     * @param {SVGSVGElement} [svg] Existing thumbnail SVG if already supplied.
     * @returns {MapView} Stable paths and aircraft marker.
     */
    function mapView(parent, svg = svgNode('svg')) {
        const planned = svgNode('path', 'map-plan');
        const flown = svgNode('path', 'map-flown');
        const marker = svgNode('g', 'map-marker');
        const arrow = svgNode('path');
        const dot = svgNode('circle');
        arrow.setAttribute('d', 'M0 -7L4 5L0 2L-4 5Z');
        dot.setAttribute('r', '3');
        marker.append(arrow, dot);
        svg.setAttribute('role', 'img');
        svg.append(planned, flown, marker);
        if (!svg.parentNode) parent.append(svg);
        return {svg, planned, flown, marker, arrow, dot};
    }

    /**
     * Allocate a reusable chart shell with explicit caption and SVG role.
     * @param {HTMLElement} parent Summary widget chart region.
     * @returns {Figure} Stable caption and data path.
     */
    function figure(parent) {
        const container = document.createElement('figure');
        container.className = 'summary-chart';
        const caption = document.createElement('figcaption');
        const svg = svgNode('svg');
        const path = svgNode('path', 'summary-series');
        svg.setAttribute('role', 'img');
        svg.append(path);
        container.append(caption, svg);
        parent.append(container);
        return {container, caption, svg, path};
    }

    /**
     * Construct a stable subtree when a widget enters the layout.
     * @param {Widget} widget Configured widget with its own immutable ID.
     * @param {WidgetLayout} layout Effective layout resolved for this widget.
     * @returns {WidgetView} View owned by the widget's identity.
     */
    function createWidget(widget, layout) {
        const root = document.createElement('div');
        root.classList.add('overlay-widget', 'widget-' + widget.kind);
        root.dataset.id = widget.id;
        const view = {root, kind: widget.kind, layout, opacity: 0, retired: false};
        if (widget.kind === 'shape' || widget.kind === 'separator') {
            if (widget.kind === 'separator') {
                const rule = document.createElement('div');
                rule.className = 'widget-rule';
                root.append(rule);
            }
        } else {
            view.label = document.createElement('div');
            view.label.className = 'widget-label';
            view.value = document.createElement('div');
            view.value.className = 'widget-value';
            view.value.append(document.createTextNode(''));
            root.append(view.label, view.value);
            if (widget.kind === 'image') {
                view.image = document.createElement('img');
                view.image.decoding = 'async';
                view.image.addEventListener('error', () => {
                    view.assetFailed = true;
                    if (last && !view.retired) drawWidgets(last);
                });
                view.image.addEventListener('load', () => {
                    if (view.assetFailed && last && !view.retired) {
                        view.assetFailed = false;
                        drawWidgets(last);
                    }
                });
                root.append(view.image);
            }
            if (widget.kind === 'map') {
                view.view = mapView(root);
                const legend = document.createElement('p');
                legend.className = 'map-legend';
                legend.append(document.createElement('span'), document.createElement('span'));
                root.append(legend);
            }
            if (widget.kind === 'landing' || widget.kind === 'statistics') {
                view.metrics = document.createElement('dl');
                view.metrics.className = 'summary-metrics';
                const charts = document.createElement('div');
                charts.className = 'summary-charts';
                root.append(view.metrics, charts);
                view.trace = figure(charts);
                if (widget.kind === 'statistics') {
                    view.thumbnail = figure(charts);
                    view.thumbnail.path.remove();
                    view.view = mapView(view.thumbnail.container, view.thumbnail.svg);
                }
            }
        }
        return view;
    }

    /**
     * Resolve group offsets and styles in ancestor-before-child order.
     * @param {string|null|undefined} id Immediate parent group UUID.
     * @param {Map<string,Group>} groups Available groups in the current layout.
     * @param {Record<string,Override>} overrides Sparse current phase overrides.
     * @param {Map<string,GroupLayout>} cache Previously resolved chains.
     * @returns {GroupLayout} Inherited placement, appearance and visibility.
     */
    function groupLayout(id, groups, overrides, cache) {
        if (!id) return {x: 0, y: 0, visible: true, style: {}};
        if (cache.has(id)) return cache.get(id);
        const seen = new Set();
        const ancestors = [];
        let parentId = id;
        while (parentId && !cache.has(parentId) && !seen.has(parentId)) {
            const group = groups.get(parentId);
            if (!group || ancestors.length >= GROUP_DEPTH_LIMIT) break;
            ancestors.push(group);
            seen.add(parentId);
            parentId = group.group_id;
        }

        // Profile validation rejects invalid relationships. This read-only guard
        // still hides malformed input instead of leaving the renderer in a loop.
        const root = parentId
            ? cache.get(parentId) ?? {x: 0, y: 0, visible: false, style: {}}
            : {x: 0, y: 0, visible: true, style: {}};
        let inherited = root;
        for (const group of ancestors.reverse()) {
            const change = overrides[group.id] ?? {};
            inherited = {
                x: inherited.x + (change.x ?? group.x ?? 0),
                y: inherited.y + (change.y ?? group.y ?? 0),
                visible: inherited.visible && (change.visible ?? group.visible) !== false,
                style: {...inherited.style, ...group.style, ...change.style},
            };
            cache.set(group.id, inherited);
        }
        return cache.get(id) ?? inherited;
    }

    /**
     * Choose the requested movement easing within compositor-safe limits.
     * @param {Motion} motion Configured movement curve and overshoot.
     * @returns {string} CSS transition timing function.
     */
    function movementEasing(motion) {
        if (motion.easing !== 'spring') {
            const requested = String(motion.easing).replaceAll('_', '-');
            if (['ease', 'linear', 'ease-in', 'ease-out', 'ease-in-out'].includes(requested)) {
                return requested;
            }
        }
        const overshoot = bounded(motion.overshoot, MOTION.overshoot, 0, .2);
        return 'cubic-bezier(.2, .8, .25, ' + (1 + overshoot * 2) + ')';
    }

    /**
     * Assign a changed CSS value without restarting a transition for identical layouts.
     * @param {CSSStyleDeclaration} style Target element's inline style.
     * @param {string} property Renderer-owned CSS property name.
     * @param {string} value Validated CSS literal.
     * @returns {void} Updates only when the target differs.
     */
    function css(style, property, value) {
        if (style.getPropertyValue(property) !== value) style.setProperty(property, value);
    }

    /**
     * Apply changed geometry and appearance while leaving content nodes mounted.
     * @param {WidgetView} view Retained presentation nodes and current layout.
     * @param {number} index Stacking index from the canonical composition.
     * @param {boolean} enter Whether this widget is entering a new layout.
     * @returns {void} Sets transition targets without recreating a widget.
     */
    function layoutElement(view, index, enter) {
        const {style, x, y, width, height, motion} = view.layout;
        const element = view.root.style;
        const border = bounded(style.border_width, THEME.border_width, 0, STYLE_SIZE_LIMIT);
        const family = typeof style.font_family === 'string' && FONT_FAMILY.test(style.font_family)
            && CSS.supports('font-family', style.font_family)
            ? style.font_family
            : THEME.font_family;
        const weight = ['normal', 'bold', 'lighter', 'bolder'].includes(style.font_weight)
            ? style.font_weight
            : String(bounded(style.font_weight, THEME.font_weight, 1, 1000));
        css(element, '--move-easing', movementEasing(motion));
        const movement = enter ? 0 : bounded(motion.move_ms, MOTION.move_ms, 0, MOTION_LIMIT_MS);
        css(element, '--move-duration', movement + 'ms');
        css(element, 'transform', 'translate(' + x + 'px, ' + y + 'px)');
        css(element, 'width', width + 'px');
        css(element, 'height', height + 'px');
        css(element, 'z-index', String(index));
        css(element, 'font-family', family);
        css(element, 'font-size', bounded(style.font_size, THEME.font_size, 1, STYLE_SIZE_LIMIT) + 'px');
        css(element, 'font-weight', weight);
        css(element, 'color', color(style.color, THEME.color));
        css(element, 'background-color', color(style.background, THEME.background));
        css(element, 'gap', bounded(style.spacing, THEME.spacing, 0, STYLE_SIZE_LIMIT) + 'px');
        const primitive = ['shape', 'separator'].includes(view.kind);
        css(element, 'padding', bounded(style.padding, primitive ? 0 : THEME.padding, 0, STYLE_SIZE_LIMIT) + 'px');
        css(element, 'border-color', color(style.border_color, THEME.border_color));
        css(element, 'border-width', border + 'px');
        css(element, 'border-radius', bounded(style.radius, THEME.radius, 0, STYLE_SIZE_LIMIT) + 'px');
        css(element, '--rule-width', Math.max(1, border) + 'px');
        css(element, '--plan-color', color(view.layout.settings.planned_color, '#65d8ff'));
        css(element, '--flown-color', color(view.layout.settings.flown_color, '#ffe9ab'));
        css(element, '--aircraft-color', color(view.layout.settings.aircraft_color, '#ffffff'));
    }

    /**
     * Continue a changed fade from its currently rendered opacity.
     * @param {WidgetView} view Stable view and optional in-progress animation.
     * @param {boolean} visible Effectively visible in the resolved layout.
     * @returns {void} Keeps a bounded opacity target without restarting equal fades.
     */
    function setVisibility(view, visible) {
        const {style, motion} = view.layout;
        const next = visible ? bounded(style.opacity, 1, 0, 1) : 0;
        if (next === view.opacity) return;
        const rendered = Number(getComputedStyle(view.root).opacity);
        const fadeTime = next > view.opacity
            ? bounded(motion.fade_in_ms, MOTION.fade_in_ms, 0, MOTION_LIMIT_MS)
            : bounded(motion.fade_out_ms, MOTION.fade_out_ms, 0, MOTION_LIMIT_MS);
        view.fade?.cancel();
        view.opacity = next;
        view.root.style.opacity = String(next);
        view.fade = !reduceMotion.matches && fadeTime && rendered !== next
            ? view.root.animate([{opacity: rendered}, {opacity: next}], {duration: fadeTime, easing: 'ease-out'})
            : undefined;
    }

    /**
     * Remove an obsolete source after its fade unless an update reuses it.
     * @param {string} id Retained widget UUID.
     * @param {WidgetView} view Retiring widget view.
     * @returns {void} Removes the node once the matching retirement completes.
     */
    function retireWidget(id, view) {
        if (view.retired) return;
        view.retired = true;
        setVisibility(view, false);
        const remove = () => {
            if (view.retired && widgets.get(id) === view) {
                view.root.remove();
                widgets.delete(id);
            }
        };
        if (view.fade) view.fade.finished.then(remove, () => {});
        else remove();
    }

    /**
     * Fit only the dedicated interactive preview in an ordinary browser window.
     * @returns {void} Leaves OBS sizing in unscaled CSS pixels.
     */
    function fitPreview() {
        if (!previewPage || !canvas.offsetWidth || !canvas.offsetHeight) return;
        const scale = Math.min(1, innerWidth / canvas.offsetWidth, innerHeight / canvas.offsetHeight);
        css(canvas.style, 'transform', 'scale(' + scale + ')');
    }

    /**
     * Resolve a changed profile/phase while preserving each newly effective layer.
     * @param {Profile} profile Active published or private draft layout.
     * @param {string|undefined} phase Committed phase shared by sources.
     * @param {string|null|undefined} widgetId Requested standalone widget, if any.
     * @returns {void} Reconciles widget geometry and retires removed views.
     */
    function applyLayout(profile, phase, widgetId) {
        const current = widgetId ? profile.widgets.find(widget => widget.id === widgetId) : null;
        const items = widgetId ? (current ? [current] : []) : profile.widgets;
        const width = bounded(current?.width ?? profile.width, 1, 1, CANVAS_LIMIT);
        const height = bounded(current?.height ?? profile.height, 1, 1, CANVAS_LIMIT);
        css(canvas.style, 'width', width + 'px');
        css(canvas.style, 'height', height + 'px');
        const resolvedGroups = new Map();
        const groups = new Map(profile.groups.map(group => [group.id, group]));
        const overrides = profile.overrides?.[phase] ?? {};
        const motion = {...MOTION, ...profile.transitions};
        const active = new Set();
        items.forEach((widget, index) => {
            const override = overrides[widget.id] ?? {};
            const parent = groupLayout(widget.group_id, groups, overrides, resolvedGroups);
            const primitive = ['shape', 'separator'].includes(widget.kind);
            const layout = {
                x: current ? 0 : bounded(override.x ?? widget.x, 0, -POSITION_LIMIT, POSITION_LIMIT) + parent.x,
                y: current ? 0 : bounded(override.y ?? widget.y, 0, -POSITION_LIMIT, POSITION_LIMIT) + parent.y,
                width: current ? width : bounded(override.width ?? widget.width, 1, 1, CANVAS_LIMIT),
                height: current ? height : bounded(override.height ?? widget.height, 1, 1, CANVAS_LIMIT),
                visible: (override.visible ?? widget.visible) !== false && parent.visible,
                visibilityReason: !parent.visible ? 'group_hidden' : override.visible === false ? 'phase_hidden' : 'hidden',
                style: {
                    ...THEME,
                    ...(primitive ? {padding: 0} : {}),
                    ...(widget.kind === 'shape' ? {background: THEME.color} : {}),
                    ...profile.theme, ...parent.style, ...widget.style, ...override.style,
                },
                settings: {...widget.settings, ...override.settings},
                motion,
            };
            let view = widgets.get(widget.id);
            if (view?.kind !== widget.kind) {
                view?.root.remove();
                view = createWidget(widget, layout);
                widgets.set(widget.id, view);
                canvas.append(view.root);
                layoutElement(view, index, true);
            } else {
                view.layout = layout;
                view.retired = false;
                layoutElement(view, index, false);
            }
            active.add(widget.id);
        });
        for (const [id, view] of widgets) {
            if (!active.has(id)) retireWidget(id, view);
        }
        fitPreview();
    }

    /**
     * Sample finite coordinate or chart pairs within a drawing budget.
     * @param {Pair[]|undefined} points Canonical channel supplied in order.
     * @param {number} [limit=POINT_LIMIT] Maximum retained pairs.
     * @returns {Pair[]} Valid pairs retaining both endpoint observations.
     */
    function samplePairs(points, limit = POINT_LIMIT) {
        if (!Array.isArray(points) || !points.length) return [];
        const count = Math.min(points.length, limit);
        const result = [];
        for (let index = 0; index < count; index += 1) {
            const point = points[Math.round(index * (points.length - 1) / Math.max(1, count - 1))];
            if (Array.isArray(point) && Number.isFinite(point[0]) && Number.isFinite(point[1])) {
                result.push([point[0], point[1]]);
            }
        }
        return result;
    }

    /**
     * Read bounded route geometry and available position/heading once per snapshot.
     * @param {Snapshot} state Current shared state across map instances.
     * @param {boolean} [showLive=true] Whether to include the aircraft position.
     * @returns {MapData} Geography and compact change key.
     */
    function mapData(state, showLive = true) {
        const data = showLive && state.freshness === 'live' ? state.telemetry ?? {} : {};
        const {latitude_deg: lat, longitude_deg: lon, track_deg: track, heading_deg: heading} = data;
        const position = Number.isFinite(lat) && Number.isFinite(lon) && Math.abs(lat) <= 90 && Math.abs(lon) <= 180
            ? [lat, lon] : null;
        const valid = ([latitude, longitude]) => Math.abs(latitude) <= 90 && Math.abs(longitude) <= 180;
        const planned = samplePairs(state.route?.planned).filter(valid);
        const tracks = Array.isArray(state.route?.flown_segments)
            ? state.route.flown_segments.slice(-SEGMENT_LIMIT)
            : [state.route?.flown];
        const perSegment = Math.floor(POINT_LIMIT / Math.max(1, tracks.length));
        const flown = tracks.map(segment => samplePairs(segment, perSegment).filter(valid))
            .filter(segment => segment.length);
        const speed = Number.isFinite(data.ground_speed_mps) ? data.ground_speed_mps : null;
        const compass = {
            track: Number.isFinite(track) ? track : null,
            heading: Number.isFinite(heading) ? heading : null,
        };
        const frame = {planned, flown, position, speed, ...compass};
        return {...frame, key: JSON.stringify(frame)};
    }

    /**
     * Locate the geographic mean without splitting routes at the date line.
     * @param {Pair[]} points Canonical latitude and longitude pairs.
     * @returns {Pair} Mean geographic center or the first available observation.
     */
    function centerOf(points) {
        let east = 0;
        let north = 0;
        let vertical = 0;
        for (const [lat, lon] of points) {
            east += Math.cos(lat * DEG) * Math.sin(lon * DEG);
            north += Math.cos(lat * DEG) * Math.cos(lon * DEG);
            vertical += Math.sin(lat * DEG);
        }
        const horizontal = Math.hypot(east, north);
        if (!Math.hypot(horizontal, vertical)) return points[0] ?? [0, 0];
        return [Math.atan2(vertical, horizontal) / DEG, Math.atan2(east, north) / DEG];
    }

    /**
     * Project a real coordinate into the local offline azimuthal view.
     * @param {Pair} point Latitude and longitude in degrees.
     * @param {Pair} origin Projected map center in latitude and longitude degrees.
     * @param {number} turn True map-up orientation in radians.
     * @returns {Pair} Screen-directed projected coordinate in nautical miles.
     */
    function project(point, origin, turn) {
        const lat = point[0] * DEG;
        const originLat = origin[0] * DEG;
        const lonDifference = (point[1] - origin[1]) * DEG;
        const east = Math.cos(lat) * Math.sin(lonDifference);
        const north = Math.cos(originLat) * Math.sin(lat)
            - Math.sin(originLat) * Math.cos(lat) * Math.cos(lonDifference);
        const dot = Math.sin(originLat) * Math.sin(lat)
            + Math.cos(originLat) * Math.cos(lat) * Math.cos(lonDifference);
        const sine = Math.hypot(east, north);
        const scale = sine ? EARTH_RADIUS_NM * Math.atan2(sine, dot) / sine : 0;
        return [
            scale * (east * Math.cos(turn) - north * Math.sin(turn)),
            -scale * (east * Math.sin(turn) + north * Math.cos(turn)),
        ];
    }

    /**
     * Compose a real map viewport from independent framing, zoom and translation choices.
     * @param {Pair[]} points Available projected route bounds in nautical miles.
     * @param {boolean} follow Whether to keep the aircraft centered.
     * @param {number|null} speed Observed ground speed in metres per second.
     * @param {Settings} options Zoom mode and zoom multiplier.
     * @param {number} width Viewport width in CSS pixels.
     * @param {number} height Viewport height in CSS pixels.
     * @returns {{x:number,y:number,scale:number}} Projected center and CSS-pixel scale.
     */
    function mapFrame(points, follow, speed, options, width, height) {
        const xs = points.map(point => point[0]);
        const ys = points.map(point => point[1]);
        const extents = xs.length
            ? [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)]
            : [0, 0, 0, 0];
        const [left, right, top, bottom] = extents;
        const x = follow ? 0 : (left + right) / 2;
        const y = follow ? 0 : (top + bottom) / 2;
        const usableWidth = Math.max(1, width - MAP_MARGIN_PX * 2);
        const usableHeight = Math.max(1, height - MAP_MARGIN_PX * 2);
        const physicalRadius = follow && speed !== null
            ? bounded(AUTO_MIN_RADIUS_NM + speed * FOLLOW_LOOKAHEAD_SECONDS / METRES_PER_NAUTICAL_MILE,
                DEFAULT_AUTO_RADIUS_NM, AUTO_MIN_RADIUS_NM, AUTO_MAX_RADIUS_NM)
            : DEFAULT_AUTO_RADIUS_NM;
        const shortAxis = Math.min(usableWidth, usableHeight);
        if (options.zoom_mode === 'fixed') {
            const zoom = bounded(options.zoom, 1, MAP_MIN_ZOOM, MAP_MAX_ZOOM);
            return {x, y, scale: shortAxis / (2 * FIXED_RADIUS_NM) * zoom};
        }
        if (follow || points.length < 2) return {x, y, scale: shortAxis / (2 * physicalRadius)};
        return {
            x,
            y,
            scale: Math.min(usableWidth / Math.max(1, right - left), usableHeight / Math.max(1, bottom - top)),
        };
    }

    /**
     * Update a retained offline map without requesting any map tiles.
     * @param {MapView} view Existing geographic paths and marker.
     * @param {MapData} data Shared planned and flown samples and current position.
     * @param {Settings} options Independent frame, zoom, orientation and channel visibility.
     * @param {number} width Effective widget width in CSS pixels.
     * @param {number} height Effective widget height in CSS pixels.
     * @returns {boolean} Whether the map displays actual or planned geography.
     */
    function projectMap(view, data, options, width, height) {
        const planned = options.show_planned === false ? [] : data.planned;
        const flown = options.show_flown === false ? [] : data.flown;
        const marker = options.show_aircraft === false ? null : data.position;
        const follow = options.framing === 'follow' && data.position !== null;
        const points = [...planned, ...flown.flat(), ...(marker ? [marker] : [])];
        const available = Boolean(points.length);
        const key = JSON.stringify([data.key, options, width, height, language]);
        if (key === view.key) return available;
        view.key = key;

        const origin = follow ? data.position : centerOf(points);
        const degrees = options.orientation === 'track' && data.track !== null ? data.track : 0;
        const rotation = degrees * DEG;
        const projected = points.map(point => project(point, origin, rotation));
        const frame = mapFrame(projected, follow, data.speed, options, width, height);
        const screenPoint = ([x, y]) => [
            (width / 2 + (x - frame.x) * frame.scale).toFixed(2),
            (height / 2 + (y - frame.y) * frame.scale).toFixed(2),
        ];
        const channel = coordinates => {
            const projected = coordinates.map(point => screenPoint(project(point, origin, rotation)).join(' '));
            // A round zero-length line paints the one measured fix in a channel.
            if (projected.length === 1) projected.push(projected[0]);
            return projected.map((point, index) => (index ? 'L' : 'M') + point).join(' ');
        };

        view.svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);
        view.svg.setAttribute('aria-label', label('map'));
        view.planned.setAttribute('d', channel(planned));
        view.flown.setAttribute('d', flown.map(channel).join(' '));
        view.marker.setAttribute('visibility', marker ? 'visible' : 'hidden');
        if (marker) {
            const [x, y] = screenPoint(project(marker, origin, rotation));
            const angle = (data.heading ?? data.track ?? degrees) - degrees;
            view.marker.setAttribute('transform', 'translate(' + x + ' ' + y + ') rotate(' + angle + ')');
            const directional = data.heading !== null || data.track !== null;
            view.arrow.setAttribute('visibility', directional ? 'visible' : 'hidden');
            view.dot.setAttribute('visibility', directional ? 'hidden' : 'visible');
        }
        return available;
    }

    /**
     * Update one actual measured trace with stable chart nodes and absent-data behavior.
     * @param {Figure} chart Existing chart caption and line path.
     * @param {Array<Pair[]|undefined>} values Continuous segments of ordered time/value records.
     * @param {string} caption Localized chart caption.
     * @returns {boolean} Whether at least two distinct times were available.
     */
    function drawSeries(chart, values, caption) {
        const channels = values.slice(-SEGMENT_LIMIT);
        const limit = Math.floor(POINT_LIMIT / Math.max(1, channels.length));
        const segments = channels.map(segment => samplePairs(segment, limit))
            .filter(segment => segment.length >= 2 && segment[0][0] !== segment.at(-1)[0]);
        const points = segments.flat();
        const xs = points.map(point => point[0]);
        const ys = points.map(point => point[1]);
        const spansTime = points.length > 1 && Math.min(...xs) < Math.max(...xs);
        chart.container.hidden = !spansTime;
        if (!spansTime) return false;
        const key = JSON.stringify([segments, caption]);
        if (key === chart.key) return true;
        chart.key = key;
        const minX = Math.min(...xs);
        const deltaX = Math.max(...xs) - minX;
        const minY = Math.min(...ys);
        const deltaY = Math.max(...ys) - minY;
        // Leave a two-pixel margin so line caps and constant traces remain visible.
        const path = segments.map(segment => segment.map(([x, y], index) => {
            const px = 2 + (x - minX) / deltaX * (SERIES_WIDTH - 4);
            const py = deltaY ? SERIES_HEIGHT - 2 - (y - minY) / deltaY * (SERIES_HEIGHT - 4) : SERIES_HEIGHT / 2;
            return (index ? 'L' : 'M') + px.toFixed(2) + ' ' + py.toFixed(2);
        }).join(' ')).join(' ');
        chart.caption.textContent = caption;
        chart.svg.setAttribute('aria-label', caption);
        chart.svg.setAttribute('viewBox', '0 0 ' + SERIES_WIDTH + ' ' + SERIES_HEIGHT);
        chart.path.setAttribute('d', path);
        return true;
    }

    /**
     * Build the landing information from measured values the projector supplied.
     * @param {Landing} data Identified first-contact event with optional evidence fields.
     * @param {boolean} metric Whether to show metric units.
     * @returns {Array<[string,string|null]>} Labeled values with explicit omissions.
     */
    function landingValues(data, metric) {
        const approach = data.approach_descent_fpm;
        const touchdown = data.touchdown_fpm;
        return [
            ['touchdown', metric && Number.isFinite(touchdown)
                ? speed(touchdown * METRES_PER_FOOT / 60, true, true) : number(touchdown, 'ft/min')],
            ['descent_rate', metric && Number.isFinite(approach)
                ? speed(approach * METRES_PER_FOOT / 60, true, true) : number(approach, 'ft/min')],
            ['load_factor', number(data.load_factor_g, 'g', 2)],
            ['ias', speed(data.indicated_airspeed_mps, metric)],
            ['ground_speed', speed(data.ground_speed_mps, metric)],
            ['pitch', number(data.pitch_deg, '°', 1)],
            ['bank', number(data.bank_deg, '°', 1)],
            ['runway', [text(data.airport), text(data.runway)].filter(Boolean).join(' · ') || null],
            ['wind', wind(data, metric)],
            ['crosswind', speed(data.crosswind_mps, metric)],
            ['lateral', altitude(data.lateral_deviation_m, metric)],
            ['threshold', altitude(data.threshold_distance_m, metric)],
        ];
    }

    /**
     * Update a compact list of present summary measurements.
     * @param {WidgetView} view Existing summary widget view.
     * @param {Array<[string,string|null]>} values Renderer-owned label keys and measured values.
     * @returns {boolean} Whether any valid measurements are shown.
     */
    function showDetails(view, values) {
        const observed = values.filter(([, value]) => value !== null);
        const key = JSON.stringify([language, observed]);
        if (key === view.detailKey) return observed.length > 0;
        view.detailKey = key;
        const fragment = document.createDocumentFragment();
        for (const [caption, value] of observed) {
            const item = document.createElement('div');
            item.className = 'summary-item';
            const term = document.createElement('dt');
            const measurement = document.createElement('dd');
            term.textContent = label(caption);
            measurement.textContent = value;
            item.append(term, measurement);
            fragment.append(item);
        }
        view.metrics.replaceChildren(fragment);
        view.metrics.hidden = !observed.length;
        return observed.length > 0;
    }

    /**
     * Apply the first landing record without resetting its display age on telemetry refreshes.
     * @param {Snapshot} state Current source snapshot.
     * @returns {void} Tracks only the current session's identified landing.
     */
    function recordLanding(state) {
        const id = text(state.landing?.id);
        const key = id ? JSON.stringify([state.session_id, id]) : null;
        if (key && key !== activeLanding?.key) {
            const age = Math.max(0, Number.isFinite(state.landing.age_seconds) ? state.landing.age_seconds : 0);
            activeLanding = {key, started: performance.now() - age * 1000};
        }
        if (activeLanding && !key && activeLanding.session !== state.session_id) activeLanding = null;
        if (activeLanding) activeLanding.session = state.session_id;
    }

    /**
     * Render only an unexpired identified touchdown in an eligible widget.
     * @param {WidgetView} view Existing landing widget.
     * @param {Landing|null|undefined} data Current landing analysis envelope.
     * @param {boolean} metric Whether to use metric quantities.
     * @returns {{available:boolean,expires:number}} Visible measurements and local fade deadline.
     */
    function landingActive(view, data, metric) {
        if (!data || !activeLanding) return {available: false, expires: Infinity};
        const seconds = bounded(view.layout.settings.duration, LANDING_SECONDS, 1, MAX_LANDING_SECONDS);
        const expires = activeLanding.started + seconds * 1000;
        if (performance.now() >= expires) return {available: false, expires: Infinity};
        const measured = showDetails(view, landingValues(data, metric));
        const traced = drawSeries(view.trace, [data.trace], label('approach_trace'));
        return {available: measured || traced, expires};
    }

    /**
     * Render a completed-flight infographic only when canonical statistics are available.
     * @param {WidgetView} view Retained summary card.
     * @param {Snapshot} state Snapshot containing statistics or unavailable.
     * @param {boolean} metric Whether to show metric values.
     * @returns {boolean} Whether measured summary data or visualizations are available.
     */
    function drawStatistics(view, state, metric) {
        const data = state.statistics;
        if (!data) return false;
        const landing = data.landing ?? state.landing;
        const endpoints = {
            origin: data.origin ?? state.flight?.origin,
            destination: data.destination ?? state.flight?.destination,
        };
        const time = Number.isFinite(data.block_seconds)
            ? ['block_time', duration(data.block_seconds)]
            : ['recorded_time', duration(data.elapsed_seconds)];
        const details = showDetails(view, [
            ['route', routeText(endpoints)],
            ['distance', distance(data.distance_nm, metric)],
            ['airborne', duration(data.airborne_seconds)],
            time,
            ['max_altitude', altitude(data.maximum_altitude_m, metric)],
            ...(landing ? landingValues(landing, metric).filter(([key]) => ['touchdown', 'runway'].includes(key)) : []),
        ]);
        const traced = drawSeries(view.trace, data.altitude_segments ?? [data.altitude_profile], label('altitude_profile'));
        const drawn = projectMap(view.view, mapData({...state, route: data.route ?? state.route}, false), {},
            SERIES_WIDTH, SERIES_HEIGHT);
        view.thumbnail.container.hidden = !drawn;
        if (drawn) view.thumbnail.caption.textContent = label('route');
        return details || traced || drawn;
    }

    /**
     * Display only a validated same-origin raster asset.
     * @param {WidgetView} view Existing image node and its loaded identity.
     * @returns {boolean} Whether a configured image is available.
     */
    function drawImage(view) {
        const asset = view.layout.settings.asset;
        const valid = typeof asset === 'string' && ASSET_DIGEST.test(asset);
        const source = valid ? '/assets/' + asset : undefined;
        if (source !== view.asset) {
            view.asset = source;
            view.assetFailed = false;
            if (source) view.image.src = source;
            else view.image.removeAttribute('src');
        }
        view.image.alt = text(view.layout.settings.label) ?? '';
        view.image.hidden = !source || view.assetFailed;
        return !view.image.hidden;
    }

    /**
     * Update labels and content while keeping the position and identity of each view.
     * @param {Snapshot} state Latest checked version-one snapshot.
     * @returns {void} Adjusts only measurements, SVG paths and necessary visibility targets.
     */
    function drawWidgets(state) {
        let maps;
        let nextExpiry = Infinity;
        for (const view of widgets.values()) {
            if (view.retired) continue;
            const {kind, layout} = view;
            view.missingData = false;
            if (!layout.visible) {
                setVisibility(view, false);
                continue;
            }
            const metric = layout.style.units === 'metric';
            const title = text(layout.settings.label);
            let visible = true;
            if (kind === 'shape' || kind === 'separator') {
                setVisibility(view, visible);
                continue;
            }
            const caption = title ?? label(kind);
            const showCaption = !['text', 'image', 'map'].includes(kind) || (kind === 'map' && title);
            view.label.hidden = !showCaption;
            if (showCaption && view.label.textContent !== caption) view.label.textContent = caption;
            let value = null;
            let valid = false;
            if (kind === 'text') {
                value = typeof layout.settings.text === 'string' ? layout.settings.text : '';
                valid = true;
            } else if (kind === 'image') {
                valid = drawImage(view);
            } else if (kind === 'map') {
                maps ??= mapData(state);
                valid = projectMap(view.view, maps, layout.settings, layout.width, layout.height);
                const legend = view.root.querySelector('.map-legend');
                const [planned, flown] = legend.children;
                planned.hidden = layout.settings.show_planned === false || !maps.planned.length;
                flown.hidden = layout.settings.show_flown === false || !maps.flown.length;
                const plannedLabel = label('planned');
                const flownLabel = label('flown');
                if (planned.textContent !== plannedLabel) planned.textContent = plannedLabel;
                if (flown.textContent !== flownLabel) flown.textContent = flownLabel;
                legend.hidden = planned.hidden && flown.hidden;
                view.view.svg.style.display = valid ? '' : 'none';
            } else if (kind === 'landing') {
                const result = landingActive(view, state.landing, metric);
                valid = result.available;
                visible &&= valid;
                if (visible) nextExpiry = Math.min(nextExpiry, result.expires);
            } else if (kind === 'statistics') {
                valid = drawStatistics(view, state, metric);
                visible &&= valid;
            } else {
                value = valueFor(kind, state, metric);
                valid = value !== null;
            }
            visible &&= valid || !layout.settings.hide_unavailable;
            view.missingData = !valid && !visible;
            view.value.hidden = ['landing', 'statistics'].includes(kind) || (valid && value === null);
            const displayed = value ?? '—';
            const measurement = view.value.firstChild;
            if (measurement.data !== displayed) measurement.data = displayed;
            setVisibility(view, visible);
        }
        if (nextExpiry !== expiry) {
            clearTimeout(expiryTimer);
            expiry = nextExpiry;
            if (Number.isFinite(expiry)) {
                expiryTimer = setTimeout(() => {
                    expiry = Infinity;
                    if (last) drawWidgets(last);
                }, Math.max(1, expiry - performance.now()));
            }
        }
    }

    // Type: number. Units: milliseconds. Scope: the main live OBS page.
    // Consumers: reportRenderer. Rationale: sample actual DOM visibility without measuring every frame.
    const RENDERER_REPORT_INTERVAL_MS = 1500;
    let lastRendererReport = -RENDERER_REPORT_INTERVAL_MS;

    /**
     * Send bounded aggregate evidence from the rendered live DOM.
     * @param {Snapshot|null} state Last snapshot associated with the painted result.
     * @param {string} result Rendered, failed or unavailable outcome.
     * @returns {void} Reports counts only, without telemetry or profile contents.
     */
    function reportRenderer(state, result) {
        if (location.pathname !== '/overlay' || typeof fetch !== 'function') return;
        const now = performance.now();
        if (now - lastRendererReport < RENDERER_REPORT_INTERVAL_MS) return;
        lastRendererReport = now;
        const sequence = state?.diagnostic_sequence ?? 0;
        requestAnimationFrame(() => {
            if (result === 'rendered' && last?.diagnostic_sequence !== sequence) return;
            const counts = {configured: 0, visible: 0, group_hidden: 0, phase_hidden: 0, hidden: 0, missing: 0, geometry: 0};
            if (result === 'rendered') {
                const bounds = canvas.getBoundingClientRect();
                for (const view of widgets.values()) {
                    if (view.retired) continue;
                    counts.configured++;
                    if (!view.layout.visible) counts[view.layout.visibilityReason]++;
                    else if (view.missingData) counts.missing++;
                    else {
                        const geometry = view.root.getBoundingClientRect();
                        const style = getComputedStyle(view.root);
                        const overlaps = geometry.width > 0 && geometry.height > 0 &&
                            geometry.left < bounds.right && geometry.right > bounds.left &&
                            geometry.top < bounds.bottom && geometry.bottom > bounds.top;
                        if (overlaps && style.visibility !== 'hidden' && Number(style.opacity) > 0) counts.visible++;
                        else counts.geometry++;
                    }
                }
            }
            fetch('/api/v1/renderer-status', {
                method: 'POST', mode: 'same-origin', cache: 'no-store',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({result, sequence, ...counts}),
            }).catch(() => {});
        });
    }

    /**
     * Withdraw all drawing when its private/published source becomes inaccessible.
     * @returns {void} Hides the canvas and clears every live display deadline.
     */
    function suspend() {
        canvas.hidden = true;
        indicator.hidden = true;
        if (previewPage) document.title = label('preview_unavailable');
        last = null;
        clearTimeout(expiryTimer);
        expiry = Infinity;
    }

    /**
     * Accept a complete, supported snapshot and apply layout only when it changed.
     * @param {Snapshot|null} state State from local SSE, null when withdrawn.
     * @returns {void} Paints a version-one snapshot or withdraws stale output.
     */
    function receive(state) {
        if (!state || state.version !== 1 || !state.profile || !Array.isArray(state.profile.widgets)
            || !Array.isArray(state.profile.groups)) {
            suspend();
            reportRenderer(state, 'unavailable');
            return;
        }
        last = state;
        const preferred = (text(state.language) ?? navigator.language).split('-')[0];
        language = Object.hasOwn(STRINGS, preferred) ? preferred : 'en';
        document.documentElement.lang = language;
        if (previewPage) {
            const phase = label(state.phase === 'landing' ? 'landing_phase' : state.phase ?? 'unknown');
            const data = state.phase_preview ? 'phase_preview' : state.synthetic ? 'test_flight' : 'live_data';
            const widget = state.widget_id && state.profile.widgets.find(item => item.id === state.widget_id);
            const title = [state.profile.name, widget?.name, label('draft_preview'), label(data), phase]
                .filter(Boolean).join(' · ');
            if (document.title !== title) document.title = title;
        }
        indicator.hidden = !state.synthetic || Boolean(state.phase_preview);
        if (!indicator.hidden && indicator.textContent !== label('test')) indicator.textContent = label('test');
        canvas.hidden = false;
        const key = JSON.stringify([state.profile, state.phase, state.widget_id]);
        if (key !== layoutKey) {
            layoutKey = key;
            applyLayout(state.profile, state.phase, state.widget_id);
        }
        recordLanding(state);
        drawWidgets(state);
        reportRenderer(state, 'rendered');
    }

    /**
     * Select the matching endpoint for master, profile, widget, test or preview.
     * @param {string} path Exact path of this owned Browser Source.
     * @returns {string} Same-origin event endpoint preserving the target and data source.
     */
    function eventPath(path) {
        const composition = path.match(new RegExp('^/(overlay|test)/(profile|widget)/(' + UUID_PATH + ')$'));
        const preview = path.match(/^\/preview\/([A-Za-z0-9_-]+)$/);
        const target = new URLSearchParams();
        if (composition) target.set(composition[2], composition[3]);
        if (preview) target.set('preview', preview[1]);
        if (path === '/test' || composition?.[1] === 'test') target.set('test', '1');
        const query = target.toString();
        return '/api/v1/events' + (query ? '?' + query : '');
    }

    /**
     * Open a read-only event connection and restore on native or refused-stream reconnect.
     * @returns {void} Active EventSource receives complete snapshots.
     */
    function connect() {
        const source = new EventSource(eventPath(location.pathname));
        source.addEventListener('message', event => {
            try {
                receive(JSON.parse(event.data));
            } catch (error) {
                reportRenderer(last, 'failed');
                suspend();
                console.warn('Flight overlay snapshot could not be displayed.', error.name);
            }
        });
        source.addEventListener('error', () => {
            reportRenderer(last, 'unavailable');
            suspend();
            if (source.readyState === EventSource.CLOSED) {
                source.close();
                setTimeout(connect, RECONNECT_MS);
            }
        });
    }

    if (previewPage) window.addEventListener('resize', fitPreview);
    connect();
})();
