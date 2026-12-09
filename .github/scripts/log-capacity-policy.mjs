/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-policy.mjs
 * Module Type: Protected Capacity Evidence Policy
 * Purpose: Select and validate independent archive/export capacity evidence.
 * Responsibilities:
 *   - Conservatively map immutable Git paths to required capacity owners
 *   - Require exact-source PASS evidence across every supported database engine
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/** Capacity owners with independent verification paths.
 * Type: string array. Units: audit owner names. Scope: log capacity qualification.
 * Consumers: path impact selection and required matrix verification.
 * Rationale: qualify only the affected owner when isolation is established.
 */
const OWNERS = Object.freeze(['archive', 'export']);
/** Database versions required for every applicable capacity owner.
 * Type: string array. Units: engine image identifiers. Scope: capacity qualification matrix.
 * Consumers: workflow evidence validation.
 * Rationale: retain both supported MariaDB versions and MySQL compatibility coverage.
 */
const ENGINES = Object.freeze(['mariadb:10.11', 'mariadb:11.4', 'mysql:8.4']);
/** Accept full Git object identifiers for the normalized evidence.
 * Type: RegExp. Units: lowercase hexadecimal digits. Scope: capacity run source, base and workflow.
 * Consumers: verifyCapacityReports.
 * Rationale: require immutable identities for every verified result.
 */
const SHA_PATTERN = /^[a-f0-9]{40}$/;
/** Evidence fields produced by the protected artifact verifier.
 * Type: string array. Units: JSON keys. Scope: one owner and database result.
 * Consumers: verifyCapacityReports.
 * Rationale: require each result to declare its full identity, workload and outcome.
 */
const REPORT_KEYS = Object.freeze([
    'owner', 'engine', 'source_sha', 'base_sha', 'workflow_run',
    'workflow_sha', 'workload', 'status',
]);

/** Recognize paths whose change cannot alter server-side capacity behavior.
 * @param {string} path Normalized repository-relative Git path.
 * @returns {boolean} True only for deliberately enumerated documentation, translations, or static assets.
 */
function isExplicitlyUnrelated(path) {
    if (/^(?:docs\/|doc\/).+\.(?:md|pdf|png|svg|tex|txt)$/i.test(path)
        || /^(?:README|ARCHITECTURE|CODEMAP|DATABASE|TESTING|PATCH_NOTES)(?:\.(?:md|txt))?$/i.test(path)
        || /\.(?:md|mdx|tex|rst|adoc)$/i.test(path)) {
        return true;
    }
    if (/^app\/lang\/[A-Za-z0-9_-]+\.(?:json|php)$/i.test(path)) {
        return true;
    }
    return /^public\/assets\/.+\.(?:css|js|mjs|svg|png|jpe?g|gif|webp|avif|ico|woff2?|ttf|otf)$/i.test(path);
}

/** Normalize Git path inputs without permitting traversal or treating missing names as safe.
 * @param {string|object} item Immutable changed-path string or name-status record with oldPath/newPath.
 * @returns {{paths:string[],invalid:boolean}} Canonical candidate paths and malformed-input flag.
 */
function changedPathNames(item) {
    const values=[];
    if (typeof item==='string') {
        values.push(item);
    } else if (item && typeof item==='object' && !Array.isArray(item)) {
        const status=item.status;
        if (typeof status!=='string' || !/^(?:A|C\d*|D|M|R\d*)$/.test(status)) {
            return {paths:[],invalid:true};
        }
        if (status.startsWith('R') || status.startsWith('C')) {
            if (typeof item.oldPath!=='string' || typeof item.newPath!=='string') {
                return {paths:[],invalid:true};
            }
            values.push(item.oldPath,item.newPath);
        } else {
            const name=status==='A' ? item.newPath ?? item.path
                : status==='D' ? item.oldPath ?? item.path
                : item.newPath ?? item.path ?? item.oldPath;
            if (typeof name!=='string') return {paths:[],invalid:true};
            values.push(name);
            // If adapters provide both sides for an ordinary modification, include both.
            if (typeof item.oldPath==='string') values.push(item.oldPath);
            if (typeof item.newPath==='string') values.push(item.newPath);
        }
    } else {
        return {paths:[],invalid:true};
    }

    const paths=[];
    let invalid=false;
    for (const raw of values) {
        if (raw==='/dev/null') continue;
        if (raw==='' || raw.startsWith('/') || raw.includes('\\')
            || raw.split('/').some(part=>part==='' || part==='.' || part==='..')) {
            invalid=true;
            continue;
        }
        paths.push(raw);
    }
    if (paths.length===0 && !invalid) invalid=true;
    return {paths:[...new Set(paths)],invalid};
}

