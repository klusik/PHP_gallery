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
import {capacityAuditProjection} from './log-capacity-audit-inputs.mjs';
import {trustedTranslationCatalogInputs} from './log-capacity-catalog-inputs.mjs';
import {capacityWorkflowImports,capacityWorkflowProjection} from './log-capacity-workflow-inputs.mjs';
import {phpStaticEdges} from './log-capacity-test-dependencies.mjs';

/** Git identity of one discovered workload input, including its checkout mode.
 * @typedef {{path:string,oid:string|null,mode:string|null,effective_digest?:string,proof?:{state:'projected'|'full_source',chain:string[],details:string[],catalog_cost?:object}}} InputObject
 */
/** Owner inputs as seen from one immutable tree.
 * @typedef {{fingerprint:string|null,policy_fingerprint:string,inputs:InputObject[],unresolved:string[],policy_unresolved:string[],module_plan:unknown}} OwnerInputs
 */
/** Effective identity, resolved imports and proof for one shared qualification input.
 * @typedef {{identity:unknown,imports:string[],evidence:string[]}} PolicyProjection
 */
/** Proven inputs reached by one owner's authorization, execution and verification contract.
 * @typedef {{paths:Set<string>,unresolved:string[],projections:Map<string,PolicyProjection>,fallbacks:Map<string,string>,chains:Map<string,string[]>}} CapacityPolicyInputs
 */
/** Immutable dependency inventories and content readers for one tree.
 * @typedef {{runtime:ReturnType<import('./log-capacity-dependencies.mjs').runtimeOwnerInventory>,test:ReturnType<import('./log-capacity-test-dependencies.mjs').analyzeRegisteredTestGraph>,object:function(string):InputObject,read:function(string):(?string),paths:string[]}} CapacityInputModel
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
 * @returns {{targets:string[],unresolved:string[]}} Relative input paths and unproved computed imports.
 */
