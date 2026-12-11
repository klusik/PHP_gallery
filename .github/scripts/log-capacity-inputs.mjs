/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-inputs.mjs
 * Module Type: Capacity Workload Identity
 * Purpose: Bind each registered capacity workload to its immutable effective inputs.
 * Responsibilities:
 *   - Combine runtime, test, schema and qualification input identities
 *   - Keep owner-specific workload inputs independent
 *   - Refuse equivalence when any effective dependency remains unresolved
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {createHash} from 'node:crypto';
import {posix} from 'node:path';
import {logCapacityPolicy} from './log-capacity-policy.mjs';
import {readLiteralPhpCatalog} from './log-capacity-dependencies.mjs';

/** Git identity of one discovered workload input, including its checkout mode.
 * @typedef {{path:string,oid:string|null,mode:string|null,effective_digest?:string}} InputObject
 */
/** Owner inputs as seen from one immutable tree.
 * @typedef {{fingerprint:string|null,policy_fingerprint:string,inputs:InputObject[],unresolved:string[],module_plan:unknown}} OwnerInputs
 */
/** Immutable dependency inventories and content readers for one tree.
 * @typedef {{runtime:Record<string,{paths:Set<string>,unresolvedReasons:string[],modulePlan:unknown}>,test:{pathsByOwner:Record<string,readonly string[]>,unresolvedEdges:readonly {owner:string,from:string,target:string,reason:string}[]},policy:{paths:Set<string>,unresolved:string[]},object:function(string):InputObject,read:function(string):(?string)}} CapacityInputModel
 */

/** Entrypoints for production, authentication and central audit admission of capacity evidence.
 * Type: readonly string[]. Units: Git paths. Scope: both log capacity owners.
 * Consumers: capacityPolicyInputs.
 * Rationale: bind the producer, protected verifier, actual launcher and audit registries.
 */
const QUALIFICATION_ROOTS=Object.freeze([
    '.github/workflows/gallery-workflows.yml',
    '.github/workflows/develop-integration.yml',
    '.github/scripts/develop-log-capacity.mjs',
    'scripts/gallery_workflow_ci.php',
    'scripts/audit.php',
    'scripts/audit_registry.php',
    'scripts/audit_php_registry.php',
]);

/** Digest a deterministic array or object built by the protected resolver.
 * @param {unknown} value Canonical structured input identity.
 * @returns {string} Algorithm-qualified SHA-256 digest.
 */
export function capacityDigest(value) {
    return 'sha256:'+createHash('sha256').update(JSON.stringify(value)).digest('hex');
}

/** Follow static relative imports/includes of the qualification entrypoints.
 * @param {string} path Registered or reached repository-relative entrypoint.
 * @param {string} source Immutable UTF-8 bytes for that entrypoint.
 * @returns {string[]} Relative input paths consumed at that boundary.
 */