/** Derive capacity owners from immutable source paths and trusted dependency metadata.
 * Unknown, policy, test, migration and shared-runtime changes require both owners. Only
 * explicit docs, translation catalogs and static public assets may select no owner.
 *
 * @param {Array<string|{status:string,oldPath?:string,newPath?:string,path?:string}>} changedPaths Git diff paths, retaining both sides of renames/copies.
 * @param {Map<string,string[]>} runtimeImpact Per-path obligations from authenticated runtime plans, empty by default.
 * @returns {{owners:string[],classification:'unrelated'|'classified'|'unknown',paths:string[],unknownPaths:string[]}} Deterministic owner selection.
 */
export function deriveRequiredCapacityOwners(changedPaths, runtimeImpact=new Map()) {
    const owners=new Set();
    const paths=[];
    const unknownPaths=[];
    if (!Array.isArray(changedPaths) || changedPaths.length===0) {
        owners.add('archive'); owners.add('export'); unknownPaths.push('<missing-changed-path-evidence>');
    } else {
        for (const item of changedPaths) {
            const normalized=changedPathNames(item);
            paths.push(...normalized.paths);
            if (normalized.invalid) {
                owners.add('archive'); owners.add('export');
                unknownPaths.push('<malformed-changed-path>');
            }
            for (const path of normalized.paths) {
                if (isExplicitlyUnrelated(path)) continue;
                if (/^(?:tests\/|database\/migrations\/|migrations\/|\.github\/|scripts\/)/.test(path)
                    || /^(?:app\/runtime\/|app\/core-manifest\.json$|app\/(?:bootstrap(?:\/|\.)|services\.php$|models\.php$|policy_constants\.php$))/.test(path)) {
                    owners.add('archive'); owners.add('export');
                    continue;
                }
                if (/^app\/(?:services|models)\/admin_log_archive_[^/]*\.php$/.test(path)
                    || /^app\/views\/admin_log_archive_[^/]*\.php$/.test(path)) {
                    owners.add('archive');
                    continue;
                }
                if (/^app\/(?:services|models)\/admin_log_export_[^/]*\.php$/.test(path)
                    || /^app\/views\/admin_log_export_[^/]*\.php$/.test(path)
                    || /^app\/(?:services|models)\/admin_log_exports\.php$/.test(path)) {
                    owners.add('export');
                    continue;
                }
                if (/^app\/(?:controllers\/admin_logs\.php|views\/admin_logs\.php|models\/admin_logs\.php|services\/admin_log_archives\.php|models\/admin_log_archives\.php)$/.test(path)) {
                    owners.add('archive'); owners.add('export');
                    continue;
                }
                const resolved=runtimeImpact instanceof Map ? runtimeImpact.get(path) : undefined;
                if (Array.isArray(resolved) && resolved.every(owner=>OWNERS.includes(owner))) {
                    for (const owner of resolved) owners.add(owner);
                    continue;
                }
                // Generic application/runtime, package, configuration and unresolved paths fail closed.
                owners.add('archive'); owners.add('export');
                unknownPaths.push(path);
            }
        }
    }

    if (!(runtimeImpact instanceof Map)) {
        owners.add('archive'); owners.add('export');
        unknownPaths.push('<malformed-runtime-impact-evidence>');
    }
    const ordered=OWNERS.filter(owner=>owners.has(owner));
    return {
        owners:ordered,
        classification:unknownPaths.length>0 ? 'unknown' : ordered.length===0 ? 'unrelated' : 'classified',
        paths:[...new Set(paths)].sort(),
        unknownPaths:[...new Set(unknownPaths)].sort(),
    };
}