function qualificationImports(path,source) {
    const directory=posix.dirname(path);
    if (path.endsWith('.mjs')) {
        const targets=[...source.matchAll(/^\s*(?:import|export)\s+(?:[^;'"\n]*?\s+from\s+)?['"](\.\.?\/[^'"\n]+)['"]/gm)]
            .map(match=>posix.join(directory,match[1]));
        const unresolved=[];
        for (const match of source.matchAll(/\b(?:import|require)\s*\(\s*/g)) {
            const operand=/^(['"])([A-Za-z0-9_./:-]+)\1\s*\)/.exec(source.slice(match.index+match[0].length));
            if (!operand) unresolved.push('Computed qualification import requires review in '+path);
            else if (operand[2].startsWith('./') || operand[2].startsWith('../')) {
                targets.push(posix.join(directory,operand[2]));
            }
        }
        return {targets,unresolved};
    }
    if (path.endsWith('.php')) {
        const {targets,unresolved}=phpStaticEdges(source,path);
        return {targets:[...targets],unresolved:unresolved.map(edge=>
            path+': qualification include '+edge.expression+' ('+edge.reason+').')};
    }
    return {targets:[],unresolved:[]};
}

/** Inventory actual launcher, qualification policy and data-driven schema inputs per owner.
 * @param {function(string):(?string)} read Read a regular source blob from this tree.
 * @param {string[]} paths Complete tracked path inventory of this tree.
 * @param {'archive'|'export'} owner Owner selected for workflow admission.
 * @returns {CapacityPolicyInputs} Effective qualification input paths, projections and unresolved edges.
 */
export function capacityPolicyInputs(read,paths,owner) {
    const queue=[...QUALIFICATION_ROOTS];
    const visited=new Set();
    const unresolved=[];
    const fallbacks=new Map();
    const chains=new Map(queue.map(path=>[path,[path]]));
    let projections=new Map();
    try { projections=capacityAuditProjection(read,owner); }
    catch (error) {
        for (const path of queue.filter(path=>path.startsWith('scripts/audit'))) {
            fallbacks.set(path,String(error?.message ?? error));
        }
    }
    for (const path of queue) {
        if (visited.has(path)) continue;
        visited.add(path);
        const source=read(path);
        if (source===null) {
            unresolved.push('Missing qualification input '+path);
            continue;
        }
        if (path.startsWith('.github/workflows/')) {
            try {
                const identity=capacityWorkflowProjection(path,source);
                const imports=capacityWorkflowImports(path,source,input=>read(input)!==null);
                projections.set(path,{identity,imports,
                    evidence:['trusted structural capacity workflow projection']});
            } catch (error) {
                fallbacks.set(path,String(error?.message ?? error));
                if (/\b(?:uses|run)\s*:/m.test(source)) {
                    unresolved.push(path+': qualification workflow imports could not be proved.');
                }
            }
        }
        const projectedImports=projections.get(path)?.imports;
        const imports=projectedImports ? {targets:projectedImports,unresolved:[]} : qualificationImports(path,source);
        unresolved.push(...imports.unresolved);
        for (const target of imports.targets) {
            if (!chains.has(target)) chains.set(target,[...chains.get(path),target]);
            queue.push(target);
        }
    }
    for (const path of paths) {
        // The disposable fixture migrates the whole database through the application migration runner.
        if (/^database\/migrations\/[^/]+\.(?:php|sql)$/.test(path)
            || /^database\/(?:[^/]+\/)*[^/]+\.sql$/.test(path)
            || posix.basename(path)==='.gitattributes') {
            visited.add(path);
            chains.set(path,['database fixture or checkout materialization',path]);
        }
    }
    return {paths:visited,unresolved,projections,fallbacks,chains};
}

/** Project ignore rules beyond the checkout roots consumed by capacity execution.
 * Root-anchored rules with literal path segments cannot match within another
 * top-level tree. Keep every other rule and its order, including negations.
 * @param {string} source Immutable root .gitignore contents.
 * @param {Set<string>} roots Top-level roots of the copied application and effective inputs.
 * @returns {string[]} Ordered source-affecting Git ignore rules.
 */
function qualificationIgnoreRules(source,roots) {
    return source.split(/\r?\n/).filter(line=>{
        if (line==='' || line.startsWith('#')) return false;
        const path=/^!?\/([A-Za-z0-9._-]+(?:\/[A-Za-z0-9._-]+)*)(?:\/\*|\/)?$/.exec(line)?.[1];
        if (!path || path.split('/').some(part=>part==='.' || part==='..')) return true;
        return roots.has(path.split('/')[0]);
    });
}

/** Bind ignore rules which could affect checkout-dependent workload inputs.
 * @param {function(string):(?string)} read Immutable text reader for one tree.
 * @param {Set<string>} paths Workload inputs reached from the actual fixture and policy.
 * @returns {PolicyProjection|null} The protected ignore rule projection or null when the copy boundary is unresolved.
 */
function capacityIgnoreProjection(read,paths) {
    const source=read('.gitignore') ?? '';
    const fixture=read('tests/support/gallery_workflow_fixture.php');
    if (!fixture) return null;
    // The disposable capacity runner copies whole source directories and seeds its data elsewhere.
    const copy=fixture.slice(fixture.indexOf('private function copyApplication('));
    const roots=/foreach\s*\(\s*\[((?:\s*'[A-Za-z0-9_-]+'\s*,?)+)\]\s+as\s+\$subdirectory\)/.exec(copy)?.[1];
    if (!roots) return null;
    const consumed=new Set([...paths].map(path=>path.split('/')[0]));
    for (const match of roots.matchAll(/'([A-Za-z0-9_-]+)'/g)) consumed.add(match[1]);
    return {identity:qualificationIgnoreRules(source,consumed),imports:[],evidence:[
        'tracked checkout paths and disposable source-copy roots are bound separately',
        'root-anchored patterns outside every workload input root cannot change those files',
    ]};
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

/** Retain a deterministic explanation for the immutable runtime path.
 * @param {string} path Runtime source path to explain.
 * @param {Map<string,string>} origins First proven predecessor for each source path.
 * @returns {string[]} Ordered source chain ending at the input, bounded by distinct paths.
 */
function runtimeInputChain(path,origins) {
    const chain=[path],seen=new Set(chain);
    for (let source=origins.get(path);source && !seen.has(source);source=origins.get(source)) {
        chain.push(source);
        seen.add(source);
    }
    return chain.reverse();
}

/** Construct independent fingerprints from resolved Git, workload and environment inputs.
 * @param {CapacityInputModel} model Immutable runtime, test and policy graphs with their Git object readers.
 * @returns {Record<string,OwnerInputs>} Per-owner canonical inputs and fail-closed equivalence identities.
 */
export function ownerCapacityInputs(model) {
    const {runtime,test,object,read,paths:trackedPaths}=model;
    const {owners,engines,workload}=logCapacityPolicy();
    return Object.fromEntries(owners.map(owner=>{
        const key='capacity:'+owner;
        const policy=capacityPolicyInputs(read,trackedPaths,owner);
        const runtimeUnresolved=runtime[owner].unresolvedReasons;
        const workloadPaths=new Set(test.pathsByOwner[key] ?? []);
        const origins=new Map();
        const observations=new Map();
        for (const edge of runtime[owner].modulePlan?.sourceEdges ?? []) {
            if (edge.from!==edge.to && !origins.has(edge.to)) origins.set(edge.to,edge.from);
        }
        for (const module of runtime[owner].modulePlan?.modules ?? []) {
            for (const path of module.files) if (!origins.has(path)) origins.set(path,'module:'+module.name);
        }
        for (const entry of [...(runtime[owner].analysisEvidence ?? []),...(runtime[owner].callbackEvidence ?? [])]) {
            const details=observations.get(entry.path) ?? [];
            observations.set(entry.path,[...new Set([...details,...entry.evidence])]);
        }
        const paths=new Set([...runtime[owner].paths,...workloadPaths,...policy.paths]);
        const ignoreProjection=capacityIgnoreProjection(read,paths);
        if (ignoreProjection || trackedPaths.includes('.gitignore')) {
            policy.paths.add('.gitignore');
            policy.chains.set('.gitignore',['immutable checkout and disposable fixture','.gitignore']);
            if (ignoreProjection) policy.projections.set('.gitignore',ignoreProjection);
            else policy.fallbacks.set('.gitignore','Unproved disposable source copy boundary.');
            paths.add('.gitignore');
        }
        const inputs=[...paths].sort().map(path=>{
            const input=object(path);
            const policyProof=policy.projections.get(path);
            const runtimeProof=runtime[owner].projections?.get(path);
            const root=test.rootsByOwner[key]?.[0];
            const chain=policy.chains.get(path) ?? [key,
                ...(workloadPaths.has(path) && root!==path && root ? [root] : []),
                ...runtimeInputChain(path,origins)];
            if (path==='app/runtime/modules.php' && runtime[owner].canonicalPlan && !runtimeUnresolved.length
                && !workloadPaths.has(path) && !policy.paths.has(path)) {
                return {...input,effective_digest:capacityDigest({
                    routes:runtime[owner].routeKeys,plan:runtime[owner].modulePlan,
                }),proof:{state:'projected',chain,details:[
                    'valid composed runtime plan projected to the owner module order and reachable source edges',
                    'global route keys and generated plan validity remain binding',
                ]}};
            }
            if (policyProof && !workloadPaths.has(path) && !runtime[owner].paths.has(path)) {
                return {...input,effective_digest:capacityDigest(policyProof.identity),
                    proof:{state:'projected',chain,details:policyProof.evidence}};
            }
            if (runtimeProof && path.startsWith('app/') && !policy.paths.has(path) && !runtimeUnresolved.length) {
                return {...input,effective_digest:capacityDigest(runtimeProof.identity),
                    proof:{state:'projected',chain,details:[...runtimeProof.evidence,...(observations.get(path) ?? [])]}};
            }
            const fallback=policy.fallbacks.get(path);
            const runtimeBound=runtimeProof || /^app\/lang\/[A-Za-z0-9_-]+\.(?:json|php)$/.test(path);
            const details=fallback ? [fallback] : runtimeBound && runtimeUnresolved.length
                ? ['Runtime reachability is unresolved.',runtimeUnresolved[0]] : [];
            return {...input,proof:{state:'full_source',chain,details:[...details,...(observations.get(path) ?? [])]}};
        });
        const catalogs=inputs.filter(input=>/^app\/lang\/[A-Za-z0-9_-]+\.(?:json|php)$/.test(input.path));
        const catalogUnresolved=[];
        if (catalogs.length && !runtimeUnresolved.length) {
            const sources=new Map();
            for (const path of paths) {
                if (!path.endsWith('.php') || path.startsWith('app/lang/')) continue;
                const projection=path.startsWith('app/') && runtime[owner].projections?.get(path);
                sources.set(path,projection
                    ? {...projection,source_kind:projection.source===projection.identity ? 'full_source' : 'projected'}
                    : {source:read(path),evidence:[],source_kind:'full_source'});
            }
            const catalogProof=trustedTranslationCatalogInputs({sources,
                catalogPaths:catalogs.map(input=>input.path),read});
            catalogUnresolved.push(...catalogProof.unresolved);
            for (const catalog of catalogs) {
                const proof=catalogProof.byPath[catalog.path];
                if (!proof || !catalog.oid) continue;
                catalog.effective_digest=proof.effective_digest;
                catalog.proof={state:'projected',chain:[key,'app/services/translations.php',catalog.path],
                    details:[proof.reason],catalog_cost:proof.cost};
            }
        }
        const unresolved=[...policy.unresolved,...runtime[owner].unresolvedReasons,
            ...catalogUnresolved,
            ...test.unresolvedEdges.filter(edge=>edge.owner===key)
                .map(edge=>edge.from+': '+edge.target+' ('+edge.reason+')'),
            ...inputs.filter(input=>!(input.path==='.gitignore' && input.effective_digest && input.oid===null)
                && (!input.oid || !['100644','100755'].includes(input.mode)))
                .map(input=>'Missing or nonregular workload input '+input.path),
        ];
        if (!test.pathsByOwner[key]?.length) unresolved.push('Missing registered capacity workload '+owner);
        const module_plan=runtime[owner].modulePlan;
        const effective=inputs.map(input=>[input.path,
            input.path==='.gitignore' && input.effective_digest ? 'ignore-rules' : input.mode,
            input.effective_digest ?? input.oid]);
        const policy_fingerprint=capacityDigest(effective.filter(([path])=>policy.paths.has(path)));
        const fingerprint=unresolved.length ? null : capacityDigest({owner,workload,engines,inputs:effective,module_plan});
        return [owner,{fingerprint,policy_fingerprint,inputs,unresolved:[...new Set(unresolved)].sort(),
            policy_unresolved:[...new Set(policy.unresolved)].sort(),module_plan}];
    }));
}