function qualificationImports(path,source) {
    const directory=posix.dirname(path);
    if (path.endsWith('.mjs')) {
        return [...source.matchAll(/^\s*(?:import|export)\s+(?:[^;'"\n]*?\s+from\s+)?['"](\.\.?\/[^'"\n]+)['"]/gm)]
            .map(match=>posix.join(directory,match[1]));
    }
    if (path.endsWith('.php')) {
        return [...source.matchAll(/\b(?:require|include)(?:_once)?\s+__DIR__\s*\.\s*['"](\/[^'"\n]+)['"]/g)]
            .map(match=>posix.join(directory,match[1]));
    }
    return [];
}

/** Inventory actual launcher, qualification policy and data-driven schema inputs.
 * @param {function(string):(?string)} read Read a regular source blob from this tree.
 * @param {string[]} paths Complete tracked path inventory of this tree.
 * @returns {{paths:Set<string>,unresolved:string[]}} Effective common workload paths and missing inputs.
 */
export function capacityPolicyInputs(read,paths) {
    const queue=[...QUALIFICATION_ROOTS];
    const visited=new Set();
    const unresolved=[];
    for (const path of queue) {
        if (visited.has(path)) continue;
        visited.add(path);
        const source=read(path);
        if (source===null) {
            unresolved.push('Missing qualification input '+path);
            continue;
        }
        queue.push(...qualificationImports(path,source));
    }
    for (const path of paths) {
        // The disposable fixture migrates the whole database through the application migration runner.
        if (/^database\/migrations\/[^/]+\.(?:php|sql)$/.test(path)
            || /^database\/(?:[^/]+\/)*[^/]+\.sql$/.test(path)
            || posix.basename(path)==='.gitattributes') visited.add(path);
    }
    return {paths:visited,unresolved};
}

/** Prove the source boundary of the independent portable WinApp qualification.
 * @param {function(string):(?string)} read Immutable source reader.
 * @returns {string|null} Separately exercised source root outside the disposable capacity application, or null.
 */
export function independentPortableRoot(read) {
    const audit=read('scripts/audit.php') ?? '';
    const registry=read('scripts/audit_registry.php') ?? '';
    const fixture=read('tests/support/gallery_workflow_fixture.php') ?? '';
    const winApp=audit.slice(audit.indexOf('function audit_run_winapp('));
    const directory=/\$testDirectory\s*=\s*\$root\s*\.\s*'\/([A-Za-z0-9_-]+)\/tests'\s*;/.exec(winApp)?.[1];
    const copy=fixture.slice(fixture.indexOf('private function copyApplication('));
    const roots=/foreach\s*\(\s*\[((?:\s*'[A-Za-z0-9_-]+'\s*,?)+)\]\s+as\s+\$subdirectory\)/.exec(copy)?.[1];
    if (!directory || !roots || !/'portable'\s*=>\s*\[[^\]]*'winapp'\s*,?\s*\]/s.test(registry)
        || roots.includes("'"+directory+"'")) return null;
    return directory;
}

/** Get the argument at a literal PHP call site, balancing nested calls and strings.
 * @param {string} source Source following the call's opening parenthesis.
 * @param {number} position Zero-based argument index.
 * @returns {string|null} Argument text, or null when the operand cannot be isolated.
 */
function phpCallArgument(source,position) {
    let depth=0,quote='',start=0,current=0;
    for (let index=0;index<source.length;index++) {
        const char=source[index];
        if (quote) {
            if (char==='\\') index++;
            else if (char===quote) quote='';
        } else if (char==="'" || char==='"') quote=char;
        else if ('([{'.includes(char)) depth++;
        else if (depth===0 && (char===',' || char===')')) {
            if (current===position) return source.slice(start,index).trim();
            if (char===')') return null;
            current++;
            start=index+1;
        } else if (')]}'.includes(char)) depth--;
    }
    return null;
}

/** Prove that a computed catalog-key operand is supplied only by literal keys.
 * @param {string} source PHP source with a dynamic lookup.
 * @param {number} offset Start offset of the lookup.
 * @param {string} variable Local variable name excluding the PHP dollar prefix.
 * @param {string[]} sources Complete authenticated PHP sources on the owner boundary.
 * @returns {boolean} True for local literal assignments or a literal-only wrapper parameter.
 */
function catalogVariableIsLiteral(source,offset,variable,sources) {
    const declarations=[...source.slice(0,offset).matchAll(/\bfunction\s+([A-Za-z_]\w*)\s*\(([^()]*)\)/g)];
    const owner=declarations.at(-1);
    if (!owner) return false;
    const prefix=source.slice(owner.index,offset);
    const variablePattern=new RegExp('\\$'+variable+'\\s*=(?![=>])\\s*([^;]+);','g');
    const assignments=[...prefix.matchAll(variablePattern)];
    const literal=/^(['"])[A-Za-z0-9_.-]+\1(?:\s*\.\s*\$[A-Za-z_]\w*)?$/;
    const alternatives=/^[^?]+\?\s*(['"])[A-Za-z0-9_.-]+\1\s*:\s*(['"])[A-Za-z0-9_.-]+\2$/;
    if (assignments.length) {
        return assignments.every(match=>literal.test(match[1].trim())
            || alternatives.test(match[1].trim()));
    }
    const position=owner[2].split(',').findIndex(param=>new RegExp('\\$'+variable+'\\b').test(param));
    if (position<0) return false;
    let observed=false;
    for (const candidate of sources) {
        const invocations=new RegExp('\\b'+owner[1]+'\\s*\\(','g');
        for (const match of candidate.matchAll(invocations)) {
            if (/\bfunction\s*$/.test(candidate.slice(Math.max(0,match.index-'function '.length),match.index))) continue;
            observed=true;
            const argument=phpCallArgument(candidate.slice(match.index+match[0].length),position);
            if (!argument || (!literal.test(argument) && !alternatives.test(argument))) return false;
        }
    }
    return observed;
}

/** Collect literal catalog lookup keys and prefixes over an owner's effective source closure.
 * @param {string[]} sources Complete selected non-catalog PHP sources.
 * @returns {Set<string>|null} Proven literal references, or null for a dynamic lookup without a literal proof.
 */
function capacityCatalogKeys(sources) {
    const keys=new Set();
    for (const source of sources) {
        for (const match of source.matchAll(/(['"])([A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)+\.?)\1/g)) keys.add(match[2]);
        for (const match of source.matchAll(/(['"])([A-Za-z0-9_.-]+)\1\s*\.\s*\$[A-Za-z_]\w*/g)) {
            keys.add(match[2]+'*');
        }
        for (const match of source.matchAll(/(?<!function )\bt\s*\(\s*(?!\s)([^'")])/g)) {
            const operand=/^\$([A-Za-z_]\w*)\s*,/.exec(source.slice(match.index+match[0].length-1));
            if (!operand || !catalogVariableIsLiteral(source,match.index,operand[1],sources)) return null;
        }
    }
    return keys;
}

/** Project inert translation data onto the keys used by effective owner code.
 * @param {string|null} source Immutable translation catalog source.
 * @param {Set<string>|null} keys Authenticated literal references or unknown lookup scope.
 * @param {boolean} php Whether the catalog uses the PHP literal envelope.
 * @returns {string|null} Effective catalog digest, or null to bind all original bytes.
 */
function capacityCatalogDigest(source,keys,php) {
    if (!source || !keys) return null;
    let catalog;
    try { catalog=php ? readLiteralPhpCatalog(source) : JSON.parse(source); } catch { return null; }
    if (!catalog || Array.isArray(catalog) || typeof catalog!=='object'
        || Object.values(catalog).some(value=>typeof value!=='string')) return null;
    const prefixes=[...keys].filter(key=>key.endsWith('*')).map(key=>key.slice(0,-1));
    const observed=Object.keys(catalog).sort().filter(key=>{
        if (keys.has(key)) return true;
        return prefixes.some(prefix=>key.startsWith(prefix));
    });
    return capacityDigest(observed.map(key=>[key,catalog[key]]));
}

/** Construct independent fingerprints from resolved Git, workload and environment inputs.
 * @param {CapacityInputModel} model Immutable runtime, test and policy graphs with their Git object readers.
 * @returns {Record<string,OwnerInputs>} Per-owner canonical inputs and fail-closed equivalence identities.
 */
export function ownerCapacityInputs(model) {
    const {runtime,test,policy,object,read}=model;
    const {owners,engines,workload}=logCapacityPolicy();
    const policy_fingerprint=capacityDigest([...policy.paths].sort().map(object));
    return Object.fromEntries(owners.map(owner=>{
        const key='capacity:'+owner;
        const paths=new Set([...runtime[owner].paths,...(test.pathsByOwner[key] ?? []),...policy.paths]);
        const inputs=[...paths].sort().map(object);
        const catalogs=inputs.filter(input=>/^app\/lang\/[A-Za-z0-9_-]+\.(?:json|php)$/.test(input.path));
        if (catalogs.length) {
            const sources=[...paths].filter(path=>path.endsWith('.php') && !path.startsWith('app/lang/'))
                .map(read).filter(Boolean);
            const keys=capacityCatalogKeys(sources);
            for (const catalog of catalogs) {
                const digest=capacityCatalogDigest(read(catalog.path),keys,catalog.path.endsWith('.php'));
                if (digest) catalog.effective_digest=digest;
            }
        }
        const unresolved=[...policy.unresolved,...runtime[owner].unresolvedReasons,
            ...test.unresolvedEdges.filter(edge=>edge.owner===key)
                .map(edge=>edge.from+': '+edge.target+' ('+edge.reason+')'),
            ...inputs.filter(input=>!input.oid || !['100644','100755'].includes(input.mode))
                .map(input=>'Missing or nonregular workload input '+input.path),
        ];
        if (!test.pathsByOwner[key]?.length) unresolved.push('Missing registered capacity workload '+owner);
        const module_plan=runtime[owner].modulePlan;
        const effective=inputs.map(input=>[input.path,input.mode,input.effective_digest ?? input.oid]);
        const fingerprint=unresolved.length ? null : capacityDigest({owner,workload,engines,inputs:effective,module_plan});
        return [owner,{fingerprint,policy_fingerprint,inputs,unresolved:[...new Set(unresolved)].sort(),module_plan}];
    }));
}