/** Validate normalized independent capacity reports against their authenticated source/run identity.
 * Provider check/artifact provenance is intentionally verified by the protected workflow before
 * these normalized values reach this pure policy function.
 *
 * @param {{changedPaths:Array<string|object>,runtimeImpact?:Map<string,string[]>,reports:object[],sourceSha:string,baseSha:string,workflowRun:number,workflowSha:string}} evidence Caller-verified source/run identity and normalized per-owner/per-engine reports.
 * @returns {{status:'not_applicable'|'verified'|'incomplete'|'failed'|'identity_mismatch'|'invalid'|'malformed',ok:boolean,requiredOwners:string[],missing:string[],invalid:string[]}} Distinct evidence disposition.
 */
export function verifyCapacityReports(evidence) {
    const empty={requiredOwners:[],missing:[],invalid:[]};
    if (!evidence || typeof evidence!=='object' || Array.isArray(evidence)) {
        return {status:'malformed',ok:false,...empty,invalid:['evidence']};
    }
    const selection=deriveRequiredCapacityOwners(evidence.changedPaths,evidence.runtimeImpact);
    const requiredOwners=selection.owners;
    if (requiredOwners.length===0) {
        return Array.isArray(evidence.reports) && evidence.reports.length===0
            ? {status:'not_applicable',ok:true,requiredOwners,missing:[],invalid:[]}
            : {status:'invalid',ok:false,requiredOwners,missing:[],invalid:['unexpected-reports-for-unrelated-change']};
    }
    const identityValid=typeof evidence.sourceSha==='string' && SHA_PATTERN.test(evidence.sourceSha)
        && typeof evidence.baseSha==='string' && SHA_PATTERN.test(evidence.baseSha)
        && Number.isSafeInteger(evidence.workflowRun) && evidence.workflowRun>0
        && typeof evidence.workflowSha==='string' && SHA_PATTERN.test(evidence.workflowSha);
    if (!identityValid || !Array.isArray(evidence.reports)) {
        return {status:'malformed',ok:false,requiredOwners,missing:[],invalid:['identity-or-reports']};
    }

    const expected=new Set(requiredOwners.flatMap(owner=>ENGINES.map(engine=>`${owner}|${engine}`)));
    const observed=new Set();
    const missing=[];
    const invalid=[];
    let failed=false;
    let identityMismatch=false;
    for (const [index,report] of evidence.reports.entries()) {
        if (!report || typeof report!=='object' || Array.isArray(report)
            || Object.keys(report).sort().join('|')!==[...REPORT_KEYS].sort().join('|')) {
            invalid.push(`report-${index}-shape`);
            continue;
        }
        const key=`${report.owner}|${report.engine}`;
        if (!expected.has(key)) {
            invalid.push(`report-${index}-unexpected-owner-engine`);
            continue;
        }
        if (observed.has(key)) {
            invalid.push(`report-${index}-duplicate`);
            continue;
        }
        observed.add(key);
        if (report.source_sha!==evidence.sourceSha || report.base_sha!==evidence.baseSha
            || report.workflow_run!==evidence.workflowRun || report.workflow_sha!==evidence.workflowSha) {
            identityMismatch=true;
        }
        if (report.workload!==200000) invalid.push(`report-${index}-workload`);
        if (report.status==='FAIL') failed=true;
        else if (report.status!=='PASS') invalid.push(`report-${index}-status`);
    }
    for (const key of expected) if (!observed.has(key)) missing.push(key);
    if (failed) return {status:'failed',ok:false,requiredOwners,missing,invalid};
    if (identityMismatch) return {status:'identity_mismatch',ok:false,requiredOwners,missing,invalid};
    if (invalid.length>0) return {status:'invalid',ok:false,requiredOwners,missing,invalid};
    if (missing.length>0) return {status:'incomplete',ok:false,requiredOwners,missing,invalid};
    return {status:'verified',ok:true,requiredOwners,missing:[],invalid:[]};
}

/** Export the fixed capacity matrix for the protected workflow and fixtures.
 * @returns {{owners:readonly string[],engines:readonly string[],workload:number}} Immutable policy constants.
 */
export function logCapacityPolicy() {
    return {owners:OWNERS,engines:ENGINES,workload:200000};
}
