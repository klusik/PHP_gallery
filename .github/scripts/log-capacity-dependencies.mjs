/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-dependencies.mjs
 * Module Type: Protected Capacity Dependency Policy
 * Purpose: Derive archive/export obligations from reviewed runtime-plan closures.
 * Responsibilities:
 *   - Parse the generated PHP literal plan without executing PHP
 *   - Compare old and new archive/admin-log dependency closures conservatively
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

import {phpStaticEdges} from './log-capacity-test-dependencies.mjs';
import {createCapacityCallbackProof} from './log-capacity-callbacks.mjs';
import {createCapacityMigrationProof} from './log-capacity-migration-inputs.mjs';
import {createCapacityParameterProof} from './log-capacity-parameter-inputs.mjs';
import {createCapacityPropertyProof} from './log-capacity-parameter-inputs.mjs';
import {isInlinePhpCallable,phpDispatchArguments,validateReachablePhpDispatch} from './log-capacity-php-dispatch.mjs';
import {projectOwnerPhpLoads} from './log-capacity-php-load-inputs.mjs';

/** Bound the size of one generated runtime plan before decoding the literal.
 * Type: number. Units: source characters. Scope: one generated PHP plan.
 * Consumers: LiteralParser.parsePlan.
 * Rationale: confine the input while allowing the complete generated module graph.
 */
const MAX_PLAN_BYTES=4*1024*1024;
/** Bound the number of literal values and entries admitted by the parser.
 * Type: number. Units: literal nodes. Scope: one generated PHP plan.
 * Consumers: LiteralParser.value.
 * Rationale: reject unexpectedly large arrays before traversing their dependency graph.
 */
const MAX_LITERAL_NODES=100000;
/** Bound the complete PHP tree scanned for runtime symbols.
 * Type: number. Units: PHP paths. Scope: one immutable owner inventory.
 * Consumers: runtimeOwnerInventory.
 * Rationale: scan the repository's full admitted PHP source tree without unbounded work.
 */
const MAX_RUNTIME_SYMBOL_FILES=4096;
/** Bound exact-source PHP symbol cache memory.
 * Type: number. Units: UTF-8 bytes. Scope: one classifier process.
 * Consumers: phpRuntimeSymbols.
 * Rationale: reuse immutable parse results across owner trees without unbounded retention.
 */
const MAX_RUNTIME_SYMBOL_CACHE_BYTES=8*1024*1024;
/** Bound distinct PHP symbol parse entries.
 * Type: number. Units: source files. Scope: one classifier process.
 * Consumers: phpRuntimeSymbols.
 * Rationale: cap small-source metadata overhead while allowing the complete capacity graph.
 */
const MAX_RUNTIME_SYMBOL_CACHE_ENTRIES=2048;
/** Bound exact-source PHP token cache memory.
 * Type: number. Units: UTF-8 bytes. Scope: one classifier process.
 * Consumers: phpTokens.
 * Rationale: share offset-preserving immutable tokenization across symbol, declaration and projection analysis.
 */
const MAX_RUNTIME_TOKEN_CACHE_BYTES=8*1024*1024;
/** Bound distinct PHP token cache entries.
 * Type: number. Units: source files. Scope: one classifier process.
 * Consumers: phpTokens.
 * Rationale: cap token-object overhead while covering selected runtime trees.
 */
const MAX_RUNTIME_TOKEN_CACHE_ENTRIES=2048;
/** Bound exact-source static PHP edge cache memory.
 * Type: number. Units: UTF-8 bytes. Scope: one classifier process.
 * Consumers: runtimeStaticEdges.
 * Rationale: reuse deterministic include scans across owner roots without unbounded retention.
 */
const MAX_RUNTIME_EDGE_CACHE_BYTES=8*1024*1024;
/** Bound distinct runtime source edge entries.
 * Type: number. Units: source files. Scope: one classifier process.
 * Consumers: runtimeStaticEdges.
 * Rationale: cap small-source metadata overhead while allowing the complete capacity graph.
 */
const MAX_RUNTIME_EDGE_CACHE_ENTRIES=2048;
/** Fixed shared kernel files executed by the production PHP bootstrap.
 * Type: readonly string array. Units: canonical repository paths. Scope: both log capacity owners.
 * Consumers: runtimeOwnerInventory.
 * Rationale: runtime admission, routing and module loading execute before selected domain work.
 */
const SHARED_RUNTIME_PATHS=Object.freeze([
    'app/bootstrap.php','app/early_runtime.php','app/runtime/autoload.php',
    'app/runtime/bridge.php','app/runtime/Kernel.php','app/runtime/ModuleLoader.php',
    'app/runtime/Request.php','app/runtime/RouteDefinition.php','app/runtime/RouteRegistry.php',
    'app/runtime/Router.php',
]);
/** Cache of pure PHP symbol parses keyed by exact immutable source bytes.
 * Type: Map<string,object>. Units: entries and source bytes. Scope: one classifier process.
 * Consumers: phpRuntimeSymbols.
 * Rationale: share before/after parses for identical blobs under explicit memory and count bounds.
 */
const PHP_RUNTIME_SYMBOL_CACHE=new Map();
let phpRuntimeSymbolCacheBytes=0;
/** Cache of exact-source PHP token streams keyed by immutable source bytes.
 * Type: Map<string,Array<object>>. Units: entries and source bytes. Scope: one classifier process.
 * Consumers: phpTokens.
 * Rationale: share stable offset-preserving tokens across all PHP ownership passes.
 */
const PHP_RUNTIME_TOKEN_CACHE=new Map();
/** Cache token value views by the exact offset token array.
 * Type: WeakMap<Array<object>,string[]>. Units: cached immutable projections.
 * Scope: parser token arrays admitted by phpTokens. Consumers: bounded PHP analysis helpers.
 * Rationale: avoid repeated whole-file value-array allocations during closure resolution.
 */
const PHP_TOKEN_VALUES_CACHE=new WeakMap();
/** Cache anonymous callable byte-token ranges by exact token array.
 * Type: WeakMap<Array<object>,Array<object>>. Units: bounded callable ranges.
 * Scope: parser token arrays admitted by phpTokens. Consumers: phpAnonymousCallableScope.
 * Rationale: enumerate closure and arrow scopes once per immutable source instead of once per callsite.
 */
const PHP_ANONYMOUS_SCOPE_CACHE=new WeakMap();
let phpRuntimeTokenCacheBytes=0;
/** Cache of exact-source static PHP edge parses keyed by path and source bytes.
 * Type: Map<string,object>. Units: entries and source bytes. Scope: one classifier process.
 * Consumers: runtimeStaticEdges.
 * Rationale: share before/after and owner parses for identical immutable blobs.
 */
const PHP_RUNTIME_EDGE_CACHE=new Map();
let phpRuntimeEdgeCacheBytes=0;

/** Parse only PHP var_export literals; variables, calls, operators and interpolation are refused. */
class LiteralParser {
    /** Initialize the cursor for a generated literal source.
     * @param {string} source Bounded generated PHP source.
     * @returns {void}
     */
    constructor(source) { this.source=source;this.offset=0;this.nodes=0; }

    /** Skip PHP whitespace and inert comments. @returns {void} */
    trivia() {
        for (;;) {
            while (/\s/.test(this.source[this.offset] ?? '')) this.offset++;
            if (this.source.startsWith('/*',this.offset)) {
                const end=this.source.indexOf('*/',this.offset+2);
                if (end<0) throw new Error('BLOCKED unterminated PHP literal comment.');
                this.offset=end+2;continue;
            }
            if (this.source.startsWith('//',this.offset) || this.source[this.offset]==='#') {
                const end=this.source.indexOf('\n',this.offset);
                this.offset=end<0?this.source.length:end+1;continue;
            }
            return;
        }
    }

    /** Consume one exact token after inert trivia.
     * @param {string} token Literal token.
     * @returns {void}
     */
    expect(token) {
        this.trivia();
        if (!this.source.startsWith(token,this.offset)) throw new Error('BLOCKED malformed generated PHP literal plan.');
        this.offset+=token.length;
    }

    /** Consume one PHP identifier. @returns {string} Identifier. */
    identifier() {
        this.trivia();
        const match=/^[A-Za-z_][A-Za-z0-9_]*/.exec(this.source.slice(this.offset));
        if (!match) throw new Error('BLOCKED malformed generated PHP literal identifier.');
        this.offset+=match[0].length;return match[0];
    }

    /** Parse one PHP single-quoted string with PHP's two single-quote escapes. @returns {string} Decoded value. */
    string() {
        this.trivia();this.expect("'");
        let value='';
        while (this.offset<this.source.length) {
            const char=this.source[this.offset++];
            if (char==="'") return value;
            if (char==='\\') {
                const next=this.source[this.offset++];
                if (next===undefined) break;
                value+=next==="'" || next==='\\' ? next : `\\${next}`;
            } else value+=char;
        }
        throw new Error('BLOCKED unterminated generated PHP string.');
    }

    /** Parse one supported scalar or nested array value.
     * @param {number} depth Current nesting depth, initially zero.
     * @returns {unknown} Literal value.
     */
    value(depth=0) {
        if (depth>24 || ++this.nodes>MAX_LITERAL_NODES) throw new Error('BLOCKED generated PHP literal exceeds parser bounds.');
        this.trivia();
        if (this.source[this.offset]==="'") return this.string();
        if (/^array\b/.test(this.source.slice(this.offset))) {
            this.expect('array');this.trivia();this.expect('(');
            const entries=[];
            for (;;) {
                this.trivia();
                if (this.source[this.offset]===')') { this.offset++;break; }
                if (entries.length>=MAX_LITERAL_NODES) throw new Error('BLOCKED generated PHP array exceeds parser bounds.');
                const first=this.value(depth+1);
                this.trivia();
                let key,value;
                if (this.source.startsWith('=>',this.offset)) {
                    this.offset+=2;key=first;value=this.value(depth+1);
                } else { key=entries.length;value=first; }
                if (!(typeof key==='string' || Number.isSafeInteger(key))) throw new Error('BLOCKED unsupported generated PHP array key.');
                if (entries.some(([prior])=>prior===key)) throw new Error('BLOCKED duplicate generated PHP array key.');
                entries.push([key,value]);
                this.trivia();
                if (this.source[this.offset]===',') { this.offset++;continue; }
                if (this.source[this.offset]===')') { this.offset++;break; }
                throw new Error('BLOCKED malformed generated PHP array separator.');
            }
            const numeric=entries.every(([key])=>Number.isSafeInteger(key));
            const named=entries.every(([key])=>typeof key==='string');
            if (!numeric && !named) throw new Error('BLOCKED mixed generated PHP array keys.');
            if (numeric) {
                for (let index=0;index<entries.length;index++) if (entries[index][0]!==index) {
                    throw new Error('BLOCKED sparse generated PHP list.');
                }
                return entries.map(([,item])=>item);
            }
            return Object.fromEntries(entries);
        }
        const remaining=this.source.slice(this.offset);
        const int=/^-?(?:0|[1-9]\d*)\b/.exec(remaining);
        if (int) { this.offset+=int[0].length;const number=Number(int[0]);if(!Number.isSafeInteger(number))throw new Error('BLOCKED generated PHP integer is out of bounds.');return number; }
        for (const [word,value] of [['true',true],['false',false],['null',null]]) {
            if (remaining.startsWith(word) && !/[A-Za-z0-9_]/.test(remaining[word.length]??'')) { this.offset+=word.length;return value; }
        }
        throw new Error('BLOCKED generated PHP plan contains executable or unsupported syntax.');
    }

    /** Parse the generated-file envelope and require exact exhaustion.
     * @returns {Record<string,unknown>} Top-level keys from the literal plan.
     */
    parsePlan() {
        if (this.source.length>MAX_PLAN_BYTES || !this.source.startsWith('<?php')) throw new Error('BLOCKED generated runtime plan is missing or oversized.');
        this.offset=5;this.trivia();
        if (this.identifier()!=='declare') throw new Error('BLOCKED generated runtime plan has no strict declaration.');
        this.expect('(');
        if (this.identifier()!=='strict_types') throw new Error('BLOCKED generated runtime plan declaration is malformed.');
        this.expect('=');this.expect('1');this.expect(')');this.expect(';');
        if (this.identifier()!=='return') throw new Error('BLOCKED generated runtime plan return is malformed.');
        const plan=this.value();
        this.expect(';');this.trivia();
        if (this.offset!==this.source.length || !plan || typeof plan!=='object' || Array.isArray(plan)) {
            throw new Error('BLOCKED generated runtime plan has trailing code or invalid top-level shape.');
        }
        return plan;
    }
}

/** Parse one inert generated runtime plan for trusted cross-tree comparison.
 * @param {string} source Raw generated `app/runtime/modules.php` bytes.
 * @returns {Record<string,unknown>} Complete PHP literal plan; executable or malformed input throws.
 */
export function readRuntimePlan(source) {
    const plan=new LiteralParser(source).parsePlan();
    if (plan.schema_version!==2 || !plan.modules || typeof plan.modules!=='object' || Array.isArray(plan.modules)
        || !plan.route_modules || typeof plan.route_modules!=='object' || Array.isArray(plan.route_modules)
        || !Array.isArray(plan.file_order)) {
        throw new Error('BLOCKED generated runtime plan schema is unavailable.');
    }
    return plan;
}

/** Read the capacity closures and registered files from the reviewed module graph.
 * @param {string} source Raw generated `app/runtime/modules.php` bytes.
 * @returns {RuntimeOwnerInventoryResult} Owner paths, graph evidence and a non-fingerprinted declaration index.
 */
function parseClosures(source) {
    const plan=new LiteralParser(source).parsePlan();
    if (plan.schema_version!==2 || !plan.modules || typeof plan.modules!=='object' || Array.isArray(plan.modules)) {
        throw new Error('BLOCKED generated runtime plan schema/modules are unavailable.');
    }
    const modules=plan.modules;
    const registered=new Set();
    for (const [name,module] of Object.entries(modules)) {
        if (!name || !module || typeof module!=='object' || Array.isArray(module)
            || !Array.isArray(module.depends) || !Array.isArray(module.files)
            || !module.depends.every(item=>typeof item==='string' && item.length>0)
            || !module.files.every(path=>typeof path==='string' && isCanonicalRepoPath(path))) {
            throw new Error('BLOCKED generated runtime module is malformed: '+name+'.');
        }
        for (const dependency of module.depends) if (!Object.hasOwn(modules,dependency)) {
            throw new Error('BLOCKED generated runtime dependency is missing: '+dependency+'.');
        }
        for (const path of module.files) registered.add(path);
    }
    const closuresByModule=new Map();
    const moduleClosure=root=>{
        if (closuresByModule.has(root)) return closuresByModule.get(root);
        if (!Object.hasOwn(modules,root)) throw new Error('BLOCKED required runtime module is missing: '+root+'.');
        const active=new Set(),visited=new Set(),files=new Set();
        const names=new Set();
        const visit=name=>{
            if (active.has(name)) throw new Error('BLOCKED cyclic runtime module dependency: '+name+'.');
            if (visited.has(name)) return;
            active.add(name);visited.add(name);names.add(name);
            const module=modules[name];
            for (const dependency of module.depends) visit(dependency);
            active.delete(name);
        };
        visit(root);closuresByModule.set(root,names);return names;
    };
    for (const name of Object.keys(modules)) moduleClosure(name);
    const closure=root=>new Set([...moduleClosure(root)].flatMap(name=>modules[name].files));
    const archive=new Set();
    const archiveModules=new Set();
    for (const root of ['archive-maintenance-work','archive-request-trigger','site-maintenance-work','request-maintenance']) {
        for (const path of closure(root)) archive.add(path);
        for (const name of moduleClosure(root)) archiveModules.add(name);
    }
    const adminLogs=closure('domain-admin-logs');
    const adminLogModules=moduleClosure('domain-admin-logs');
    const sharedRuntime=new Set();
    for (const name of archiveModules) if (adminLogModules.has(name)) {
        for (const path of modules[name].files) sharedRuntime.add(path);
    }
    const exportOwners=new Set();
    const namedExportRoots=[...adminLogModules].filter(name=>/(?:^|[-_])export(?:$|[-_])/.test(name));
    for (const root of namedExportRoots) for (const path of closure(root)) exportOwners.add(path);
    const exportModules=new Set();
    for (const root of namedExportRoots) {
        for (const name of moduleClosure(root)) exportModules.add(name);
    }
    for (const moduleName of ['domain-admin-logs','archive-maintenance-work']) {
        for (const path of modules[moduleName].files) if (isExportWorkerPath(path)) {
            exportOwners.add(path);
            for (const name of moduleClosure(moduleName)) exportModules.add(name);
        }
    }
    return {archive,adminLogs,sharedRuntime,exportOwners,registered,archiveModules,exportModules};
}

/** Check the global composed plan invariants before fingerprinting its owner projection.
 * @param {Record<string,unknown>} plan Parsed literal runtime plan.
 * @param {Set<string>} registered Files registered in all validated modules.
 * @returns {boolean} Whether the metadata is safe to project per runtime owner.
 */
function hasCanonicalRuntimePlan(plan,registered) {
    if (Object.keys(plan).length!==4 || !Object.hasOwn(plan.route_modules,'not_found')
        || plan.file_order.length!==registered.size) return false;
    for (const [name,module] of Object.entries(plan.modules)) {
        if (!/^[a-z][a-z0-9-]*$/.test(name) || Object.keys(module).length!==2
            || new Set(module.files).size!==module.files.length) return false;
    }
    const ranks=['models','services','views','controllers'];
    const keys=plan.file_order.map(path=>{
        if (!/^app\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_-]+\.php$/.test(path) || !registered.has(path)) return null;
        return (ranks.indexOf(path.split('/')[1])+1)+':'+path;
    });
    return keys.every((key,index)=>key!==null && (index===0 || keys[index-1]<key));
}

/** A deterministic owner-specific subset of the generated module plan.
 * @typedef {{schema_version:number,route_modules:Record<string,string>,file_order:string[],modules:Array<{name:string,depends:string[],files:string[]}>,sharedRuntimeFiles:string[],sourceEdges:Array<{from:string,to:string,kind:string}>}} RuntimeOwnerModulePlan
 */
/** One runtime owner's source paths and unresolved evidence.
 * @typedef {{paths:Set<string>,unresolvedReasons:string[],modulePlan:RuntimeOwnerModulePlan|null,projections:Map<string,{source:string,identity:string,evidence:string[]}>,reachableSymbols:Map<string,Set<string>>,symbolEdges:Array<{from:string,fromSymbol:string|null,to:string,toSymbol:string,line:number,kind:string}>}} RuntimeOwnerEntry
 */
/** Complete pairwise runtime inventories plus a helper index excluded from fingerprints.
 * @typedef {{archive:RuntimeOwnerEntry,export:RuntimeOwnerEntry,symbolIndex:Map<string,Set<string>>}} RuntimeOwnerInventoryResult
 */
/** Read the effective generated runtime inputs assigned to each capacity owner.
 * @param {string} source Generated PHP literal runtime plan from one immutable tree.
 * @param {function('before'|'after',string):(?string|{content:string,type?:string,mode?:string})} [readBlob] Optional reader for complete immutable tree blobs; omit when the caller only needs graph membership.
 * @param {'before'|'after'} [side] Optional immutable tree side passed to both readers; required when either reader is supplied.
 * @param {function('before'|'after'):Set<string>|string[]} [listPaths] Optional reader for the complete immutable tree path inventory.
 * @param {Record<string,readonly string[]>|Map<string,readonly string[]>} [workloadPaths] Optional actual registered capacity test dependency paths keyed by owner or `capacity:owner`.
 * @param {Record<string,readonly string[]>|Map<string,readonly string[]>} [workloadRoots] Optional selected capacity test entrypoints keyed by owner or `capacity:owner`; defaults to all workload paths for compact legacy callers.
 * @param {function('before'|'after',string,string):({source:string,evidence:string[]}|null)} [proofSource] Optional narrowly proved runtime analysis prefix for a loaded source; raw immutable bytes remain available to fingerprint consumers.
 * @param {{mode?:function(string):(?string),isolatedStartup?:boolean}} [loadProof] Immutable modes and the independently proved disposable fixture startup boundary.
 * @returns {RuntimeOwnerInventoryResult} Owner paths, graph evidence and a non-fingerprinted declaration index.
 */
export function runtimeOwnerInventory(source,readBlob,side,listPaths,workloadPaths,workloadRoots,proofSource,loadProof={}) {
    try {
        const closures=parseClosures(source);
        const plan=new LiteralParser(source).parsePlan();
        if (!plan.route_modules || typeof plan.route_modules!=='object'
            || Array.isArray(plan.route_modules) || !Array.isArray(plan.file_order)
            || !plan.file_order.every(isCanonicalRepoPath)) {
            throw new Error('BLOCKED generated runtime route/order inputs are malformed.');
        }
        for (const [route,module] of Object.entries(plan.route_modules)) {
            if (!route || typeof module!=='string' || !Object.hasOwn(plan.modules,module)) {
                throw new Error('BLOCKED generated runtime route mapping is malformed: '+route+'.');
            }
        }
        if (new Set(plan.file_order).size!==plan.file_order.length) {
            throw new Error('BLOCKED generated runtime file order contains duplicates.');
        }
        const ownerPaths={
            archive:new Set([...closures.archive,...closures.sharedRuntime,...SHARED_RUNTIME_PATHS]),
            export:new Set([...closures.exportOwners,...closures.sharedRuntime,...SHARED_RUNTIME_PATHS]),
        };
        const ownerModules={archive:closures.archiveModules,export:closures.exportModules};
        const unresolved={archive:[],export:[]};
        const sourceEdges={archive:[],export:[]};
        const analysisEvidence={archive:[],export:[]};
        const workloadFor=owner=>{
            const key=`capacity:${owner}`;
            const paths=workloadPaths instanceof Map
                ? workloadPaths.get(key)??workloadPaths.get(owner)
                : workloadPaths?.[key]??workloadPaths?.[owner];
            return new Set(Array.isArray(paths)?paths.filter(isCanonicalRepoPath)
                : paths instanceof Set?[...paths].filter(isCanonicalRepoPath):[]);
        };
        const rootsFor=owner=>{
            const key=`capacity:${owner}`;
            const paths=workloadRoots instanceof Map
                ? workloadRoots.get(key)??workloadRoots.get(owner)
                : workloadRoots?.[key]??workloadRoots?.[owner];
            if (workloadRoots===undefined) return workloadFor(owner);
            return new Set(Array.isArray(paths)?paths.filter(isCanonicalRepoPath)
                : paths instanceof Set?[...paths].filter(isCanonicalRepoPath):[]);
        };
        const inventory={};
        let treePaths=null;
        let symbolInventory=null;
        const sourceCache=new Map();
        const analysisSources=new Map();
        const analysisProofs=new Map();
        const readSource=path=>{
            if (sourceCache.has(path)) {
                const cached=sourceCache.get(path);
                return typeof cached==='string'?cached:cached?.originalContent??cached?.content??null;
            }
            const content=typeof readBlob==='function' && typeof side==='string'
                ? regularPhpBlob(readBlob(side,path)) : null;
            sourceCache.set(path,content);
            return content;
        };
        if (typeof listPaths==='function' && typeof side==='string') {
            const listed=listPaths(side);
            treePaths=listed instanceof Set?listed:new Set(listed);
        }
        if (typeof readBlob==='function' && treePaths instanceof Set) {
            const phpFiles=[...treePaths].filter(path=>/^app\/.+\.php$/.test(path)).sort();
            if (phpFiles.length>MAX_RUNTIME_SYMBOL_FILES) {
                for (const owner of ['archive','export']) unresolved[owner].push(
                    'immutable PHP symbol inventory exceeds the bounded file count.');
            } else {
                symbolInventory=new Map();
                for (const path of phpFiles) {
                    const content=readSource(path);
                    if (content===null || Buffer.byteLength(content,'utf8')>MAX_PLAN_BYTES) {
                        for (const owner of ['archive','export']) unresolved[owner].push(
                            'immutable PHP symbol source is missing, non-regular, or oversized: '+path);
                        continue;
                    }
                    const parsed=phpRuntimeSymbols(content);
                    const owned=phpDeclarationUnits(content,parsed);
                    for (const symbol of [...parsed.functions,...parsed.classes,
                        ...owned.units.filter(unit=>unit.kind==='method').map(unit=>unit.symbol)]) {
                        if (!symbolInventory.has(symbol)) symbolInventory.set(symbol,new Set());
                        symbolInventory.get(symbol).add(path);
                    }
                    sourceCache.set(path,{content,parsed,owned});
                }
            }
        }
        for (const owner of ['archive','export']) {
            const paths=ownerPaths[owner];
            const ownerModuleNames=ownerModules[owner];
            const workload=workloadFor(owner);
            const workloadEntrypoints=rootsFor(owner);
            for (const root of workloadEntrypoints) if (!workload.has(root)) {
                unresolved[owner].push('selected capacity workload root is absent from its dependency closure: '+root);
            }
            const queue=[...new Set([...paths,...workload])].sort();
            const processed=new Set();
            while (queue.length>0 && queue.length<=MAX_RUNTIME_SYMBOL_FILES) {
                const path=queue.shift();
                if (processed.has(path)) continue;
                processed.add(path);
                if (typeof readBlob!=='function' || typeof side!=='string') continue;
                const cached=sourceCache.get(path);
                const originalContent=typeof cached==='string' ? cached : cached?.originalContent ?? cached?.content ?? readSource(path);
                if (originalContent===null || Buffer.byteLength(originalContent,'utf8')>MAX_PLAN_BYTES) {
                    unresolved[owner].push('runtime module source is missing, non-regular, or oversized: '+path);
                    continue;
                }
                if (!path.endsWith('.php')) continue;
                let content=analysisSources.get(path)??originalContent;
                if (!analysisSources.has(path) && typeof proofSource==='function') {
                    let proof=null;
                    try { proof=proofSource(side,path,originalContent); }
                    catch (error) {
                        unresolved[owner].push('runtime source-scope proof failed for '+path+': '
                            +(error instanceof Error?error.message:String(error)));
                    }
                    if (proof!==null) {
                        if (!proof || typeof proof.source!=='string' || !Array.isArray(proof.evidence)
                            || proof.evidence.length===0 || !originalContent.startsWith(proof.source)) {
                            unresolved[owner].push('runtime source-scope proof returned an invalid prefix: '+path);
                        } else {
                            content=proof.source;
                            analysisSources.set(path,content);
                            analysisProofs.set(path,proof);
                        }
                    }
                }
                const appliedProof=analysisProofs.get(path);
                if (appliedProof && !analysisEvidence[owner].some(item=>item.path===path)) {
                    analysisEvidence[owner].push({path,evidence:[...appliedProof.evidence]});
                }
                const inspectRuntimePath=paths.has(path)||workload.has(path);
                if (inspectRuntimePath) {
                    const edges=runtimeStaticEdges(content,path);
                    const known=edges.unresolved.length>0 && treePaths instanceof Set
                        ? knownDynamicPhpTargets(path,content,edges.unresolved,treePaths,readSource,plan,paths)
                        : {handled:false,targets:[]};
                    for (const target of edges.targets) {
                        sourceEdges[owner].push({from:path,to:target,kind:'php-include'});
                        if (treePaths instanceof Set && !treePaths.has(target)) {
                            unresolved[owner].push('literal PHP dependency is absent from immutable tree: '+path+' -> '+target);
                        } else {
                            if (!target.startsWith('tests/') && !paths.has(target)) paths.add(target);
                            if (!processed.has(target)) queue.push(target);
                        }
                    }
                    for (const edge of edges.unresolved) {
                        if (!known.handled) {
                            unresolved[owner].push('unresolved PHP runtime edge in '+path+': '+edge.reason+' ('+edge.target+').');
                        }
                    }
                    if (known.handled) for (const target of known.targets) {
                        sourceEdges[owner].push({from:path,to:target,kind:'php-dynamic-proven'});
                        if (!treePaths.has(target)) {
                            unresolved[owner].push('proven dynamic PHP dependency is absent from immutable tree: '+path+' -> '+target);
                        } else {
                            if (!paths.has(target)) paths.add(target);
                            if (!processed.has(target)) queue.push(target);
                        }
                    }
                }
                const parsed=typeof cached==='object' && cached?.parsed
                    ? cached.parsed : phpRuntimeSymbols(content);
            }
            const reachableSymbols=new Map();
            const symbolQueue=[];
            const symbolEdges=[];
            const effectiveSymbols=new Map([...(symbolInventory??[])].map(([symbol,owners])=>[
                symbol,new Set(owners),
            ]));
            const methodsBySuffix=new Map();
            const indexMethod=symbol=>{
                const separator=symbol.lastIndexOf('::');
                if (separator<0) return;
                const suffix=symbol.slice(separator);
                if (!methodsBySuffix.has(suffix)) methodsBySuffix.set(suffix,[]);
                methodsBySuffix.get(suffix).push(symbol);
            };
            for (const symbol of effectiveSymbols.keys()) indexMethod(symbol);
            const bindSymbol=(symbol,path)=>{
                if (!effectiveSymbols.has(symbol)) {
                    effectiveSymbols.set(symbol,new Set());
                    indexMethod(symbol);
                }
                effectiveSymbols.get(symbol).add(path);
            };
            const tokenCache=new Map();
            const lineCache=new Map();
            const tokenLine=(path,index)=>{
                if (!tokenCache.has(path)) {
                    const cached=sourceCache.get(path),source=typeof cached==='string'?cached:cached?.content;
                    tokenCache.set(path,typeof source==='string'?phpTokens(source):null);
                }
                if (!lineCache.has(path)) {
                    const cached=sourceCache.get(path),source=typeof cached==='string'?cached:cached?.content;
                    const starts=[0];
                    for (let cursor=source?.indexOf('\n')??-1;cursor>=0;cursor=source.indexOf('\n',cursor+1)) starts.push(cursor+1);
                    lineCache.set(path,starts);
                }
                const offset=tokenCache.get(path)?.[index]?.start;
                if (typeof offset!=='number') return 0;
                const starts=lineCache.get(path);
                let low=0,high=starts.length;
                while (low+1<high) {
                    const middle=(low+high)>>1;
                    if (starts[middle]<=offset) low=middle;else high=middle;
                }
                return low+1;
            };
            const addReference=(reference,from,fromSymbol=null)=>{
                const symbols=effectiveSymbols;
                if (reference.kind==='this-property-method') {
                    unresolved[owner].push('PHP property receiver type is unresolved in '+from+' for $this->'
                        +reference.property+'->'+reference.name+' at line '+tokenLine(from,reference.tokenIndex)+'.');
                    return;
                }
                if (reference.kind==='variable-method' || reference.kind==='expression-method' || reference.virtualReceiver) {
                    const source=declarationEntry(from);
                    const scope=source && !reference.virtualReceiver?phpAnonymousCallableScope(source.content,reference.tokenIndex)
                        :undefined;
                    const owningUnit=source?.owned.units.find(unit=>unit.symbol===fromSymbol)
                        ??(source?phpInnermostUnit(source.owned.units,reference.tokenIndex):undefined)
                        ??(fromSymbol===null&&source?{symbol:'<top-level>',kind:'function',tokenStart:-1,
                            tokenEnd:phpTokens(source.content)?.length??0,bodyTokenStart:0}:undefined);
                    const effectiveScope=scope??owningUnit;
                    const receiverType=reference.virtualReceiver ?? (source && effectiveScope
                        ? reference.kind==='expression-method'
                            ? phpExpressionType(source,effectiveScope,reference.receiverStart,
                                reference.receiverEnd,symbols,declarationEntry,new Set())
                            : phpLocalVariableType(source,effectiveScope,reference.receiver,reference.tokenIndex,
                                symbols,declarationEntry)
                        : null);
                    const method=reference.virtualReceiver ? reference.methodName : reference.name;
                    if (!receiverType) {
                        unresolved[owner].push('PHP instance method receiver type is unresolved in '
                            +from+(reference.receiver? ' for $'+reference.receiver : ' for a parenthesized expression')
                            +'->'+method+' at line '+tokenLine(from,reference.tokenIndex)+'.');
                        return;
                    }
                    const nativeTypes=receiverType.split('|').filter(type=>!['false','null'].includes(type));
                    const suffix='::'+method.toLowerCase();
                    const methodSymbol=receiverType+suffix;
                    const relatedMethod=symbol=>{
                        const owner=symbol.slice(0,symbol.lastIndexOf('::'));
                        return nativeTypes.some(type=>phpTypeIsSubtype(owner,type,symbols,declarationEntry)
                            || phpTypeIsSubtype(type,owner,symbols,declarationEntry));
                    };
                    let methodSymbols=(methodsBySuffix.get(suffix)??[]).filter(relatedMethod);
                    const native=nativeTypes.length>0&&nativeTypes.every(type=>
                        nativePhpMethod(phpNativeAncestorType(type,symbols,declarationEntry),method));
                    if (!methodSymbols.length && !native) {
                        methodSymbols=(methodsBySuffix.get('::__call')??[]).filter(relatedMethod);
                    }
                    if (!methodSymbols.length && native) return;
                    if (!methodSymbols.length) {
                        unresolved[owner].push('PHP instance method target is unresolved in '+from+': '
                            +methodSymbol+' at line '+tokenLine(from,reference.tokenIndex)+'.');
                        return;
                    }
                    if (methodSymbols.length===1 && methodSymbols[0]===methodSymbol) {
                        reference={...reference,name:'\\'+methodSymbol,kind:'method',virtualReceiver:null};
                    } else {
                        for (const candidate of methodSymbols) addReference({...reference,
                            name:'\\'+candidate,kind:'method',virtualReceiver:null},from,fromSymbol);
                        return;
                    }
                }
                if (reference.kind==='factory-method' && reference.receiverVariable) {
                    const source=declarationEntry(from);
                    const scope=source?phpAnonymousCallableScope(source.content,reference.tokenIndex)
                        :undefined;
                    const owningUnit=source?.owned.units.find(unit=>unit.symbol===fromSymbol)
                        ??(source?phpInnermostUnit(source.owned.units,reference.tokenIndex):undefined)
                        ??(fromSymbol===null&&source?{symbol:'<top-level>',kind:'function',tokenStart:-1,
                            tokenEnd:phpTokens(source.content)?.length??0,bodyTokenStart:0}:undefined);
                    const effectiveScope=scope??owningUnit;
                    const receiverType=source && effectiveScope
                        ? phpLocalVariableType(source,effectiveScope,reference.receiverVariable,reference.tokenIndex,
                            symbols,declarationEntry)
                        : null;
                    if (!receiverType) {
                        unresolved[owner].push('PHP chained method receiver type is unresolved in '
                            +from+' for $'+reference.receiverVariable+'->'+reference.receiverMethod
                            +' at line '+tokenLine(from,reference.tokenIndex)+'.');
                        return;
                    }
                    reference={...reference,receiverType};
                }
                const sourceInfo={namespace:reference.namespace,aliases:reference.aliases};
                const factory=reference.kind==='factory-method'
                    ? resolveFactoryMethod(reference,symbols,declarationEntry)
                    : null;
                const targets=factory?.targets??resolvePhpSymbol(reference,sourceInfo,symbols);
                if (factory && !factory.resolved) {
                    unresolved[owner].push('factory method result cannot be resolved for '+reference.name
                        +'()->'+reference.methodName+' in '+from+' at line '
                        +tokenLine(from,reference.tokenIndex)+'.');
                }
                if (targets.size>1) unresolved[owner].push('PHP symbol collision for '+reference.name+' in '+from+'.');
                for (const target of targets) {
                    sourceEdges[owner].push({from,to:target,kind:'php-'+reference.kind});
                    if (!paths.has(target)) { paths.add(target);queue.push(target); }
                    const targetEntry=declarationEntry(target);
                    if (!targetEntry || !targetEntry.owned.supported) {
                        unresolved[owner].push('reachable PHP declaration source is unresolved: '+target+'.');
                        continue;
                    }
                    const name=reference.name.replace(/^\\/,'').toLowerCase();
                    const first=name.split('\\')[0];
                    const alias=reference.aliases.get(first);
                    const namespace=reference.namespace.toLowerCase();
                    const candidates=reference.name.startsWith('\\')?[name]
                        :alias?[name.replace(first,alias)]
                            :namespace?[namespace+'\\'+name,name]:[name];
                    const symbol=factory?.symbols.get(target)
                        ?? candidates.find(candidate=>symbols.get(candidate)?.has(target));
                    if (!symbol) { unresolved[owner].push('PHP symbol ownership cannot be resolved for '+reference.name+' in '+from+'.');continue; }
                    const line=tokenLine(from,reference.tokenIndex);
                    symbolEdges.push({from,fromSymbol,to:target,toSymbol:symbol,line,
                        tokenIndex:reference.tokenIndex,kind:reference.kind});
                    if (!reachableSymbols.has(symbol)) {
                        reachableSymbols.set(symbol,new Set([target]));symbolQueue.push({symbol,path:target});
                    }
                }
            };
            const declarationsByPath=new Map();
            const declarationEntry=path=>{
                if (declarationsByPath.has(path)) return declarationsByPath.get(path);
                const cached=sourceCache.get(path),content=analysisSources.get(path)
                    ??(typeof cached==='string'?cached:cached?.content);
                if (typeof content!=='string' || !path.endsWith('.php')) return null;
                const parsed=cached?.content===content&&cached?.parsed?cached.parsed:phpRuntimeSymbols(content);
                const owned=cached?.content===content&&cached?.owned?cached.owned:phpDeclarationUnits(content,parsed);
                const entry={content,parsed,owned};declarationsByPath.set(path,entry);return entry;
            };
            const visitDynamicModule=(moduleName,from,active=new Set())=>{
                if (active.has(moduleName)) {
                    unresolved[owner].push('dynamic module loader reaches a cycle: '+moduleName);return;
                }
                if (!Object.hasOwn(plan.modules,moduleName)) {
                    unresolved[owner].push('dynamic module loader names an absent runtime module: '+moduleName);return;
                }
                if (ownerModuleNames.has(moduleName)) return;
                ownerModuleNames.add(moduleName);
                sourceEdges[owner].push({from,to:'module:'+moduleName,kind:'module-load'});
                const next=new Set(active);next.add(moduleName);
                for (const dependency of plan.modules[moduleName].depends) {
                    if (ownerModuleNames.has(dependency)) continue;
                    visitDynamicModule(dependency,'module:'+moduleName,next);
                }
                for (const path of plan.modules[moduleName].files) {
                    if (!paths.has(path)) paths.add(path);
                    const entry=declarationEntry(path);
                    if (!entry || !entry.owned.supported) {
                        if (path.endsWith('.php')) unresolved[owner].push('dynamic runtime module source is unresolved: '+path+'.');
                        continue;
                    }
                    for (const reference of entry.owned.topLevelReferences) addReference(reference,path);
                    for (const call of entry.parsed.dynamicCalls) {
                        const unit=phpInnermostUnit(entry.owned.units,call.tokenIndex);
                        if (!unit && call.name==='loadDependencies' && call.module) {
                            visitDynamicModule(call.module,path,next);
                        }
                    }
                }
            };
            for (const path of new Set([...paths,...workload,...(treePaths??[])])) {
                const cached=sourceCache.get(path),content=analysisSources.get(path)
                    ??(typeof cached==='string'?cached:cached?.content);
                if (!content || !path.endsWith('.php')) continue;
                if (!paths.has(path) && !workload.has(path)) continue;
                const parsed=cached?.parsed??phpRuntimeSymbols(content);
                const owned=cached?.owned??phpDeclarationUnits(content,parsed);
                declarationsByPath.set(path,{content,parsed,owned});
                for (const unit of owned.units) bindSymbol(unit.symbol,path);
                if (!owned.supported) {
                    if (paths.has(path)) unresolved[owner].push('runtime PHP declaration/call boundary is unsupported in '+path+'.');
                }
            }
            for (const [path,entry] of declarationsByPath) {
                const {parsed,owned}=entry;
                const roots=owned.topLevelReferences;
                for (const reference of roots) addReference(reference,path);
                for (const call of parsed.dynamicCalls) {
                    const unit=phpInnermostUnit(owned.units,call.tokenIndex);
                    if (!unit) {
                        if (call.name==='loadDependencies' && call.module) visitDynamicModule(call.module,path);
                    }
                }
            }
            while (symbolQueue.length) {
                const {symbol,path}=symbolQueue.shift();
                const entry=declarationsByPath.get(path);
                if (!entry || !entry.owned.supported) {
                    unresolved[owner].push('reachable PHP declaration source is unresolved: '+path+'.');continue;
                }
                const unit=entry.owned.units.find(item=>item.symbol===symbol);
                if (!unit) continue;
                for (const reference of unit.references) addReference(reference,path,symbol);
                for (const call of entry.parsed.dynamicCalls) {
                    if (phpInnermostUnit(entry.owned.units,call.tokenIndex)?.symbol!==unit.symbol) continue;
                    if (call.name==='loadDependencies' && call.module) visitDynamicModule(call.module,path);
                }
            }
            if (effectiveSymbols instanceof Map) for (const [symbol,owners] of effectiveSymbols) {
                const loaded=[...owners].filter(path=>paths.has(path));
                if (loaded.length>1) unresolved[owner].push('duplicate loaded PHP symbol ownership: '+symbol+'.');
            }
            let reachableByPath=new Map();
            const refreshReachableByPath=()=>{
                reachableByPath=new Map();
                for (const [symbol,owners] of reachableSymbols) for (const path of owners) {
                    if (!reachableByPath.has(path)) reachableByPath.set(path,new Set());
                    reachableByPath.get(path).add(symbol);
                }
            };
            refreshReachableByPath();
            const noReachableSymbols=new Set();
            const projections=new Map();
            const declarationProjections=new Map();
            const callbackEvidence=[];
            let callbackProof=createCapacityCallbackProof(declarationsByPath,reachableByPath,
                content=>phpTokens(content)?.map(token=>token.value)??null);
            let parameterProof=createCapacityParameterProof(declarationsByPath,symbolEdges,
                content=>phpTokens(content));
            let migrationProof=createCapacityMigrationProof(declarationsByPath,symbolEdges,
                content=>phpTokens(content));
            let propertyProof=createCapacityPropertyProof(declarationsByPath,symbolEdges,
                content=>phpTokens(content));
            let boundaryReasons=[];
            const scannedDispatchScopes=new Set();
            const functionObserverProofs=new Map();
            const scanRuntimeBoundaries=(final=false)=>{
            boundaryReasons=[];
            for (const [path,entry] of declarationsByPath) {
                const reachable=reachableByPath.get(path) ?? noReachableSymbols;
                const dispatchTokens=phpTokens(entry.content);
                const provenVariableCalls=new Set();
                const dispatchScopes=[];
                if (dispatchTokens) {
                    // Keep executable file-scope code while excluding declaration bodies unless
                    // their exact symbol was reached from a selected runtime root.
                    const outerDeclarations=entry.owned.units.filter(unit=>unit.kind==='class'
                        || unit.kind==='function'
                        && !entry.owned.units.some(parent=>parent.kind==='class'
                            && unit.start>parent.start && unit.end<parent.end));
                    const blocked=outerDeclarations.map(unit=>({start:unit.start,end:unit.end}))
                        .sort((left,right)=>left.start-right.start);
                    let cursor=0;
                    for (const range of blocked) {
                        if (range.start>cursor) dispatchScopes.push({start:cursor,end:range.start,symbol:'<top-level>'});
                        cursor=Math.max(cursor,range.end);
                    }
                    if (cursor<entry.content.length) dispatchScopes.push({start:cursor,end:entry.content.length,symbol:'<top-level>'});
                    for (const unit of entry.owned.units) {
                        if (unit.kind!=='class' && reachable.has(unit.symbol)) {
                            dispatchScopes.push({start:unit.start,end:unit.end,symbol:unit.symbol});
                        }
                    }
                    const selectedScopes=final?dispatchScopes:dispatchScopes.filter(scope=>
                        !scannedDispatchScopes.has(path+'\0'+scope.symbol+'\0'+scope.start+'\0'+scope.end));
                    for (const scope of selectedScopes) scannedDispatchScopes.add(
                        path+'\0'+scope.symbol+'\0'+scope.start+'\0'+scope.end);
                    const dispatch=selectedScopes.length
                        ? validateReachablePhpDispatch(entry.content,path,selectedScopes,dispatchTokens,effectiveSymbols)
                        : {unresolved:[],targets:[],evidence:[]};
                    for (const index of dispatch.provenVariableCalls??[]) provenVariableCalls.add(index);
                    if (final) {
                        const observers=new Map(dispatch.provenFunctionObservers instanceof Map
                            ? dispatch.provenFunctionObservers : []);
                        const values=phpTokenValues(dispatchTokens);
                        for (let index=0;index<values.length;index++) {
                            if (values[index].toLowerCase()!=='is_callable' || values[index+1]!=='('
                                || ['->','?->','::'].includes(values[index-1])) continue;
                            const close=phpMatchingParen(values,index+1,values.length);
                            if (close!==index+4 || values[index+2]!=='$'
                                || !/^[A-Za-z_][A-Za-z0-9_]*$/.test(values[index+3]??'')) continue;
                            const variable=values[index+3];
                            const unit=phpInnermostUnit(entry.owned.units,index);
                            const sameScope=call=>phpInnermostUnit(entry.owned.units,call.tokenIndex)?.symbol
                                ===(unit?.symbol??null);
                            const dynamic=entry.parsed.dynamicCalls.find(call=>call.name===variable
                                && call.tokenIndex>close && sameScope(call));
                            const migration=migrationProof(path,
                                {name:'migration-after-observer',tokenIndex:index},unit??null);
                            const callback=callbackProof(path,dynamic??{name:variable,tokenIndex:index+2},unit??null);
                            if (migration || callback) observers.set(index,[]);
                        }
                        functionObserverProofs.set(path,observers);
                    }
                    for (const finding of final?dispatch.unresolved:[]) {
                        if (finding.reason==='computed callable invocation origin is unresolved') {
                            const property=propertyProof(path,finding.index);
                            if (property) {
                                callbackEvidence.push({path,call:'property callable',evidence:property.evidence});
                                continue;
                            }
                            const unit=phpInnermostUnit(entry.owned.units,finding.index);
                            const migration=migrationProof(path,{name:'definition',tokenIndex:finding.index},unit??null);
                            if (migration) {
                                callbackEvidence.push({path,call:'migration definition callback',
                                    evidence:migration.evidence});
                                continue;
                            }
                        }
                        if (/^variable callable origin is unresolved$/.test(finding.reason)) {
                            const call=entry.parsed.dynamicCalls.find(item=>item.tokenIndex===finding.index);
                            const unit=call?phpInnermostUnit(entry.owned.units,call.tokenIndex):undefined;
                            if (call && (isLocalClosureCall(entry.content,call,unit)
                                || isBoundedPrivateClosureParameter(entry.content,call,unit,entry.owned.units)
                                || isFiniteLocalPdoConstruction(entry.content,call,unit,entry.owned.units,entry.parsed)
                                || callbackProof(path,call,unit??null)
                                || parameterProof(path,call,unit??null)
                                || migrationProof(path,call,unit??null))) continue;
                        }
                        boundaryReasons.push('unresolved indirect PHP dispatch in '+path+': '
                            +finding.reason+' at line '+tokenLine(path,finding.index)+'.');
                    }
                    for (const item of dispatch.evidence) callbackEvidence.push({path,call:item.name,
                        evidence:[item.reason]});
                    for (const target of dispatch.targets) {
                        if (target.kind==='instance-method' && typeof target.receiver==='string'
                            && target.receiver.length>0 && Array.isArray(target.paths)
                            && target.paths.length===0) {
                            const origin=phpInnermostUnit(entry.owned.units,target.index)?.symbol??null;
                            addReference({name:target.name,kind:'variable-method',receiver:target.receiver,
                                namespace:entry.parsed.namespace,aliases:new Map(entry.parsed.aliases),
                                tokenIndex:target.index},path,origin);
                            continue;
                        }
                        const owners=effectiveSymbols.get(target.name);
                        if (!Array.isArray(target.paths) || target.paths.length!==1
                            || !(owners instanceof Set) || owners.size!==1
                            || !owners.has(target.paths[0])) {
                            boundaryReasons.push('indirect PHP callback target ownership is ambiguous in '
                                +path+': '+target.name+'.');
                            continue;
                        }
                        const origin=phpInnermostUnit(entry.owned.units,target.index)?.symbol??null;
                        addReference({name:'\\'+target.name,kind:target.kind,namespace:'',
                            aliases:new Map(),tokenIndex:target.index},path,origin);
                    }
                }
                const dynamics=final?entry.parsed.dynamicCalls.filter(call=>{
                    const unit=phpInnermostUnit(entry.owned.units,call.tokenIndex);
                    if (!unit && !paths.has(path) && !workload.has(path)) return false;
                    if (unit && !reachable.has(unit.symbol)) return false;
                    if (provenVariableCalls.has(call.tokenIndex)) return false;
                    if (isLocalClosureCall(entry.content,call,unit)) return false;
                    if (isBoundedPrivateClosureParameter(entry.content,call,unit,entry.owned.units)) return false;
                    if (isFiniteLocalPdoConstruction(entry.content,call,unit,entry.owned.units,entry.parsed)) return false;
                    const callback=callbackProof(path,call,unit??null);
                    if (callback) { callbackEvidence.push({path,call:call.name,evidence:callback.evidence});return false; }
                    const parameter=parameterProof(path,call,unit??null);
                    if (parameter) { callbackEvidence.push({path,call:call.name,evidence:parameter.evidence});return false; }
                    const migration=migrationProof(path,call,unit??null);
                    if (migration) { callbackEvidence.push({path,call:call.name,evidence:migration.evidence});return false; }
                    return true;
                }):[];
                if (final && (paths.has(path)||workload.has(path))) for (const dynamic of dynamics) {
                    boundaryReasons.push('dynamic PHP call boundary is reachable in '+path+': '
                        +dynamic.name+' at line '+tokenLine(path,dynamic.tokenIndex)
                        +(phpInnermostUnit(entry.owned.units,dynamic.tokenIndex)?.symbol
                            ? ' in '+phpInnermostUnit(entry.owned.units,dynamic.tokenIndex).symbol : ' at top level')+'.');
                }
            }
            };
            scanRuntimeBoundaries();
            const loadQueuedRuntimePaths=()=>{
                while (queue.length>0 && processed.size<=MAX_RUNTIME_SYMBOL_FILES) {
                    const path=queue.shift();
                    if (processed.has(path)) continue;
                    processed.add(path);
                    if (!path.endsWith('.php') || !paths.has(path)) continue;
                    let content=analysisSources.get(path)??readSource(path);
                    if (content===null || Buffer.byteLength(content,'utf8')>MAX_PLAN_BYTES) {
                        unresolved[owner].push('runtime module source is missing, non-regular, or oversized: '+path);
                        continue;
                    }
                    if (!analysisSources.has(path) && typeof proofSource==='function') {
                        let proof=null;
                        try { proof=proofSource(side,path,content); }
                        catch (error) {
                            unresolved[owner].push('runtime source-scope proof failed for '+path+': '
                                +(error instanceof Error?error.message:String(error)));
                        }
                        if (proof!==null) {
                            if (!proof || typeof proof.source!=='string' || !Array.isArray(proof.evidence)
                                || proof.evidence.length===0 || !content.startsWith(proof.source)) {
                                unresolved[owner].push('runtime source-scope proof returned an invalid prefix: '+path);
                            } else {
                                content=proof.source;analysisSources.set(path,content);analysisProofs.set(path,proof);
                                analysisEvidence[owner].push({path,evidence:[...proof.evidence]});
                            }
                        }
                    }
                    const edges=runtimeStaticEdges(content,path);
                    const known=edges.unresolved.length>0 && treePaths instanceof Set
                        ? knownDynamicPhpTargets(path,content,edges.unresolved,treePaths,readSource,plan,paths)
                        : {handled:false,targets:[]};
                    for (const target of edges.targets) {
                        sourceEdges[owner].push({from:path,to:target,kind:'php-include'});
                        if (!(treePaths instanceof Set) || !treePaths.has(target)) {
                            unresolved[owner].push('literal PHP dependency is absent from immutable tree: '+path+' -> '+target);
                        } else {
                            paths.add(target);if (!processed.has(target)) queue.push(target);
                        }
                    }
                    if (edges.unresolved.length && !known.handled) for (const edge of edges.unresolved) {
                        unresolved[owner].push('unresolved PHP runtime edge in '+path+': '+edge.reason+' ('+edge.target+').');
                    }
                    if (known.handled) for (const target of known.targets) {
                        sourceEdges[owner].push({from:path,to:target,kind:'php-dynamic-proven'});
                        if (!(treePaths instanceof Set) || !treePaths.has(target)) {
                            unresolved[owner].push('proven dynamic PHP dependency is absent from immutable tree: '+path+' -> '+target);
                        } else { paths.add(target);if (!processed.has(target)) queue.push(target); }
                    }
                    const entry=declarationEntry(path);
                    if (!entry || !entry.owned.supported) {
                        unresolved[owner].push('reachable PHP declaration source is unresolved: '+path+'.');
                        continue;
                    }
                    for (const unit of entry.owned.units) bindSymbol(unit.symbol,path);
                    for (const reference of entry.owned.topLevelReferences) addReference(reference,path);
                    for (const call of entry.parsed.dynamicCalls) {
                        if (!phpInnermostUnit(entry.owned.units,call.tokenIndex)
                            && call.name==='loadDependencies' && call.module) visitDynamicModule(call.module,path);
                    }
                }
            };
            let fixedPointRounds=0;
            while (symbolQueue.length || queue.length) {
                if (++fixedPointRounds>MAX_RUNTIME_SYMBOL_FILES) {
                    unresolved[owner].push('runtime PHP symbol/load closure exceeds its bounded iteration count.');
                    break;
                }
                loadQueuedRuntimePaths();
                while (symbolQueue.length) {
                    const {symbol,path}=symbolQueue.shift();
                    const entry=declarationEntry(path);
                    if (!entry || !entry.owned.supported) {
                        unresolved[owner].push('reachable PHP declaration source is unresolved: '+path+'.');continue;
                    }
                    const unit=entry.owned.units.find(item=>item.symbol===symbol);
                    if (!unit) continue;
                    for (const reference of unit.references) addReference(reference,path,symbol);
                    for (const call of entry.parsed.dynamicCalls) {
                        if (phpInnermostUnit(entry.owned.units,call.tokenIndex)?.symbol!==unit.symbol) continue;
                        if (call.name==='loadDependencies' && call.module) visitDynamicModule(call.module,path);
                    }
                }
                refreshReachableByPath();
                callbackProof=createCapacityCallbackProof(declarationsByPath,reachableByPath,
                    content=>phpTokens(content)?.map(token=>token.value)??null);
                parameterProof=createCapacityParameterProof(declarationsByPath,symbolEdges,
                    content=>phpTokens(content));
                migrationProof=createCapacityMigrationProof(declarationsByPath,symbolEdges,
                    content=>phpTokens(content));
                propertyProof=createCapacityPropertyProof(declarationsByPath,symbolEdges,
                    content=>phpTokens(content));
                scanRuntimeBoundaries();
            }
            refreshReachableByPath();
            scanRuntimeBoundaries(true);
            unresolved[owner].push(...new Set(boundaryReasons));
            for (const [symbol,owners] of effectiveSymbols) {
                const loaded=[...owners].filter(path=>paths.has(path));
                if (loaded.length>1) unresolved[owner].push('duplicate loaded PHP symbol ownership: '+symbol+'.');
            }
            const functionObserverEvidence=[];
            const unobservableFunctions=boundaryReasons.length===0
                ? phpUnobservableFunctionSymbols(declarationsByPath,reachableByPath,
                    functionObserverProofs,effectiveSymbols,functionObserverEvidence)
                : new Set();
            for (const evidence of functionObserverEvidence) analysisEvidence[owner].push({
                path:evidence.path,evidence:[evidence.detail],
            });
            for (const [path,entry] of declarationsByPath) {
                if ((!paths.has(path) && !workload.has(path)) || !path.startsWith('app/')) continue;
                const reachable=reachableByPath.get(path) ?? noReachableSymbols;
                let projection=null;
                try {
                    projection=projectPhpDeclarations(entry.content,reachable,ownerModuleNames,
                        entry.parsed,entry.owned,unobservableFunctions);
                } catch (error) {
                    unresolved[owner].push('PHP projection failed for '+path+': '
                        +(error instanceof Error?error.message:String(error)));
                }
                if (projection) declarationProjections.set(path,projection);
                projections.set(path,projection??{source:entry.content,identity:entry.content,evidence:[
                    'complete immutable PHP bytes retained because declaration projection was unsupported or contained indirect calls',
                ]});
            }
            if (queue.length>MAX_RUNTIME_SYMBOL_FILES) unresolved[owner].push(
                'resolved PHP runtime dependency closure exceeds its bounded path count.');
            if (treePaths instanceof Set) {
                for (const path of paths) if (!treePaths.has(path)) {
                    unresolved[owner].push('runtime module path is absent from immutable tree: '+path);
                }
            }
            const roots=new Set([...workload,...SHARED_RUNTIME_PATHS,
                ...[...ownerModuleNames].flatMap(name=>plan.modules[name].files)]);
            const canonicalPlan=hasCanonicalRuntimePlan(plan,closures.registered);
            // The proven literal plan is data, and its actual loading consumers
            // have their own binding roots, source edges and module order.
            const loadObservers=new Map(declarationsByPath);
            if (canonicalPlan) loadObservers.delete('app/runtime/modules.php');
            const omittedLoads=typeof loadProof.mode==='function' && unresolved[owner].length===0
                ? projectOwnerPhpLoads({entries:declarationsByPath,paths,edges:sourceEdges[owner],
                    reachable:reachableByPath,symbols:effectiveSymbols,roots,
                    projections:declarationProjections,unobservableFunctions,loadObservers,
                    mode:loadProof.mode,isolatedStartup:loadProof.isolatedStartup===true},
                    phpTokens,runtimeStaticEdges,phpInnermostUnit)
                : new Map();
            const effectivePaths=new Set([...paths].filter(path=>!omittedLoads.has(path)));
            const modules=[...ownerModuleNames]
                .sort().map(name=>({name,depends:[...plan.modules[name].depends],
                    files:plan.modules[name].files.filter(path=>paths.has(path))}));
            const moduleNames=new Set(modules.map(module=>module.name));
            const routePattern=owner==='export'
                ? /(?:^|_)export(?:_|$)/i : /(?:archive|maintenance|cron)/i;
            const uniqueEdges=new Map(sourceEdges[owner]
                .filter(edge=>!omittedLoads.has(edge.from) && !omittedLoads.has(edge.to))
                .map(edge=>[edge.from+'\0'+edge.to+'\0'+edge.kind,edge]));
            const effectivePlan={schema_version:plan.schema_version,
                route_modules:Object.fromEntries(Object.entries(plan.route_modules ?? {})
                    .filter(([route,module])=>moduleNames.has(module) && routePattern.test(route))),
                file_order:plan.file_order.filter(path=>effectivePaths.has(path)),modules,
                sharedRuntimeFiles:SHARED_RUNTIME_PATHS.filter(path=>paths.has(path)),
                sourceEdges:[...uniqueEdges.values()].sort((a,b)=>a.from.localeCompare(b.from)
                    || a.to.localeCompare(b.to) || a.kind.localeCompare(b.kind))};
            inventory[owner]={paths:effectivePaths,omittedLoads,unresolvedReasons:[...new Set(unresolved[owner])].sort(),
                modulePlan:effectivePlan,projections,reachableSymbols,symbolEdges,callbackEvidence,
                analysisEvidence:analysisEvidence[owner],canonicalPlan,
                routeKeys:Object.keys(plan.route_modules).sort()};
        }
        return {...inventory,symbolIndex:symbolInventory??new Map()};
    } catch (error) {
        const reason=error instanceof Error ? error.message : String(error);
        return {
            archive:{paths:new Set(),unresolvedReasons:[reason],modulePlan:null,projections:new Map(),reachableSymbols:new Map(),symbolEdges:[],callbackEvidence:[]},
            export:{paths:new Set(),unresolvedReasons:[reason],modulePlan:null,projections:new Map(),reachableSymbols:new Map(),symbolEdges:[],callbackEvidence:[]},
            symbolIndex:new Map(),
        };
    }
}

/** Recognize graph-owned production roots for the complete log-export worker.
 * @param {string} path Runtime plan repository path.
 * @returns {boolean} Whether the path is an explicit log-export worker module.
 */
function isExportWorkerPath(path) {
    return /^app\/(?:models|services)\/admin_log_export(?:_|s)[^/]*\.php$/.test(path);
}

/** Tokenize a complete PHP source file without evaluating it.
 * Strings and bounded heredocs are opaque tokens. Backticks are refused.
 * @param {string} source Complete PHP source bytes decoded as UTF-8.
 * @returns {Array<{value:string,start:number,end:number}>|null} Significant PHP tokens and byte offsets, or null for unsupported PHP.
 */
function phpTokens(source) {
    if (typeof source!=='string' || source.length>MAX_PLAN_BYTES
        || !source.startsWith('<?php')) return null;
    if (PHP_RUNTIME_TOKEN_CACHE.has(source)) {
        const cached=PHP_RUNTIME_TOKEN_CACHE.get(source);
        PHP_RUNTIME_TOKEN_CACHE.delete(source);
        PHP_RUNTIME_TOKEN_CACHE.set(source,cached);
        return cached;
    }
    const tokens=[];
    const whitespace=/\s+/y;
    const lineCommentEnd=/\r\n?|\n|\?>/g;
    const identifier=/[A-Za-z_][A-Za-z0-9_]*/y;
    const number=/(?:0[xX][0-9A-Fa-f]+|\d+(?:\.\d+)?)/y;
    const operator=/(?:===|!==|=>|::|->|\?->|==|!=|<=|>=|\+\+|--|&&|\|\||\?\?=|\?\?|\.\.\.)/y;
    let php=true;
    for (let offset=5;offset<source.length;) {
        if (php && source.startsWith('?>',offset)) { php=false;offset+=2;continue; }
        if (!php) {
            const opening=source.indexOf('<?php',offset);
            const shortTag=source.indexOf('<?',offset);
            if (shortTag>=0 && (opening<0 || shortTag<opening)) {
                if (!source.startsWith('<?=',shortTag)) return null;
                php=true;offset=shortTag+3;continue;
            }
            if (opening<0) break;
            php=true;offset=opening+5;continue;
        }
        whitespace.lastIndex=offset;
        const whitespaceMatch=whitespace.exec(source);
        if (whitespaceMatch) { offset=whitespace.lastIndex;continue; }
        if (source.startsWith('//',offset) || source[offset]==='#' && !source.startsWith('#[',offset)) {
            // PHP's single-line comments end at a closing PHP tag as well as a newline.
            lineCommentEnd.lastIndex=offset;
            const end=lineCommentEnd.exec(source);
            offset=!end ? source.length : end[0]==='?>' ? end.index : lineCommentEnd.lastIndex;
            continue;
        }
        if (source.startsWith('/*',offset)) {
            const end=source.indexOf('*/',offset+2);
            if (end<0) return null;
            offset=end+2;continue;
        }
        if (source.startsWith('<<<',offset)) {
            const opener=/^<<<[ \t]*(?:(['"])([A-Za-z_][A-Za-z0-9_]*)\1|([A-Za-z_][A-Za-z0-9_]*))[\t ]*\r?\n/.exec(source.slice(offset));
            if (!opener) return null;
            const marker=opener[2]??opener[3];
            const contentStart=offset+opener[0].length;
            const close=new RegExp(`^[\\t ]*${marker}(?=[;,)]|[\\t ]*$)`, 'm');
            const closing=close.exec(source.slice(contentStart));
            if (!closing) return null;
            const markerStart=contentStart+closing.index+closing[0].lastIndexOf(marker);
            tokens.push({value:source.slice(offset,markerStart+marker.length),start:offset,end:markerStart+marker.length});
            offset=markerStart+marker.length;
            continue;
        }
        if (source[offset]==='`') return null;
        const quote=source[offset];
        if (quote==='\'' || quote==='"') {
            let cursor=offset+1,closed=false;
            while (cursor<source.length) {
                if (source[cursor]==='\\') { cursor+=2;continue; }
                if (source[cursor]===quote) { cursor++;closed=true;break; }
                cursor++;
            }
            if (!closed) return null;
            tokens.push({value:source.slice(offset,cursor),start:offset,end:cursor});offset=cursor;continue;
        }
        identifier.lastIndex=offset;number.lastIndex=offset;operator.lastIndex=offset;
        const token=(identifier.exec(source)??number.exec(source)??operator.exec(source))?.[0]??source[offset];
        tokens.push({value:token,start:offset,end:offset+token.length});offset+=token.length;
        if (tokens.length>MAX_LITERAL_NODES) return null;
    }
    const sourceBytes=Buffer.byteLength(source,'utf8');
    if (sourceBytes<=MAX_RUNTIME_TOKEN_CACHE_BYTES) {
        while (PHP_RUNTIME_TOKEN_CACHE.size>=MAX_RUNTIME_TOKEN_CACHE_ENTRIES
            || phpRuntimeTokenCacheBytes+sourceBytes>MAX_RUNTIME_TOKEN_CACHE_BYTES) {
            const oldest=PHP_RUNTIME_TOKEN_CACHE.keys().next().value;
            if (oldest===undefined) break;
            phpRuntimeTokenCacheBytes-=Buffer.byteLength(oldest,'utf8');
            PHP_RUNTIME_TOKEN_CACHE.delete(oldest);
        }
        PHP_RUNTIME_TOKEN_CACHE.set(source,tokens);
        phpRuntimeTokenCacheBytes+=sourceBytes;
    }
    return tokens;
}

/** Return the cached token values for one immutable PHP token array.
 * @param {Array<{value:string,start:number,end:number}>} tokens Offset-preserving token records.
 * @returns {string[]} Token values without allocating a new array after the first request.
 */
function phpTokenValues(tokens) {
    let values=PHP_TOKEN_VALUES_CACHE.get(tokens);
    if (!values) {
        values=tokens.map(token=>token.value);
        PHP_TOKEN_VALUES_CACHE.set(tokens,values);
    }
    return values;
}

/** Expose the bounded PHP token stream for sibling capacity policy owners.
 * @param {string} source Complete PHP source bytes.
 * @returns {Array<{value:string,start:number,end:number}>|null} Opaque strings and offset-preserving tokens, or null for unsupported PHP.
 */
export function phpCapacityTokens(source) {
    return phpTokens(source);
}

/** Keep only PHP effects outside named function bodies for presentation isolation.
 * @param {string} source Complete PHP view source bytes.
 * @returns {string[]|null} Ordered PHP side-effect tokens, or null when source syntax is unsupported.
 */
function phpTopLevelEffects(source) {
    const tokens=phpTokens(source)?.map(token=>token.value);
    if (!tokens) return null;
    const effects=[];
    for (let index=0,depth=0;index<tokens.length;) {
        if (tokens[index]==='function' && tokens[index-1]!=='use'
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+1]??'')) {
            let openParen=-1,closeParen=-1,parenDepth=0;
            for (let cursor=index+2;cursor<tokens.length;cursor++) {
                if (tokens[cursor]==='(') { if (openParen<0) openParen=cursor;parenDepth++; }
                else if (tokens[cursor]===')' && openParen>=0 && --parenDepth===0) {
                    closeParen=cursor;break;
                }
            }
            let bodyOpen=-1;
            for (let cursor=closeParen+1;closeParen>=0 && cursor<tokens.length;cursor++) {
                if (tokens[cursor]==='{') { bodyOpen=cursor;break; }
                if (tokens[cursor]===';') break;
            }
            const bodyClose=bodyOpen<0?-1:matchingBrace(tokens,bodyOpen);
            if (bodyClose>=0) { index=bodyClose+1;continue; }
            return null;
        }
        const token=tokens[index++];
        if (token==='{') depth++;
        else if (token==='}') depth--;
        effects.push(token);
    }
    return effects;
}

/** Prove content that is recognizably a standalone deployment request and response.
 * @param {string} source Complete immutable PHP entrypoint blob.
 * @param {string} path Canonical root path for literal include resolution.
 * @returns {boolean} Whether a bounded request reads browser input and emits its own document.
 */
export function isStandaloneDeploymentPage(source,path) {
    const tokens=phpTokens(source);
    if (!tokens || tokens.slice(0,7).map(token=>token.value).join(' ')!=='declare ( strict_types = 1 ) ;') {
        return false;
    }
    const boundary=/\?>\s*<!doctype\s+html\b/i.exec(source);
    if (!boundary || tokens.some(token=>token.start<=boundary.index && token.end>boundary.index)
        || !/<\/html>\s*$/i.test(source)) return false;
    const startup=phpTopLevelEffects(source.slice(0,boundary.index));
    return startup!==null && startup.some((token,index)=>token==='$' && startup[index+1]==='_SERVER'
        && startup[index+2]==='[' && /^['"]REQUEST_METHOD['"]$/.test(startup[index+3] ?? ''))
        && runtimeStaticEdges(source,path).unresolved.length===0;
}

/** Prove that a checkout helper loads bootstrap only from the validated disposable root.
 * @param {string} source Complete checkout-side PHP helper or workload.
 * @returns {boolean} Whether the only literal bootstrap include uses the validated temporary root.
 */
export function fixtureOnlyBootstrap(source) {
    const tokens=phpTokens(source)?.map(token=>token.value) ?? [];
    const bootstraps=tokens.flatMap((token,index)=>/^['"]\/app\/bootstrap_full\.php['"]$/.test(token)?[index]:[]);
    if (bootstraps.length!==1) return false;
    const target=bootstraps[0],root=tokens[target-2];
    if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(root ?? '') || tokens[target-3]!=='$' || tokens[target-1]!=='.'
        || !['require','require_once'].includes(tokens[target-4]) || tokens[target+1]!==';') return false;
    const {units,supported}=phpDeclarationUnits(source);
    if (!supported) return false;
    const unit=phpInnermostUnit(units,target);
    const active=tokens.slice(0,target-4).filter((token,index)=>phpInnermostUnit(units,index)===unit);
    const statements=active.join(' ');
    const variable=String.raw`\$ ${root}`;
    const assignment=new RegExp(variable+String.raw` = `,'g');
    if ([...statements.matchAll(assignment)].length!==1) return false;
    const validated=new RegExp(variable+String.raw` = validateFixture \( (?:\( string \) )?(?:getenv \( '|\( \$ argv)`);
    const guard=new RegExp(String.raw`\bvalidateFixture \( `+variable+String.raw` , \$ token \) ;`);
    const fromEnvironment=new RegExp(variable+String.raw` = \( string \) getenv \( 'GALLERY_WORKFLOW_FIXTURE' \) ;`);
    if (!validated.test(statements) && !(fromEnvironment.test(statements) && guard.test(statements))) return false;
    return active.every((token,index)=>{
        if (token!=='$' || active[index+1]!==root) return true;
        if (active[index+2]==='=') return true;
        if (active[index-1]==='(' && ['validateFixture','fixtureDatabase'].includes(active[index-2])
            && active[index+2]===',') return true;
        return active[index+2]==='.' && active[index+3]==='DIRECTORY_SEPARATOR';
    });
}

/** Prove one source has only named declarations and no inline output or executable top-level statements.
 * @param {string} source Complete standalone PHP source.
 * @returns {boolean} Whether loading the file cannot execute unreviewed effects.
 */
function isDeclarationOnlyPhp(source) {
    return source.startsWith('<?php') && !source.includes('?>')
        && phpTopLevelEffects(source)?.length===0;
}

/** Prove a PHP file's named declarations have one unambiguous immutable owner.
 * @param {string} source Complete PHP source bytes.
 * @param {string} path Repository path declaring symbols.
 * @param {Map<string,Set<string>>|undefined} symbols Immutable qualified symbol index.
 * @returns {boolean} Whether every declaration resolves only to this path.
 */
function hasUnambiguousPhpDeclarations(source,path,symbols) {
    if (!(symbols instanceof Map)) return false;
    const parsed=phpRuntimeSymbols(source);
    if (parsed.unresolved.length>0) return false;
    for (const symbol of [...parsed.functions,...parsed.classes]) {
        const owners=symbols.get(symbol);
        if (!(owners instanceof Set) || [...owners].some(owner=>owner!==path)) return false;
    }
    return true;
}

/** Prove both PHP catalogs contain only a returned dictionary of literal strings.
 * @param {string|null} source Immutable regular PHP blob or absent evidence.
 * @returns {boolean} Whether the catalog declares static data only.
 */
function isLiteralPhpCatalog(source) {
    const tokens=phpTokens(source)?.map(token=>token.value);
    if (!tokens || tokens[0]!=='return' || tokens[1]!=='['
        || tokens.at(-2)!==']' || tokens.at(-1)!==';') return false;
    const literal=value=>value?.startsWith("'") || value?.startsWith('"') && !value.includes('$');
    const last=tokens.length-2;
    for (let index=2;index<last;) {
        if (!literal(tokens[index]) || tokens[index+1]!=='=>') return false;
        index+=2;
        for (;;) {
            if (!literal(tokens[index])) return false;
            index++;
            if (tokens[index]!=='.') break;
            index++;
        }
        if (index===last) return true;
        if (tokens[index]!==',') return false;
        index++;
    }
    return true;
}

/** Decode one non-interpolated PHP single- or double-quoted string literal.
 * @param {string} literal Tokenized PHP string token.
 * @returns {string|null} Exact runtime value, or null for unsupported escapes.
 */
function decodePhpCatalogString(literal) {
    const quote=literal[0];
    if ((quote!=="'" && quote!=='"') || literal.at(-1)!==quote || literal.includes('$')) return null;
    const body=literal.slice(1,-1);
    if (quote==="'") {
        let value='';
        for (let index=0;index<body.length;index++) {
            if (body[index]==='\\' && ["'",'\\'].includes(body[index+1])) value+=body[++index];
            else value+=body[index];
        }
        return value;
    }
    let value='';
    for (let index=0;index<body.length;index++) {
        const char=body[index];
        if (char!=='\\') { value+=char;continue; }
        const next=body[++index];
        if (next===undefined) return null;
        const simple={n:'\n',r:'\r',t:'\t',v:'\v',e:'\x1b',f:'\f','\\':'\\','"':'"','$':'$'};
        if (Object.hasOwn(simple,next)) { value+=simple[next];continue; }
        const hex=/^x([0-9A-Fa-f]{1,2})/.exec(body.slice(index));
        if (hex) {
            const byte=parseInt(hex[1],16);
            if (byte>0x7f) return null;
            value+=String.fromCharCode(byte);index+=hex[0].length-1;continue;
        }
        const octal=/^([0-7]{1,3})/.exec(body.slice(index));
        if (octal) {
            const byte=parseInt(octal[1],8);
            if (byte>0x7f) return null;
            value+=String.fromCharCode(byte);index+=octal[1].length-1;continue;
        }
        const unicode=/^u\{([0-9A-Fa-f]+)\}/.exec(body.slice(index));
        if (unicode) {
            const point=parseInt(unicode[1],16);
            if (point>0x10ffff || point>=0xd800 && point<=0xdfff) return null;
            value+=String.fromCodePoint(point);index+=unicode[0].length-1;continue;
        }
        if (next==='u') return null;
        value+='\\'+next;
    }
    return value;
}

/** Read a PHP catalog only when it is a returned dictionary of inert string literals.
 * @param {string|null} source Immutable regular PHP catalog bytes, or null when absent.
 * @returns {Record<string,string>|null} Decoded PHP array semantics, or null when the source is executable or unsupported.
 */
export function readLiteralPhpCatalog(source) {
    const tokens=phpTokens(source)?.map(token=>token.value);
    if (!tokens || !isLiteralPhpCatalog(source)) return null;
    const catalogEntries=[];
    const end=tokens.length-2;
    for (let index=2;index<end;) {
        const key=decodePhpCatalogString(tokens[index++]);
        if (key===null || tokens[index++]!=='=>') return null;
        let value='';
        for (;;) {
            const part=decodePhpCatalogString(tokens[index++]);
            if (part===null) return null;
            value+=part;
            if (index===end || tokens[index]!=='.') break;
            index++;
        }
        catalogEntries.push([key,value]);
        if (index===end) break;
        if (tokens[index++]!==',') return null;
    }
    return Object.fromEntries(catalogEntries);
}

/** Recognize inert trivia or a literal display string in a registered PHP file.
 * @param {string|null} before Prior regular blob or absent evidence.
 * @param {string|null} after Candidate regular blob or absent evidence.
 * @returns {boolean} Whether tokens only change a literal echoed inside a function.
 */
function isIsolatedPresentationEdit(before,after) {
    const previous=phpTokens(before),candidate=phpTokens(after);
    if (!previous || !candidate || previous.length!==candidate.length) return false;
    let depth=0,functionDepth=0,awaitingBody=false;
    return previous.every(({value},index)=>{
        if (value==='function' && previous[index-1]?.value!=='use') awaitingBody=true;
        if (value===';') awaitingBody=false;
        if (value==='{') {
            depth++;
            if (awaitingBody && functionDepth===0) functionDepth=depth;
            awaitingBody=false;
        } else if (value==='}') {
            if (depth===functionDepth) functionDepth=0;
            depth--;
        }
        const replacement=candidate[index].value;
        return value===replacement || functionDepth>0 && previous[index-1]?.value==='echo'
            && previous[index+1]?.value===';' && value.startsWith("'") && replacement.startsWith("'");
    });
}

/** Prove a single canonical numeric CMS_VERSION replacement and byte identity elsewhere.
 * @param {string} before Prior regular PHP blob.
 * @param {string} after Candidate regular PHP blob.
 * @returns {boolean} Whether only one canonical version literal changed.
 */
function isVersionOnlyChange(before,after) {
    if (![before,after].every(source=>source.startsWith('<?php')
        && source.indexOf('<?',5)<0 && !source.includes('?>'))) return false;
    const definition=/\bconst\s+CMS_VERSION\s*=\s*'((?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*))'/g;
    const oldMatches=[...before.matchAll(definition)],newMatches=[...after.matchAll(definition)];
    if (oldMatches.length!==1 || newMatches.length!==1) return false;
    const oldMatch=oldMatches[0],newMatch=newMatches[0];
    const oldTokens=phpTokens(before),newTokens=phpTokens(after);
    if (!oldTokens || !newTokens
        || !isCodeVersionDeclaration(oldTokens,oldMatch.index,oldMatch[1])
        || !isCodeVersionDeclaration(newTokens,newMatch.index,newMatch[1])) return false;
    const oldStart=oldMatch.index+oldMatch[0].indexOf("'");
    const newStart=newMatch.index+newMatch[0].indexOf("'");
    const oldEnd=oldMatch.index+oldMatch[0].length,newEnd=newMatch.index+newMatch[0].length;
    return before.slice(0,oldStart)===after.slice(0,newStart)
        && before.slice(oldEnd)===after.slice(newEnd) && oldMatch[1]!==newMatch[1];
}

/** Confirm a canonical version regex hit is actual PHP declaration syntax.
 * @param {Array<{value:string,start:number,end:number}>} tokens Significant PHP tokens.
 * @param {number} offset Source offset of the regex hit.
 * @param {string} version Canonical dotted numeric release.
 * @returns {boolean} Whether exactly one tokenized const declaration matches.
 */
function isCodeVersionDeclaration(tokens,offset,version) {
    const matches=[];
    for (let index=0;index<tokens.length-3;index++) {
        if (tokens[index].value==='const' && tokens[index+1].value==='CMS_VERSION'
            && tokens[index+2].value==='=' && tokens[index+3].value==="'"+version+"'") {
            matches.push(tokens[index]);
        }
    }
    return matches.length===1 && matches[0].start===offset;
}

/** Prove one safe literal task-to-Admin-URL arm and its attached docblock edit.
 * @param {string} before Prior controller blob.
 * @param {string} after Candidate controller blob.
 * @returns {boolean} Whether only one safe Admin route arm was inserted.
 */
function isLogNavigationArmAddition(before,after) {
    const oldFunction=locateNamedFunction(before,'admin_cron_settings_url');
    const newFunction=locateNamedFunction(after,'admin_cron_settings_url');
    if (!oldFunction || !newFunction) return false;
    const oldNormalized=before.slice(0,oldFunction.doc.start)+'/** DOCBLOCK */'+before.slice(oldFunction.doc.end);
    const newNormalized=after.slice(0,newFunction.doc.start)+'/** DOCBLOCK */'+after.slice(newFunction.doc.end);
    const oldTokens=phpTokens(oldNormalized),newTokens=phpTokens(newNormalized);
    if (!oldTokens || !newTokens || newTokens.length<=oldTokens.length) return false;
    const oldValues=oldTokens.map(token=>token.value),newValues=newTokens.map(token=>token.value);
    let start=0;
    while (start<oldValues.length && oldValues[start]===newValues[start]) start++;
    const inserted=newTokens.slice(start,start+newTokens.length-oldTokens.length);
    if (oldValues.slice(start).join('\0')!==newValues.slice(start+inserted.length).join('\0')
        || inserted.length!==7 || !/^'[A-Za-z][A-Za-z0-9_]*'$/.test(inserted[0].value)
        || inserted[1].value!=='=>' || inserted[2].value!=='url_for' || inserted[3].value!=='('
        || !/^'admin_[A-Za-z0-9_]+'$/.test(inserted[4].value) || inserted[5].value!==')'
        || inserted[6].value!==',') return false;
    const functionIndex=oldValues.findIndex((token,index)=>token==='function'
        && oldValues[index+1]==='admin_cron_settings_url');
    const bodyStart=oldValues.indexOf('{',functionIndex+2);
    if (functionIndex<0 || bodyStart<0) return false;
    const bodyEnd=matchingBrace(oldValues,bodyStart);
    const matchIndex=oldValues.findIndex((token,index)=>index>bodyStart && index<bodyEnd && token==='match');
    if (bodyEnd<0 || matchIndex<0 || start<=bodyStart || start>=bodyEnd
        || oldValues[matchIndex-1]!=='return' || oldValues[matchIndex+1]!=='('
        || oldValues[matchIndex+2]!=='$' || oldValues[matchIndex+3]!=='task'
        || oldValues[matchIndex+4]!==')') return false;
    const matchOpen=findMatchOpen(oldValues,matchIndex,bodyEnd);
    if (matchOpen<0 || start<=matchOpen) return false;
    const oldMatchEnd=matchingBrace(oldValues,matchOpen);
    const newMatchEnd=matchingBrace(newValues,matchOpen);
    if (oldMatchEnd<0 || newMatchEnd<0 || start>oldMatchEnd) return false;
    let nesting=0;
    for (let index=matchOpen;index<start;index++) {
        if (oldValues[index]==='{') nesting++;
        if (oldValues[index]==='}') nesting--;
    }
    if (nesting!==1) return false;
    let priorComma=start-1;
    while (priorComma>matchOpen && oldValues[priorComma]!==',') priorComma--;
    if (oldValues[priorComma]!==',') return false;
    const followingNew=start+inserted.length;
    if (followingNew>=newTokens.length) return false;
    const oldGapStart=oldTokens[priorComma].end,oldGapEnd=oldTokens[start].start;
    const newGapStart=newTokens[priorComma].end,newGapEnd=newTokens[followingNew].start;
    const oldGap=oldNormalized.slice(oldGapStart,oldGapEnd);
    const newGap=newNormalized.slice(newGapStart,newGapEnd);
    const task=inserted[0].value.slice(1,-1),route=inserted[4].value.slice(1,-1);
    const armGap=new RegExp("^\\s*'"+task+"'\\s*=>\\s*url_for\\s*\\(\\s*'"+route+"'\\s*\\)\\s*,\\s*$");
    if (!/^\s*$/.test(oldGap) || !armGap.test(newGap)) return false;
    const marker='__CAPACITY_NAV_ARM__';
    const oldCompared=oldNormalized.slice(0,oldGapStart)+marker+oldNormalized.slice(oldGapEnd);
    const newCompared=newNormalized.slice(0,newGapStart)+marker+newNormalized.slice(newGapEnd);
    return oldCompared===newCompared;
}

/** Locate the PHPDoc attached directly to a named function declaration.
 * @param {string} source Complete PHP source bytes.
 * @param {number} declarationStart Source offset of the function token.
 * @returns {{start:number,end:number}|null} Attached docblock offsets.
 */
function attachedFunctionDocblock(source,declarationStart) {
    const prefix=source.slice(0,declarationStart);
    const end=prefix.trimEnd().length;
    if (prefix.slice(end-2,end)!=='*/') return null;
    const start=prefix.lastIndexOf('/**',end-2);
    if (start<0 || prefix.indexOf('*/',start)!==end-2) return null;
    return {start,end};
}

/** Locate a function and its directly attached PHPDoc without evaluating PHP.
 * @param {string} source Complete PHP source bytes.
 * @param {string} name Exact function name.
 * @returns {{tokens:Array<{value:string,start:number,end:number}>,index:number,doc:{start:number,end:number}}|null} Function token and attached documentation.
 */
function locateNamedFunction(source,name) {
    const tokens=phpTokens(source);
    if (!tokens) return null;
    const index=tokens.findIndex((token,position)=>token.value==='function'
        && tokens[position+1]?.value===name);
    if (index<0) return null;
    const doc=attachedFunctionDocblock(source,tokens[index].start);
    return doc?{tokens,index,doc}:null;
}

/** Find the closing brace paired with a tokenized opening brace.
 * @param {string[]} tokens Significant PHP tokens.
 * @param {number} opening Opening brace index.
 * @returns {number} Matching closing brace, or -1.
 */
function matchingBrace(tokens,opening) {
    let depth=0;
    for (let index=opening;index<tokens.length;index++) {
        if (tokens[index]==='{') depth++;
        else if (tokens[index]==='}' && --depth===0) return index;
    }
    return -1;
}

/** Find a match expression's opening brace after its balanced condition.
 * @param {string[]} tokens Significant PHP tokens.
 * @param {number} matchIndex `match` token index.
 * @param {number} limit End of containing function body.
 * @returns {number} Match arm brace index, or -1.
 */
function findMatchOpen(tokens,matchIndex,limit) {
    if (tokens[matchIndex+1]!=='(') return -1;
    let parens=0,close=-1;
    for (let index=matchIndex+1;index<limit;index++) {
        if (tokens[index]==='(') parens++;
        else if (tokens[index]===')' && --parens===0) { close=index;break; }
    }
    return close>=0 && tokens[close+1]==='{'?close+1:-1;
}

/** Normalize immutable Git blob adapter results while requiring regular PHP files.
 * @param {unknown} blob Adapter return value.
 * @returns {string|null} Source only for a regular PHP file with supported mode.
 */
function regularPhpBlob(blob) {
    if (typeof blob==='string') return blob;
    if (!blob || typeof blob!=='object' || typeof blob.content!=='string') return null;
    if (blob.type && blob.type!=='blob') return null;
    if (blob.mode && !['100644','100755'].includes(blob.mode)) return null;
    return blob.content;
}

/** Validate a canonical repository-relative path without filesystem access. @param {string} path Candidate path. @returns {boolean} Canonical path flag. */
function isCanonicalRepoPath(path) {
    return path.length>0 && !path.startsWith('/') && !path.includes('\\')
        && !path.split('/').some(part=>part==='' || part==='.' || part==='..');
}

/** Read PHP declaration symbols and statically named references from one source.
 * @param {string} source Complete PHP source bytes.
 * @returns {{namespace:string,aliases:Map<string,string>,functions:string[],classes:string[],references:Array<{name:string,kind:'function'|'class'|'method'|'this-method'|'this-property-method'|'factory-method'|'variable-method'|'expression-method',namespace:string,aliases:Map<string,string>,tokenIndex:number,receiver?:string,receiverStart?:number,receiverEnd?:number,methodName?:string,receiverFactory?:string,receiverMethod?:string}>,dynamicCalls:Array<{name:string,module:string|null,tokenIndex:number}>,unresolved:string[]}} PHP symbols and potential runtime edges.
 */
function phpRuntimeSymbols(source) {
    if (typeof source==='string' && PHP_RUNTIME_SYMBOL_CACHE.has(source)) {
        const cached=PHP_RUNTIME_SYMBOL_CACHE.get(source);
        PHP_RUNTIME_SYMBOL_CACHE.delete(source);
        PHP_RUNTIME_SYMBOL_CACHE.set(source,cached);
        return cached;
    }
    const cacheResult=result=>{
        if (typeof source!=='string') return result;
        const sourceBytes=Buffer.byteLength(source,'utf8');
        if (sourceBytes>MAX_RUNTIME_SYMBOL_CACHE_BYTES) return result;
        while (PHP_RUNTIME_SYMBOL_CACHE.size>=MAX_RUNTIME_SYMBOL_CACHE_ENTRIES
            || phpRuntimeSymbolCacheBytes+sourceBytes>MAX_RUNTIME_SYMBOL_CACHE_BYTES) {
            const oldest=PHP_RUNTIME_SYMBOL_CACHE.keys().next().value;
            if (oldest===undefined) break;
            phpRuntimeSymbolCacheBytes-=Buffer.byteLength(oldest,'utf8');
            PHP_RUNTIME_SYMBOL_CACHE.delete(oldest);
        }
        PHP_RUNTIME_SYMBOL_CACHE.set(source,result);
        phpRuntimeSymbolCacheBytes+=sourceBytes;
        return result;
    };
    const tokens=phpTokens(source)?.map(token=>token.value);
    const result={namespace:'',aliases:new Map(),functions:[],classes:[],references:[],dynamicCalls:[],unresolved:[]};
    if (!tokens) {
        result.unresolved.push('PHP symbol source uses unsupported or malformed syntax.');
        return cacheResult(result);
    }
    const classRanges=[];
    for (let cursor=0;cursor<tokens.length;cursor++) {
        if (!['class','interface','trait','enum'].includes(tokens[cursor])
            || tokens[cursor-1]==='new' || tokens[cursor-1]==='::') continue;
        const opening=tokens.indexOf('{',cursor+1);
        const closing=opening<0?-1:matchingBrace(tokens,opening);
        if (closing>=0) classRanges.push([opening,closing]);
    }
    const readName=start=>{
        let index=start,leading=false;
        if (tokens[index]==='\\') { leading=true;index++; }
        if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index]??'')) return null;
        const parts=[tokens[index++]];
        while (tokens[index]==='\\' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+1]??'')) {
            parts.push(tokens[index+1]);index+=2;
        }
        return {name:(leading?'\\':'')+parts.join('\\'),end:index};
    };
    let namespace='';
    for (let index=0;index<tokens.length;index++) {
        if (tokens[index]==='namespace'
            && !['$','->','?->','::'].includes(tokens[index-1])) {
            const parsed=readName(index+1);
            if (parsed && tokens[parsed.end]===';') {
                namespace=parsed.name.replace(/^\\/,'');
                index=parsed.end;
            } else if (tokens[index+1]===';') {
                namespace='';index++;
            } else {
                result.unresolved.push('PHP namespace block cannot be statically bounded.');
            }
            continue;
        }
        if (tokens[index]==='use') {
            if (tokens[index+1]!=='(' && classRanges.some(([opening,closing])=>index>opening && index<closing)) {
                result.unresolved.push('PHP trait composition cannot be statically bounded.');
                continue;
            }
            let end=index+1;
            while (end<tokens.length && tokens[end]!==';') end++;
            const row=tokens.slice(index+1,end);
            if (!row.includes('{') && !row.includes('}')) {
                const isFunction=row[0]==='function';
                const start=isFunction?1:0;
                const name=readName(index+1+start);
                if (name) {
                    const asIndex=tokens.indexOf('as',index+1+start);
                    const alias=asIndex>=0 && asIndex<end ? tokens[asIndex+1] : name.name.split('\\').at(-1);
                    if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(alias??'')) {
                        result.aliases.set(alias.toLowerCase(),name.name.replace(/^\\/,'').toLowerCase());
                    }
                    if (end<tokens.length) index=end;
                }
            }
            continue;
        }
        if (tokens[index]==='function') {
            if (tokens[index-1]==='use') continue;
            let cursor=index+1;
            if (tokens[cursor]==='&') cursor++;
            const name=readName(cursor);
            if (name && name.end===cursor+1) {
                const qualified=[namespace,name.name].filter(Boolean).join('\\');
                if (!classRanges.some(([opening,closing])=>index>opening && index<closing)) {
                    result.functions.push(qualified.toLowerCase());
                }
            }
            continue;
        }
        if (['class','interface','trait','enum'].includes(tokens[index])) {
            const name=readName(index+1);
            if (name && name.end===index+2 && tokens[index-1]!=='new') {
                const qualified=[namespace,name.name].filter(Boolean).join('\\');
                result.classes.push(qualified.toLowerCase());
            }
            continue;
        }
        if (tokens[index]==='$' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+1]??'')
            && tokens[index+2]==='(') {
            const argument=tokens[index+3]??'';
            const module=argument.length>=2 && (argument.startsWith("'") || argument.startsWith('"'))
                && argument.at(-1)===argument[0] ? argument.slice(1,-1) : null;
            result.dynamicCalls.push({name:tokens[index+1],module,tokenIndex:index});
            continue;
        }
        if (tokens[index]==='$' && tokens[index+1]==='this'
            && ['->','?->'].includes(tokens[index+2])
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+3]??'')
            && tokens[index+4]==='(') {
            result.references.push({name:tokens[index+3],kind:'this-method',namespace,
                aliases:new Map(result.aliases),tokenIndex:index+3});
            continue;
        }
        if (tokens[index]==='$' && tokens[index+1]==='this'
            && ['->','?->'].includes(tokens[index+2])
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+3]??'')
            && ['->','?->'].includes(tokens[index+4])
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+5]??'')
            && tokens[index+6]==='(') {
            result.references.push({name:tokens[index+5],kind:'this-property-method',
                property:tokens[index+3],namespace,aliases:new Map(result.aliases),tokenIndex:index+5});
            continue;
        }
        if (['->','?->'].includes(tokens[index-1])
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index-2]??'')
            && tokens[index-3]==='$' && tokens[index+1]==='('
            && tokens[index-2]!=='this') {
            result.references.push({name:tokens[index],kind:'variable-method',receiver:tokens[index-2],
                namespace,aliases:new Map(result.aliases),tokenIndex:index});
            continue;
        }
        if (['->','?->'].includes(tokens[index-1])
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index]??'')
            && tokens[index+1]==='(' && [')',']'].includes(tokens[index-2])) {
            const receiverEnd=index-1;
            const receiverStart=phpExpressionStartBeforeCall(tokens,receiverEnd);
            if (receiverStart>=0 && receiverStart<receiverEnd) {
                result.references.push({name:tokens[index],kind:'expression-method',
                    receiverStart,receiverEnd,namespace,
                    aliases:new Map(result.aliases),tokenIndex:index});
            } else result.dynamicCalls.push({name:'unbounded receiver for '+tokens[index],module:null,tokenIndex:index});
        }
        if (tokens[index]==='$' && ['->','?->','::'].includes(tokens[index-1])
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+1]??'')) {
            result.dynamicCalls.push({name:'dynamic member '+tokens[index+1],module:null,tokenIndex:index});
            continue;
        }
        if (tokens[index]==='new') {
            const name=readName(index+1);
            if (name && !['class'].includes(name.name)) {
                result.references.push({name:name.name,kind:'class',namespace,aliases:new Map(result.aliases),tokenIndex:index});
                index=name.end-1;
            }
            continue;
        }
        const parsed=readName(index);
        if (!parsed) continue;
        const previous=tokens[index-1]??'';
        const next=tokens[parsed.end]??'';
        if (next==='(' && !['function','new','->','?->','::','fn'].includes(previous)) {
            result.references.push({name:parsed.name,kind:'function',namespace,aliases:new Map(result.aliases),tokenIndex:index});
            index=parsed.end-1;
        } else if (next==='::' && !['new','extends','implements','instanceof'].includes(previous)) {
            const method=parsed.end+1;
            if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[method]??'') && tokens[method+1]==='(') {
                result.references.push({name:parsed.name+'::'+tokens[method],kind:'method',namespace,
                    aliases:new Map(result.aliases),tokenIndex:index});
                index=method;
            } else {
                result.references.push({name:parsed.name,kind:'class',namespace,aliases:new Map(result.aliases),tokenIndex:index});
                index=parsed.end-1;
            }
        }
    }
    result.namespace=namespace;
    return cacheResult(result);
}

/** Cache immutable declaration ownership by its exact PHP symbol-parse object.
 * Type: WeakMap<object,object>. Units: parsed declaration graphs.
 * Scope: one classifier process; keys are bounded by the symbol parse cache.
 * Consumers: phpDeclarationUnits. Rationale: reuse ownership across archive/export trees.
 */
const PHP_DECLARATION_UNIT_CACHE=new WeakMap();

/** Reuse immutable declaration ownership for an exact cached PHP symbol parse.
 * @param {string} source Exact immutable PHP source bytes.
 * @param {ReturnType<typeof phpRuntimeSymbols>} [parsed] Existing cached symbol parse.
 * @returns {ReturnType<typeof buildPhpDeclarationUnits>} Shared immutable declaration ownership.
 */
function phpDeclarationUnits(source,parsed=phpRuntimeSymbols(source)) {
    if (parsed && PHP_DECLARATION_UNIT_CACHE.has(parsed)) return PHP_DECLARATION_UNIT_CACHE.get(parsed);
    const result=buildPhpDeclarationUnits(source,parsed);
    if (parsed && result.supported) PHP_DECLARATION_UNIT_CACHE.set(parsed,result);
    return result;
}

/** Build declaration units once from a cached token/symbol parse.
 * @param {string} source Exact immutable PHP source bytes.
 * @param {ReturnType<typeof phpRuntimeSymbols>} parsed Existing immutable symbol parse.
 * @returns {{units:Array<{symbol:string,kind:'function'|'class',start:number,end:number,bodyStart:number,bodyEnd:number,tokenStart:number,tokenEnd:number,references:Array<object>}>,topLevelReferences:Array<object>,supported:boolean}} Declaration ownership and source ranges.
 */
function buildPhpDeclarationUnits(source,parsed) {
    const raw=phpTokens(source);
    if (!raw) return {units:[],topLevelReferences:[],supported:false};
    const tokens=raw.map(token=>token.value),units=[];
    const classRanges=[];
    const bodyFor=(index,cursor)=>{
        let open=-1,depth=0;
        for (let probe=cursor+1;probe<tokens.length;probe++) {
            if (tokens[probe]==='(') depth++;
            else if (tokens[probe]===')') depth--;
            else if (tokens[probe]==='{' && depth===0) { open=probe;break; }
            else if (tokens[probe]===';' && depth===0) break;
        }
        const close=open<0?-1:matchingBrace(tokens,open);
        return close<0?null:{open,close};
    };
    let classIndex=0;
    for (let index=0;index<tokens.length;index++) {
        if (!['class','interface','trait','enum'].includes(tokens[index]) || tokens[index-1]==='::') continue;
        if (tokens[index-1]==='new') {
            const body=bodyFor(index,index);
            if (!body) return {units:[],topLevelReferences:[],supported:false};
            classRanges.push({start:index,end:body.close,unit:null});continue;
        }
        let cursor=index+1;
        if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[cursor]??'')) continue;
        const name=parsed.classes[classIndex++],body=bodyFor(index,cursor);
        if (!name || !body) return {units:[],topLevelReferences:[],supported:false};
        const unit={symbol:name,kind:'class',start:raw[index].start,end:raw[body.close].end,
            bodyStart:raw[body.open].start,bodyEnd:raw[body.close].start,
            bodyTokenStart:body.open,tokenStart:index,tokenEnd:body.close,references:[]};
        units.push(unit);classRanges.push({start:index,end:body.close,unit});
    }
    let functionIndex=0;
    for (let index=0;index<tokens.length;index++) {
        if (tokens[index]!=='function' || tokens[index-1]==='use') continue;
        let cursor=index+1;
        if (tokens[cursor]==='&') cursor++;
        if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[cursor]??'')) continue;
        const parent=classRanges.find(range=>index>range.start && index<range.end);
        if (parent && !parent.unit) continue;
        const body=bodyFor(index,cursor);
        if (!body) return {units:[],topLevelReferences:[],supported:false};
        const method=Boolean(parent);
        const name=method
            ? parent.unit.symbol+'::'+tokens[cursor].toLowerCase()
            : parsed.functions[functionIndex++];
        if (!name) return {units:[],topLevelReferences:[],supported:false};
        units.push({symbol:name,kind:method?'method':'function',classSymbol:method?parent.unit.symbol:null,
            start:raw[index].start,end:raw[body.close].end,bodyStart:raw[body.open].start,
            bodyEnd:raw[body.close].start,bodyTokenStart:body.open,
            tokenStart:index,tokenEnd:body.close,references:[]});
    }
    const topLevelReferences=[];
    for (const reference of parsed.references) {
        const index=reference.tokenIndex;
        const owner=phpInnermostUnit(units,index);
        const lateStatic=reference.kind==='method' && reference.name.toLowerCase().startsWith('static::');
        if (owner?.kind==='method' && (reference.kind==='this-method' || lateStatic)) {
            const name=lateStatic?reference.name.slice('static::'.length):reference.name;
            owner.references.push({...reference,kind:'method',methodName:name,virtualReceiver:owner.classSymbol});
        } else if (owner?.kind==='method' && reference.kind==='this-property-method') {
            const classUnit=units.find(unit=>unit.kind==='class' && unit.symbol===owner.classSymbol);
            const type=classUnit?phpClassPropertyType(tokens,units,classUnit,reference.property):null;
            owner.references.push(type
                ? {...reference,kind:'method',methodName:reference.name,virtualReceiver:phpCanonicalType(type,reference)}
                : reference);
        } else if (owner?.kind==='method' && index<owner.bodyTokenStart) {
            const classUnit=units.find(unit=>unit.kind==='class' && unit.symbol===owner.classSymbol);
            classUnit?.references.push(reference);
        } else if (owner) owner.references.push(reference);
        else topLevelReferences.push(reference);
    }
    if (new Set(units.map(unit=>unit.symbol)).size!==units.length) {
        return {units:[],topLevelReferences:[],supported:false};
    }
    for (const outer of units) for (const inner of units) {
        if (outer!==inner && inner.start>outer.start && inner.end<outer.end) {
            if (outer.kind==='class' && inner.kind==='method'
                && inner.classSymbol===outer.symbol) continue;
            return {units:[],topLevelReferences:[],supported:false};
        }
    }
    return {units:units.map(({symbol,kind,classSymbol,start,end,bodyStart,bodyEnd,bodyTokenStart,tokenStart,tokenEnd,references})=>({symbol,kind,classSymbol,start,end,bodyStart,bodyEnd,bodyTokenStart,tokenStart,tokenEnd,references})),
        topLevelReferences,supported:parsed.unresolved.length===0};
}

/** Return the narrowest named declaration enclosing one original token index.
 * @param {Array<{symbol:string,tokenStart:number,tokenEnd:number}>} units Parsed PHP declaration ranges.
 * @param {number} tokenIndex Original token index to own.
 * @returns {object|undefined} Innermost function/method/class or undefined for top-level code.
 */
function phpInnermostUnit(units,tokenIndex) {
    let owner;
    let span=Infinity;
    for (const unit of units) {
        if (tokenIndex<=unit.tokenStart || tokenIndex>=unit.tokenEnd) continue;
        const length=unit.tokenEnd-unit.tokenStart;
        if (length>=span) continue;
        owner=unit;
        span=length;
    }
    return owner;
}

/** Find the innermost anonymous function or arrow closure owning one token.
 * @param {string} source Complete immutable PHP source bytes.
 * @param {number} tokenIndex Original token index to own.
 * @returns {object|undefined} Synthetic closure range for parameter/local type inference.
 */
function phpAnonymousCallableScope(source,tokenIndex) {
    const raw=phpTokens(source);
    if (!raw) return undefined;
    let index=PHP_ANONYMOUS_SCOPE_CACHE.get(raw);
    if (!index) {
        const tokens=phpTokenValues(raw);
        const ranges=[];
        for (let index=0;index<tokens.length;index++) {
        const arrow=tokens[index]==='fn';
        if (!arrow && tokens[index]!=='function') continue;
        let open=index+1;
        if (!arrow && tokens[open]==='&') open++;
        if (!arrow && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[open]??'')) continue;
        if (tokens[open]!=='(') continue;
        const close=phpMatchingParen(tokens,open,tokens.length);
        if (close<0) continue;
        let body=close+1;
        if (arrow) {
            while (body<tokens.length && tokens[body]!=='=>') {
                if ([';','{'].includes(tokens[body])) break;
                body++;
            }
            if (tokens[body]!=='=>') continue;
            let end=body+1,paren=0,bracket=0,brace=0;
            for (;end<tokens.length;end++) {
                const value=tokens[end];
                if (value==='(') paren++;
                else if (value===')') { if (paren===0) break;paren--; }
                else if (value==='[') bracket++;
                else if (value===']') { if (bracket===0) break;bracket--; }
                else if (value==='{') brace++;
                else if (value==='}') { if (brace===0) break;brace--; }
                else if ((value===',' || value===';') && paren===0 && bracket===0 && brace===0) break;
            }
            ranges.push({symbol:'<closure@'+index+'>',kind:'closure',
                tokenStart:index,tokenEnd:end,bodyTokenStart:body});
            continue;
        }
        while (body<tokens.length && tokens[body]!=='{') {
            if (tokens[body]===';') break;
            body++;
        }
        const end=tokens[body]==='{'?matchingBrace(tokens,body):-1;
        if (end>=0) ranges.push({symbol:'<closure@'+index+'>',kind:'closure',
            tokenStart:index,tokenEnd:end,bodyTokenStart:body});
        }
        ranges.sort((left,right)=>left.tokenStart-right.tokenStart
            || right.tokenEnd-left.tokenEnd);
        const stack=[];
        for (const range of ranges) {
            while (stack.length && range.tokenStart>=stack.at(-1).tokenEnd) stack.pop();
            range.parent=stack.length && range.tokenEnd<=stack.at(-1).tokenEnd?stack.at(-1):null;
            if (!stack.length || range.tokenEnd<=stack.at(-1).tokenEnd) stack.push(range);
        }
        index={ranges,starts:ranges.map(range=>range.tokenStart)};
        PHP_ANONYMOUS_SCOPE_CACHE.set(raw,index);
    }
    let low=0,high=index.starts.length;
    while (low<high) {
        const middle=(low+high)>>1;
        if (index.starts[middle]<tokenIndex) low=middle+1;else high=middle;
    }
    for (let cursor=low-1;cursor>=0;cursor--) {
        let candidate=index.ranges[cursor];
        if (candidate.tokenEnd>tokenIndex) return candidate;
        candidate=candidate.parent;
        while (candidate) {
            if (candidate.tokenEnd>tokenIndex) return candidate;
            candidate=candidate.parent;
        }
    }
    return undefined;
}

/** Prove a variable call resolves to the sole local closure binding in its bounded scope.
 * @param {string} source Complete PHP source bytes.
 * @param {{name:string,tokenIndex:number}} call Parsed variable call.
 * @param {{tokenStart:number,tokenEnd:number}|undefined} unit Containing named declaration.
 * @returns {boolean} Whether one closure binding is sole, non-escaping origin for the call.
 */
function isLocalClosureCall(source,call,unit) {
    const raw=phpTokens(source);
    if (!raw) return false;
    const tokens=raw.map(token=>token.value);
    const start=unit?.tokenStart??0,end=unit?.tokenEnd??tokens.length;
    if (call.tokenIndex<start || call.tokenIndex>=end) return false;
    const binderRanges=[];
    let binders=0;
    for (let index=start;index<end;index++) {
        if (tokens[index]!=='$' || tokens[index+1]!==call.name
            || ['->','?->','::'].includes(tokens[index-1]??'')) continue;
        if (tokens[index+2]==='=') {
            const terminator=phpStatementEnd(tokens,index+3,end);
            if (terminator<0 || !isInlinePhpCallable(raw,{start:index+3,end:terminator})) return false;
            binders++;
            binderRanges.push({start:index,end:terminator});
            index=terminator;
            continue;
        }
    }
    if (binders!==1) return false;
    const binder=binderRanges[0];
    if (binder.start>=call.tokenIndex) return false;
    for (let index=start;index<end;index++) {
        if (index===binder.start) continue;
        if (tokens[index]!=='$' || tokens[index+1]!==call.name
            || ['->','?->','::'].includes(tokens[index-1]??'')) continue;
        if (isSelfClosureCapture(tokens,index,binder,call.name)) continue;
        if (tokens[index+2]==='(') {
            if (index>=binder.end) continue;
            if (index>binder.start && hasSelfClosureCapture(tokens,binder,call.name)) continue;
            return false;
        }
        if (index<binder.start) return false;
        if (isReadOnlyClosureGuard(tokens,index)) continue;
        return false;
    }
    return true;
}

/** Check whether the validated closure binds itself by reference for recursion.
 * @param {string[]} tokens Exact PHP token values.
 * @param {{start:number,end:number}} binder Exact validated closure assignment range.
 * @param {string} variable Local closure variable name.
 * @returns {boolean} True for one exact `use (&$variable)` capture.
 */
function hasSelfClosureCapture(tokens,binder,variable) {
    for (let index=binder.start+1;index<binder.end;index++) {
        if (tokens[index]==='$' && tokens[index+1]===variable
            && isSelfClosureCapture(tokens,index,binder,variable)) return true;
    }
    return false;
}

/** Prove one by-reference use is the closure's own self-recursive capture.
 * @param {string[]} tokens Exact PHP token values.
 * @param {number} index `$` token index for one variable use.
 * @param {{start:number,end:number}} binder Exact validated closure assignment range.
 * @param {string} variable Local closure variable name.
 * @returns {boolean} True only for `use (&$variable)` in that closure signature.
 */
function isSelfClosureCapture(tokens,index,binder,variable) {
    if (tokens[index-1]!=='&' || index<=binder.start || index>=binder.end) return false;
    for (let cursor=binder.start+1;cursor<index;cursor++) {
        if (tokens[cursor]!=='use' || tokens[cursor+1]!=='(') continue;
        const close=phpMatchingParen(tokens,cursor+1,binder.end);
        if (close<index) continue;
        if (close<0 || tokens[index-2]!=='(' && tokens[index-2]!==',') continue;
        if (tokens[index+2]!==')' && tokens[index+2]!==',') continue;
        const captures=tokens.slice(cursor+2,close);
        const target=captures.findIndex((value,offset)=>value==='$'&&captures[offset+1]===variable);
        if (target<0) continue;
        if (captures[target-1]!=='&') continue;
        return true;
    }
    return false;
}

/** Recognize a bounded, nonescaping truth/null/type guard on a local callable.
 * @param {string[]} tokens Exact PHP token values.
 * @param {number} index `$` token index for one variable use.
 * @returns {boolean} True for a direct predicate use with no value escape.
 */
function isReadOnlyClosureGuard(tokens,index) {
    const previous=tokens[index-1]??'',next=tokens[index+2]??'';
    if (previous==='(' && ['isset','empty','is_callable'].includes(tokens[index-2]??'')
        && tokens[index+3]===')') return true;
    if (previous==='!' && [')','&&','||','?'].includes(next)) return true;
    if (next==='instanceof' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+3]??'')) return true;
    if (['===','!==','==','!='].includes(next) && ['null','false','true'].includes(tokens[index+3]??'')) return true;
    if (['===','!==','==','!='].includes(previous) && ['null','false','true'].includes(tokens[index-2]??'')) return true;
    const conditionOpen=previous==='('?index-1:-1;
    if (conditionOpen>=0 && ['if','while','elseif'].includes(tokens[conditionOpen-1]??'')) {
        const close=phpMatchingParen(tokens,conditionOpen,tokens.length);
        if (close===index+2 && ['{',')','&&','||','?'].includes(tokens[close+1]??'')) return true;
    }
    return false;
}

/** Prove every in-class call to a private callable parameter supplies an inline closure.
 * @param {string} source Complete PHP source bytes.
 * @param {{name:string,tokenIndex:number}} call Parsed variable call.
 * @param {{symbol:string,classSymbol?:string,tokenStart:number,tokenEnd:number,bodyTokenStart:number}|undefined} unit Owning method.
 * @param {Array<{symbol:string,kind:string,tokenStart:number,tokenEnd:number}>} units Named source units.
 * @returns {boolean} Whether the private method's exact callable parameter has only inline-closure callsites.
 */
function isBoundedPrivateClosureParameter(source,call,unit,units) {
    if (!unit || unit.kind!=='method' || !unit.classSymbol) return false;
    const raw=phpTokens(source);
    if (!raw) return false;
    const tokens=raw.map(token=>token.value);
    let parameterIndex=-1,open=-1,depth=0;
    for (let index=unit.tokenStart+1;index<unit.bodyTokenStart;index++) {
        if (tokens[index]==='(') { if (open<0) open=index;depth++; }
        else if (tokens[index]===')' && open>=0 && --depth===0) break;
    }
    if (open<0) return false;
    let argument=0,segmentStart=open+1,paren=0,bracket=0,brace=0;
    for (let index=open+1;index<unit.bodyTokenStart;index++) {
        const value=tokens[index];
        if (value==='$' && tokens[index+1]===call.name) {
            const previous=tokens[index-1]??'';
            if (previous==='callable' && segmentStart<=index) parameterIndex=argument;
        }
        if (value==='(') paren++;
        else if (value===')') {
            if (paren===0 && bracket===0 && brace===0) break;
            paren--;
        } else if (value==='[') bracket++;
        else if (value===']') bracket--;
        else if (value==='{') brace++;
        else if (value==='}') brace--;
        else if (value===',' && paren===0 && bracket===0 && brace===0) {
            argument++;segmentStart=index+1;
        }
    }
    if (parameterIndex<0) return false;
    const methodName=unit.symbol.split('::').at(-1);
    let declarationStart=unit.tokenStart-1;
    while (declarationStart>=0 && ![';','{','}'].includes(tokens[declarationStart])) declarationStart--;
    if (!tokens.slice(declarationStart+1,unit.tokenStart).includes('private')) return false;
    const classUnit=units.find(item=>item.kind==='class' && item.symbol===unit.classSymbol);
    if (!classUnit) return false;
    let calls=0;
    for (let index=classUnit.tokenStart;index<classUnit.tokenEnd;index++) {
        if (tokens[index]!=='$' || tokens[index+1]!=='this'
            || !['->','?->'].includes(tokens[index+2])
            || tokens[index+3]?.toLowerCase()!==methodName
            || tokens[index+4]!=='(') continue;
        calls++;
        let current=0,argStart=index+5,nested=0,brackets=0,braces=0,closed=false;
        for (let cursor=index+5;cursor<classUnit.tokenEnd;cursor++) {
            const value=tokens[cursor];
            if (current===parameterIndex) { argStart=cursor;break; }
            if (value==='(') nested++;
            else if (value===')') {
                if (nested===0 && brackets===0 && braces===0) { closed=true;break; }
                nested--;
            } else if (value==='[') brackets++;
            else if (value===']') brackets--;
            else if (value==='{') braces++;
            else if (value==='}') braces--;
            else if (value===',' && nested===0 && brackets===0 && braces===0) current++;
        }
        if (closed) return false;
        const closureToken=tokens[argStart]==='static'?tokens[argStart+1]:tokens[argStart];
        if (!['function','fn'].includes(closureToken)) return false;
    }
    return calls>0;
}

/** Prove a local `new $className` selects only known PDO subclasses with inherited constructors.
 * @param {string} source Complete PHP source bytes.
 * @param {{name:string,tokenIndex:number}} call Parsed variable-call token.
 * @param {{tokenStart:number,tokenEnd:number}|undefined} unit Owning declaration.
 * @param {Array<{symbol:string,kind:string,classSymbol?:string,tokenStart:number,tokenEnd:number}>} units Parsed declarations.
 * @param {{namespace:string,aliases:Map<string,string>}} parsed Namespace and imports.
 * @returns {boolean} Whether all finite local class-string choices are proven PDO subclasses.
 */
function isFiniteLocalPdoConstruction(source,call,unit,units,parsed) {
    if (!unit || !call.name || !parsed) return false;
    const raw=phpTokens(source);
    if (!raw) return false;
    const tokens=raw.map(token=>token.value),start=unit.tokenStart;
    if (tokens[call.tokenIndex-1]!=='new' || tokens[call.tokenIndex+1]!==call.name
        || tokens[call.tokenIndex+2]!=='(') return false;
    const assignments=[];
    for (let index=start;index<call.tokenIndex;index++) {
        if (tokens[index]!=='$' || tokens[index+1]!==call.name || tokens[index+2]!=='=') continue;
        let terminator=index+3;
        while (terminator<call.tokenIndex && tokens[terminator]!==';') terminator++;
        if (terminator>=call.tokenIndex) return false;
        const row=tokens.slice(index+3,terminator),classes=[];
        for (let cursor=0;cursor<row.length;cursor++) {
            if (row[cursor+1]==='::' && row[cursor+2]?.toLowerCase()==='class'
                && /^[A-Za-z_][A-Za-z0-9_]*$/.test(row[cursor])) classes.push(row[cursor]);
        }
        assignments.push(classes);
    }
    if (assignments.length!==1 || assignments[0].length!==2) return false;
    for (const shortName of assignments[0]) {
        const candidate=[...units].find(item=>item.kind==='class'
            && item.symbol===([parsed.namespace,shortName].filter(Boolean).join('\\').toLowerCase()));
        if (!candidate || units.some(item=>item.kind==='method'
            && item.classSymbol===candidate.symbol && item.symbol.endsWith('::__construct'))) return false;
        const header=tokens.slice(candidate.tokenStart,candidate.tokenEnd);
        const extendsAt=header.indexOf('extends');
        if (extendsAt<0) return false;
        const parent=header[extendsAt+1]?.toLowerCase();
        const alias=parsed.aliases.get(parent);
        if (!(parent==='pdo' || alias==='pdo')) return false;
    }
    return true;
}

/** Find top-level PHP imports without absorbing closure or trait use statements.
 * @param {string} source Complete PHP source bytes.
 * @param {Array<{tokenStart:number,tokenEnd:number}>} units Named function and class ranges.
 * @returns {Array<{start:number,end:number,aliases:string[]}>} Bounded import statements.
 */
function phpImportRanges(source,units) {
    const raw=phpTokens(source);
    if (!raw) return [];
    const tokens=raw.map(token=>token.value),ranges=[];
    for (let index=0;index<tokens.length;index++) {
        if (tokens[index]!=='use' || tokens[index+1]==='(' || units.some(unit=>index>unit.tokenStart && index<unit.tokenEnd)) continue;
        let end=index+1;
        while (end<tokens.length && tokens[end]!==';') end++;
        if (end>=tokens.length || tokens.slice(index+1,end).includes('{')) continue;
        const row=tokens.slice(index+1,end);
        if (row[0]==='function' || row[0]==='const') row.shift();
        const aliases=[];
        for (const segment of row.join(' ').split(',')) {
            const pieces=segment.trim().split(/\s+/).filter(Boolean);
            if (!pieces.length) continue;
            const as=pieces.indexOf('as');
            const alias=as>=0?pieces[as+1]:pieces.at(-1)?.split('\\').at(-1);
            if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(alias??'')) aliases.push(alias.toLowerCase());
        }
        ranges.push({start:raw[index].start,end:raw[end].end,aliases});
        index=end;
    }
    return ranges;
}

/** Resolve a class property type used as an instance-method receiver.
 * @param {string[]} tokens PHP token values.
 * @param {Array<object>} units Parsed class and method declaration ranges.
 * @param {{symbol:string,bodyTokenStart:number,tokenEnd:number}} classUnit Owning class source range.
 * @param {string} property Property name without `$`.
 * @returns {string|null} Bounded class type or null when the property is untyped/ambiguous.
 */
function phpClassPropertyType(tokens,units,classUnit,property) {
    const matches=[];
    for (let index=classUnit.bodyTokenStart+1;index<classUnit.tokenEnd;index++) {
        if (!['private','protected','public','var'].includes(tokens[index])) continue;
        let start=index+1;
        if (tokens[start]==='readonly') start++;
        if (tokens[start]==='?') start++;
        const type=phpReadName(tokens,start);
        if (!type || tokens[type.end]!=='$' || tokens[type.end+1]!==property) continue;
        const scope=phpInnermostUnit(units,index);
        const constructor=scope?.symbol===classUnit.symbol+'::__construct' && index<scope.bodyTokenStart;
        if (scope===classUnit || constructor) matches.push(type.name);
    }
    return matches.length===1?matches[0]:null;
}

/** Resolve a method on a statically named factory-call result.
 * @param {{name:string,methodName:string,namespace:string,aliases:Map<string,string>}} reference Method call on a direct factory expression.
 * @param {Map<string,Set<string>>} symbols Immutable qualified symbol inventory.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath Immutable PHP declaration lookup.
 * @returns {{targets:Set<string>,symbols:Map<string,string>,resolved:boolean}} Exact method declaration targets.
 */
function resolveFactoryMethod(reference,symbols,entryForPath) {
    if (reference.receiverType && reference.receiverMethod) {
        const receiverType=reference.receiverType;
        const appMethod=receiverType+'::'+reference.receiverMethod.toLowerCase();
        const appTargets=symbols.get(appMethod)??new Set();
        let resultType=null;
        if (nativePhpMethod(receiverType,reference.receiverMethod)) {
            resultType=nativePhpResultType(receiverType,reference.receiverMethod);
        } else if (appTargets.size===1) {
            const target=[...appTargets][0],entry=entryForPath(target);
            const methodUnit=entry?.owned.units.find(unit=>unit.symbol===appMethod);
            resultType=methodUnit?phpDeclaredReturnType(entry,methodUnit):null;
        }
        const resolved=Boolean(resultType&&nativePhpMethod(resultType,reference.methodName));
        return {targets:new Set(),symbols:new Map(),resolved,resultType:resolved
            ? nativePhpResultType(resultType,reference.methodName) : null};
    }
    if (reference.receiverFactory && reference.receiverMethod) {
        const receiver=resolveFactoryMethod({name:reference.receiverFactory,methodName:reference.receiverMethod,
            namespace:reference.receiverNamespace??reference.namespace,
            aliases:reference.receiverAliases??reference.aliases},symbols,entryForPath);
        if (receiver.resolved && receiver.resultType
            && nativePhpMethod(receiver.resultType,reference.methodName)) {
            return {targets:new Set(),symbols:new Map(),resolved:true,
                resultType:nativePhpResultType(receiver.resultType,reference.methodName)};
        }
        return {targets:new Set(),symbols:new Map(),resolved:false};
    }
    const factories=resolvePhpSymbol({name:reference.name,kind:'function',
        namespace:reference.namespace,aliases:reference.aliases},reference,symbols);
    const targets=new Set(),targetSymbols=new Map();
    let nativeResult=false,resultType=null;
    for (const path of factories) {
        const entry=entryForPath(path);
        if (!entry?.owned.supported) continue;
        const factoryName=reference.name.replace(/^\\/,'').toLowerCase();
        const first=factoryName.split('\\')[0];
        const alias=reference.aliases.get(first),namespace=reference.namespace.toLowerCase();
        const functionCandidates=reference.name.startsWith('\\')?[factoryName]
            :alias?[factoryName.replace(first,alias)]
                :namespace?[namespace+'\\'+factoryName,factoryName]:[factoryName];
        const functionUnit=entry.owned.units.find(unit=>unit.kind==='function'
            && functionCandidates.includes(unit.symbol));
        if (!functionUnit) continue;
        const tokens=phpTokens(entry.content)?.map(token=>token.value);
        if (!tokens) continue;
        let open=-1,depth=0;
        for (let index=functionUnit.tokenStart+1;index<tokens.length;index++) {
            if (tokens[index]==='(') { if (open<0) open=index;depth++; }
            else if (tokens[index]===')' && open>=0 && --depth===0) break;
        }
        if (open<0) continue;
        let close=open,paren=0;
        for (;close<tokens.length;close++) {
            if (tokens[close]==='(') paren++;
            else if (tokens[close]===')' && --paren===0) break;
        }
        if (tokens[close+1]!==':') continue;
        let end=close+2;
        while (end<tokens.length && tokens[end]!=='{') end++;
        const typeTokens=tokens.slice(close+2,end);
        if (!typeTokens.length || typeTokens.some(token=>!/^\\?$|^[A-Za-z_][A-Za-z0-9_]*$/.test(token))) continue;
        const type=typeTokens.join('').replace(/^\\/,'').toLowerCase();
        if (nativePhpMethod(type,reference.methodName)) {
            nativeResult=true;
            resultType=nativePhpResultType(type,reference.methodName);
            continue;
        }
        const firstType=type.split('\\')[0],typeAlias=entry.parsed.aliases.get(firstType);
        const typeCandidates=typeTokens[0]==='\\'?[type]
            :typeAlias?[type.replace(firstType,typeAlias)]
                :entry.parsed.namespace?[entry.parsed.namespace.toLowerCase()+'\\'+type,type]:[type];
        const method=reference.methodName.toLowerCase();
        for (const className of typeCandidates) {
            const symbol=className+'::'+method;
            for (const target of symbols.get(symbol)??[]) {
                targets.add(target);targetSymbols.set(target,symbol);
            }
        }
    }
    if (!factories.size && nativePhpType(reference.name,reference.aliases,reference.namespace)
        && nativePhpMethod(nativePhpType(reference.name,reference.aliases,reference.namespace),reference.methodName)) {
        nativeResult=true;
        resultType=nativePhpResultType(nativePhpType(reference.name,reference.aliases,reference.namespace),reference.methodName);
    }
    return {targets,symbols:targetSymbols,resolved:targets.size>0||nativeResult,resultType};
}

/** Fixed native method names for typed receiver resolution.
 * Type: Readonly<Record<string,ReadonlySet<string>>>. Units: lowercase PHP class and method names.
 * Scope: native terminals in the selected runtime. Consumers: nativePhpMethod.
 * Rationale: share the immutable table across the graph while leaving callback and class factories unresolved.
 */
const NATIVE_PHP_METHODS=Object.freeze({
        pdo:new Set(['begintransaction','commit','errorcode','errorinfo','exec','getattribute',
            'getavailabledrivers','intransaction','lastinsertid','prepare','query','quote',
            'rollback','setattribute']),
        datetime:new Set(['add','createfromformat','createfromimmutable','createfrominterface',
            'createfrommutable','createfromtimestamp','createfromtimestamputc','getoffset','gettimestamp',
            'gettimezone','modify','setdate','setiso8601date','settime','settimestamp','settimezone','sub',
            'diff','format','wakeup']),
        datetimeimmutable:new Set(['add','createfromformat','createfrominterface','createfrommutable',
            'createfromtimestamp','createfromtimestamputc','getoffset','gettimestamp','gettimezone','modify',
            'setdate','setiso8601date','settime','settimestamp','settimezone','sub','diff','format']),
        pdostatement:new Set(['bindcolumn','bindparam','bindvalue','closecursor','columncount','debugdumpparams',
            'errorcode','errorinfo','execute','fetch','fetchall','fetchcolumn','getattribute',
            'getcolumnmeta','nextrowset','rowcount','setattribute','setfetchmode']),
        throwable:new Set(['getcode','getfile','getline','getmessage','getprevious','gettrace','gettraceasstring','__tostring']),
        exception:new Set(['getcode','getfile','getline','getmessage','getprevious','gettrace','gettraceasstring','__tostring']),
        pdoexception:new Set(['getcode','getfile','getline','getmessage','getprevious','gettrace','gettraceasstring','__tostring']),
        runtimeexception:new Set(['getcode','getfile','getline','getmessage','getprevious','gettrace','gettraceasstring','__tostring']),
        splfileinfo:new Set(['getatime','getbasename','getctime','getextension','getfilename','getfileinfo','getgroup',
            'getinode','getlinktarget','getmtime','getowner','getpath','getpathinfo','getpathname','getperms',
            'getrealpath','getsize','gettype','isdir','isexecutable','isfile','islink','isreadable','iswritable',
            'openfile','__tostring']),
        splfileobject:new Set(['fgetc','fgetcsv','fgets','fgetss','flock','fpassthru','fputcsv','fscanf','fseek',
            'fstat','ftell','ftruncate','fwrite','getcurrentline','getcsvcontrol','getflags','getmaxlinelen',
            'key','next','rewind','seek','setcsvcontrol','setflags','setmaxlinelen','valid']),
        directoryiterator:new Set(['current','getbasename','getfilename','getpathname','isdir','isfile','islink',
            'isdot','key','next','rewind','seek','valid']),
        filesystemiterator:new Set(['current','getbasename','getfilename','getpathname','isdir','isfile','islink',
            'key','next','rewind','seek','valid']),
        recursivedirectoryiterator:new Set(['current','getbasename','getfilename','getpathname','isdir','isfile',
            'islink','key','next','rewind','seek','valid','haschildren','getchildren']),
        recursiveiteratoriterator:new Set(['current','key','next','rewind','valid','getdepth','getsubiterator']),
        ziparchive:new Set(['addemptydir','addfile','addfromstring','close','deleteindex','deletename','extractto',
            'getcommentindex','getcommentname','getexternalattributesindex','getexternalattributesname',
            'getfromindex','getfromname','getnameindex','getstatusstring','getstream','open',
            'locatename','setarchivecomment','setcommentindex','setcommentname','setcompressionindex',
            'setcompressionname','setencryptionindex','setencryptionname','setexternalattributesindex',
            'setexternalattributesname','setmtimeindex','setmtimename','setpassword','statindex','statname']),
        imagick:new Set(['autolevelimage','autoorient','autoorientimage','clear','destroy','getnumberimages','mergeimagelayers',
            'setimagebackgroundcolor','setimagecompressionquality','setimageformat','setiteratorindex',
            'setimagecolorspace','setimageorientation','setimagepage','transformimagecolorspace',
            'thumbnailimage','writeimage','getimageheight','getimagewidth','pingimage']),
});

/** Prove a direct call targets a bounded built-in method with no app symbol body.
 * @param {string} returnType Declared factory return type in lowercase.
 * @param {string} methodName Called method identifier.
 * @returns {boolean} Whether the receiver and method are in the fixed PHP runtime allowlist.
 */
function nativePhpMethod(returnType,methodName) {
    if (returnType.includes('|')) return returnType.split('|').every(type=>nativePhpMethod(type,methodName));
    return Object.hasOwn(NATIVE_PHP_METHODS,returnType)
        && NATIVE_PHP_METHODS[returnType].has(methodName.toLowerCase());
}

/** Resolve one built-in factory result type for a narrow native call chain.
 * @param {string} receiverType Proven PHP return type in lowercase.
 * @param {string} methodName Called native method identifier.
 * @returns {string|null} Bounded native result type or null for unknown results.
 */
function nativePhpResultType(receiverType,methodName) {
    const method=methodName.toLowerCase();
    if (receiverType==='pdo' && ['prepare','query'].includes(method)) return 'pdostatement';
    if (['throwable','exception','pdoexception','runtimeexception'].includes(receiverType)
        && method==='getprevious') return 'throwable|null';
    if (receiverType==='imagick' && method==='mergeimagelayers') return 'imagick';
    if (['datetime','datetimeimmutable'].includes(receiverType)
        && ['add','createfromformat','createfrominterface','createfrommutable','createfromtimestamp',
            'createfromtimestamputc','modify','setdate','setiso8601date','settime','settimestamp',
            'settimezone','sub'].includes(method)) {
        return receiverType;
    }
    return null;
}

/** Recognize a native receiver type from its imported or built-in name.
 * @param {string} name Source-level class or callable name.
 * @param {Map<string,string>} aliases Immutable namespace imports.
 * @param {string} namespace Current PHP namespace.
 * @returns {string|null} One recognized built-in class identifier or null.
 */
function nativePhpType(name,aliases,namespace) {
    const native=new Set(['pdo','pdostatement','datetime','datetimeimmutable','throwable','exception',
        'pdoexception','runtimeexception','splfileinfo','splfileobject','directoryiterator',
        'filesystemiterator','recursivedirectoryiterator','recursiveiteratoriterator','imagick','ziparchive']);
    if (name.startsWith('\\')) {
        const absolute=name.slice(1).toLowerCase();
        return native.has(absolute)?absolute:null;
    }
    const short=name.toLowerCase(),alias=aliases?.get(short);
    if (alias) return native.has(alias)?alias:null;
    if (!name.includes('\\') && !namespace) return native.has(short)?short:null;
    return null;
}

/** Resolve a loaded application class to its exact native parent when proven by its declaration.
 * @param {string} type Canonical lowercase receiver class.
 * @param {Map<string,Set<string>>} symbols Immutable loaded or loadable symbol index.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath PHP declaration lookup.
 * @returns {string} Native terminal receiver or the original type when inheritance is unproved.
 */
function phpNativeAncestorType(type,symbols,entryForPath) {
    if (nativePhpType(type,new Map(),'')) return nativePhpType(type,new Map(),'');
    const targets=symbols.get(type)??new Set();
    if (targets.size!==1) return type;
    const entry=entryForPath([...targets][0]);
    const classUnit=entry?.owned.units.find(unit=>unit.kind==='class'&&unit.symbol===type);
    if (!classUnit) return type;
    const tokens=phpTokens(entry.content)?.map(token=>token.value);
    if (!tokens) return type;
    const extendsAt=tokens.indexOf('extends',classUnit.tokenStart);
    const parent=extendsAt<0?null:phpReadName(tokens,extendsAt+1);
    if (!parent || parent.end>classUnit.bodyTokenStart) return type;
    const parentType=phpCanonicalType(parent.name,entry.parsed);
    return nativePhpType(parent.name,entry.parsed.aliases,entry.parsed.namespace)??parentType;
}

/** Prove one exact PHP class is a subtype of another through native or loaded source ancestry.
 * Type: bounded class graph walk. Units: canonical qualified type symbols.
 * Scope: admitted native classes and the loaded PHP declaration inventory.
 * Consumers: phpLocalVariableType. Rationale: let a positive instanceof guard narrow a closed union.
 * @param {string} candidate Runtime guard class.
 * @param {string} parent One possible declared source type.
 * @param {Map<string,Set<string>>} symbols Immutable application type inventory.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath PHP declaration lookup.
 * @param {Set<string>} [seen] Cycle guard.
 * @returns {boolean} Whether candidate is proven equal to or below parent.
 */
function phpTypeIsSubtype(candidate,parent,symbols,entryForPath,seen=new Set()) {
    candidate=candidate.replace(/^\\/,'').toLowerCase();
    parent=parent.replace(/^\\/,'').toLowerCase();
    if (candidate===parent) return true;
    if (seen.has(candidate)) return false;
    seen.add(candidate);
    const nativeParents={
        pdoexception:['runtimeexception','exception','throwable'],
        runtimeexception:['exception','throwable'],
        invalidargumentexception:['logicexception','exception','throwable'],
        logicexception:['exception','throwable'],
        exception:['throwable'],
        error:['throwable'],
        directoryiterator:['splfileinfo'],
        filesystemiterator:['directoryiterator'],
        recursivedirectoryiterator:['filesystemiterator'],
        splfileobject:['splfileinfo'],
    };
    if (nativeParents[candidate]?.includes(parent)) return true;
    for (const nativeParent of nativeParents[candidate]??[]) {
        if (phpTypeIsSubtype(nativeParent,parent,symbols,entryForPath,seen)) return true;
    }
    const targets=symbols.get(candidate)??new Set();
    if (targets.size!==1) return false;
    const entry=entryForPath([...targets][0]);
    const classUnit=entry?.owned.units.find(unit=>unit.kind==='class'&&unit.symbol===candidate);
    if (!classUnit) return false;
    const tokens=phpTokenValues(phpTokens(entry.content)??[]);
    for (let index=classUnit.tokenStart+2;index<classUnit.bodyTokenStart;index++) {
        if (!['extends','implements',','].includes(tokens[index])) continue;
        const name=phpReadName(tokens,index+1);
        if (!name || name.end>classUnit.bodyTokenStart) return false;
        const type=phpCanonicalType(name.name,entry.parsed);
        if (phpTypeIsSubtype(type,parent,symbols,entryForPath,seen)) return true;
        index=name.end-1;
    }
    return false;
}

/** Infer one local PHP variable's class from its typed parameter or finite assignments.
 * @param {{content:string,parsed:object,owned:object}} entry Complete immutable source entry.
 * @param {{symbol:string,tokenStart:number,tokenEnd:number,bodyTokenStart:number}} unit Owning callable.
 * @param {string} variable Local variable name without `$`.
 * @param {number} before Token position of the use being resolved.
 * @param {Map<string,Set<string>>} symbols Immutable application symbol inventory.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath Declaration source lookup.
 * @param {Set<string>} [active] Recursion guard for local alias assignments.
 * @returns {string|null} One qualified receiver class or null when source flow is ambiguous.
 */
function phpLocalVariableType(entry,unit,variable,before,symbols,entryForPath,active=new Set()) {
    const identity=unit.symbol+'\0'+variable+'\0'+before;
    if (active.has(identity) || active.size>=64) return null;
    active.add(identity);
    try {
        const raw=phpTokens(entry.content);
        if (!raw) return null;
        const tokens=phpTokenValues(raw);
        const scopeOwns=position=>{
            if (unit.symbol==='<top-level>' || unit.tokenStart<0) {
                return !phpInnermostUnit(entry.owned.units,position)
                    && !phpAnonymousCallableScope(entry.content,position);
            }
            if (unit.kind==='closure') {
                if (position<=unit.tokenStart || position>=unit.tokenEnd) return false;
                return phpAnonymousCallableScope(entry.content,position)?.tokenStart===unit.tokenStart;
            }
            if (position<=unit.tokenStart || position>=unit.tokenEnd) return false;
            return !phpAnonymousCallableScope(entry.content,position);
        };
        let parameterType=null;
        for (let index=unit.tokenStart;index<unit.bodyTokenStart;index++) {
            if (tokens[index]!=='$' || tokens[index+1]!==variable) continue;
            let typeStart=index-1;
            if (tokens[typeStart-1]==='\\') typeStart--;
            const typeName=phpReadName(tokens,typeStart);
            if (!typeName || ['callable','array','iterable','mixed','string','int','bool','float','object'].includes(typeName.name.toLowerCase())) continue;
            const type=phpCanonicalType(typeName.name,entry.parsed);
            const nullable=tokens[typeStart-1]==='?';
            if (!parameterType) parameterType=type;
            else if (parameterType!==type) return null;
            if (nullable) parameterType+='|null';
        }
        // The first statement dominates later uses in this callable.
        const initialize=unit.bodyTokenStart+1;
        if (parameterType?.includes('|null') && tokens[initialize]==='$'
            && tokens[initialize+1]===variable && tokens[initialize+2]==='??=') {
            const parameterClasses=parameterType.split('|').filter(type=>type!=='null');
            const end=phpStatementEnd(tokens,initialize+3,unit.tokenEnd);
            if (end>=0 && end<before) {
                const fallback=phpExpressionType(entry,unit,initialize+3,end,symbols,entryForPath,active);
                if (!fallback || fallback.split('|').some(type=>!parameterClasses.some(base=>
                    phpTypeIsSubtype(type,base,symbols,entryForPath)))) return null;
                parameterType=parameterClasses.join('|');
            }
        }
        const capturedType=parameterType===null && unit.kind==='closure'
            ? phpCapturedVariableType(entry,unit,variable,symbols,entryForPath,active)
            : null;
        const ambientTypes=[];
        const instanceofTypes=[];
        let nonFalsyGuard=false;
        for (let index=unit.bodyTokenStart+1;index<before;index++) {
            if (tokens[index]==='$' && tokens[index+1]===variable
                && ['===','!=='].includes(tokens[index+2])
                && ['false','null'].includes(tokens[index+3])
                && ['||','&&'].includes(tokens[index+4])) {
                if (tokens[index+2]==='===' && tokens[index+4]==='||') nonFalsyGuard=true;
                if (tokens[index+2]==='!==' && tokens[index+4]==='&&') nonFalsyGuard=true;
            }
            if (tokens[index]==='catch' && tokens[index+1]==='(' && scopeOwns(index)) {
                let variableAt=-1;
                for (let cursor=index+2;cursor<before && tokens[cursor]!==')';cursor++) {
                    if (tokens[cursor]==='$' && tokens[cursor+1]===variable) { variableAt=cursor;break; }
                }
                if (variableAt>=0) {
                    const close=phpMatchingParen(tokens,index+1,unit.tokenEnd);
                    const catchEnd=close>=0 && tokens[close+1]==='{'?matchingBrace(tokens,close+1):-1;
                    if (catchEnd<before) continue;
                    const rawType=tokens.slice(index+2,variableAt).filter(token=>token!=='|').join('');
                    const parts=tokens.slice(index+2,variableAt).join('').split('|').filter(Boolean);
                    const types=parts.map(part=>phpCanonicalType(part,entry.parsed));
                    if (!rawType || !types.length) return null;
                    ambientTypes.push([...new Set(types)].sort().join('|'));
                }
            }
            if (tokens[index]==='foreach' && tokens[index+1]==='(' && scopeOwns(index)) {
                const close=phpMatchingParen(tokens,index+1,unit.tokenEnd);
                const asIndex=close<0?-1:tokens.indexOf('as',index+2);
                if (asIndex<0 || asIndex>close || tokens[asIndex+1]!=='$'
                    || tokens[asIndex+2]!==variable) continue;
                if (tokens[close+1]!=='{' || matchingBrace(tokens,close+1)<before) continue;
                if (phpDirectoryIteratorSource(tokens,entry.parsed,unit,index+2,asIndex)) ambientTypes.push('splfileinfo');
            }
            if (tokens[index]==='$' && tokens[index+1]===variable && tokens[index+2]==='instanceof'
                && scopeOwns(index)) {
                const typeName=phpReadName(tokens,index+3);
                if (!typeName) continue;
                const type=phpCanonicalType(typeName.name,entry.parsed);
                const question=phpTopLevelOperator(tokens,typeName.end,before,'?');
                if (question>=0) {
                    const colon=phpTopLevelOperator(tokens,question+1,before,':');
                    if (colon<0) {
                        ambientTypes.push(type);
                        instanceofTypes.push(type);
                    }
                }
                for (let probe=index-1;probe>=unit.bodyTokenStart+1;probe--) {
                    if (tokens[probe]!=='if' || tokens[probe+1]!=='(') continue;
                    const close=phpMatchingParen(tokens,probe+1,unit.tokenEnd);
                    if (close<0 || close>=before || tokens[close+1]!=='{') continue;
                    const guardType=phpReadName(tokens,probe+5);
                    if (tokens[probe+2]!=='$' || tokens[probe+3]!==variable
                        || tokens[probe+4]!=='instanceof' || !guardType || guardType.end!==close) continue;
                    let reassigned=false;
                    for (let cursor=close+1;cursor<before;cursor++) {
                        if (tokens[cursor]==='$' && tokens[cursor+1]===variable
                            && (['=','+=','-=','*=','/=','.=', '??=','&=','++','--'].includes(tokens[cursor+2])
                                || ['++','--','&'].includes(tokens[cursor-1])
                                || tokens[cursor-2]==='unset' && tokens[cursor-1]==='(')) {
                            reassigned=true;break;
                        }
                    }
                    if (reassigned) continue;
                    const bodyEnd=matchingBrace(tokens,close+1);
                    if (bodyEnd>=before) {
                        ambientTypes.push(type);
                        instanceofTypes.push(type);
                    }
                    break;
                }
            }
        }
        const assignments=[];
        for (let index=unit.bodyTokenStart+1;index<before-2;index++) {
            if (tokens[index]!=='$' || tokens[index+1]!==variable || tokens[index+2]!=='=') continue;
            if (!scopeOwns(index)) continue;
            const end=phpStatementEnd(tokens,index+3,unit.tokenEnd);
            if (end<0) return null;
            if (end>=before) continue;
            const type=phpExpressionType(entry,unit,index+3,end,symbols,entryForPath,active);
            if (!type) return null;
            assignments.push({type,position:index});
        }
        const originSets=[...new Set(assignments.map(assignment=>[...new Set(
            assignment.type.split('|').filter(type=>!['false','null'].includes(type)),
        )].sort().join('|')).filter(Boolean))];
        if (originSets.length>1) return null;
        let selected=originSets[0]??parameterType??null;
        if (selected) {
            const narrowed=instanceofTypes.filter(type=>selected.split('|')
                .some(origin=>phpTypeIsSubtype(type,origin,symbols,entryForPath)));
            if (narrowed.length===1) selected=narrowed[0];
        } else if (instanceofTypes.length===1) selected=instanceofTypes[0];
        const parameterNarrowed=Boolean(parameterType && selected
            && instanceofTypes.includes(selected)
            && phpTypeIsSubtype(selected,parameterType,symbols,entryForPath));
        if (selected && parameterType && selected!==parameterType && !parameterNarrowed) return null;
        const nullableUnion=assignments.some(assignment=>assignment.type.includes('|')
            &&assignment.type.split('|').some(type=>['false','null'].includes(type)));
        if (nullableUnion && !ambientTypes.includes(selected) && !nonFalsyGuard) return null;
        const nullAfterType=assignments.some(assignment=>assignment.type.split('|')
            .some(type=>['false','null'].includes(type))
            && assignments.some(other=>other.position<assignment.position
                && other.type.split('|').some(type=>!['false','null'].includes(type))));
        if (nullAfterType && !ambientTypes.includes(selected)) return null;
        const catchTryRange=(()=>{
            for(let index=unit.bodyTokenStart+1;index<before;index++){
                if(tokens[index]!=='catch'||tokens[index+1]!=='(')continue;
                const close=phpMatchingParen(tokens,index+1,unit.tokenEnd);
                if(close<0||tokens[close+1]!=='{')continue;
                const endCatch=matchingBrace(tokens,close+1);
                if(endCatch<before)continue;
                for(let tryIndex=index-1;tryIndex>unit.bodyTokenStart;tryIndex--){
                    if(tokens[tryIndex]!=='try'||tokens[tryIndex+1]!=='{')continue;
                    const endTry=matchingBrace(tokens,tryIndex+1);
                    if(endTry>=0&&endTry<index)return {start:tryIndex,end:endTry};
                }
            }
            return null;
        })();
        if(catchTryRange&&assignments.some(assignment=>assignment.position>catchTryRange.start
            &&assignment.position<catchTryRange.end)
            &&!ambientTypes.includes(selected))return null;
        const narrowedAmbient=selected
            ? ambientTypes.filter(type=>!selected.split('|').some(candidate=>
                phpTypeIsSubtype(candidate,type,symbols,entryForPath)))
            : ambientTypes;
        const origins=[...new Set([parameterNarrowed?selected:parameterType,
            capturedType,...narrowedAmbient,selected].filter(Boolean))];
        return origins.length===1?origins[0]:null;
    } finally { active.delete(identity); }
}

/** Infer one by-value closure capture from its exact enclosing executable scope.
 * @param {{content:string,parsed:object,owned:object}} entry Complete immutable source entry.
 * @param {{kind:string,tokenStart:number,tokenEnd:number,bodyTokenStart:number}} closure Innermost anonymous closure.
 * @param {string} variable Captured variable name without `$`.
 * @param {Map<string,Set<string>>} symbols Immutable loaded or loadable symbol index.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath PHP declaration lookup.
 * @param {Set<string>} active Recursion guard for local alias inference.
 * @returns {string|null} Proven by-value captured class or null for absent/ambiguous/by-reference captures.
 */
function phpCapturedVariableType(entry,closure,variable,symbols,entryForPath,active) {
    const tokens=phpTokens(entry.content)?.map(token=>token.value);
    if (!tokens) return null;
    let captured=false;
    for (let index=closure.tokenStart;index<closure.bodyTokenStart;index++) {
        if (tokens[index]!=='use' || tokens[index+1]!=='(') continue;
        const close=phpMatchingParen(tokens,index+1,closure.bodyTokenStart);
        if (close<0) return null;
        for (let cursor=index+2;cursor<close;cursor++) {
            if (tokens[cursor]!=='$' || tokens[cursor+1]!==variable) continue;
            if (tokens[cursor-1]==='&') return null;
            captured=true;
        }
    }
    if (!captured) return null;
    const parent=phpAnonymousCallableScope(entry.content,closure.tokenStart)
        ??phpInnermostUnit(entry.owned.units,closure.tokenStart)
        ??{symbol:'<top-level>',kind:'function',tokenStart:-1,
            tokenEnd:tokens.length,bodyTokenStart:0};
    return phpLocalVariableType(entry,parent,variable,closure.tokenStart,symbols,entryForPath,active);
}

/** Prove a filesystem iterator value by its constructor, local binding and native wrapper chain.
 * @param {string[]} tokens Complete PHP source tokens.
 * @param {{namespace:string,aliases:Map<string,string>}} sourceInfo Exact lexical namespace and imports.
 * @param {{bodyTokenStart:number,tokenEnd:number}} unit Bounding executable scope.
 * @param {number} start First token of the iterable expression.
 * @param {number} end Exclusive end of the iterable expression.
 * @param {number} [depth=0] Number of bounded local bindings and wrapper constructors followed.
 * @returns {boolean} Whether the iterable yields native filesystem objects without a mutable wrapper origin.
 */
function phpDirectoryIteratorSource(tokens,sourceInfo,unit,start,end,depth=0) {
    if (depth>=16 || start>=end) return false;
    if (tokens[start]==='$' && start+2===end) {
        const name=tokens[start+1];
        let binding=-1;
        for (let index=unit.bodyTokenStart+1;index<start;index++) {
            if (tokens[index].includes('$'+name) || ['eval','extract','goto'].includes(tokens[index].toLowerCase())) return false;
            if (binding>=0 && ['include','include_once','require','require_once'].includes(tokens[index])) return false;
            if (tokens[index]!=='$') continue;
            if (['$','{'].includes(tokens[index+1])) return false;
            if (tokens[index+1]!==name) continue;
            if (tokens[index+2]==='=') {
                if (!['{','}',';'].includes(tokens[index-1])) return false;
                binding=index;
            } else if (tokens[index+2]!=='->' || tokens[index+3]!=='valid' || tokens[index+4]!=='('
                || tokens[index+5]!==')') return false;
        }
        const finish=binding<0?-1:phpStatementEnd(tokens,binding+3,start);
        // A branch that closed after the assignment can bypass it at the use.
        let depthAfterBinding=0;
        for (let index=finish+1;finish>=0 && index<start;index++) {
            if (tokens[index]==='{') depthAfterBinding++;
            if (tokens[index]==='}' && --depthAfterBinding<0) return false;
        }
        return finish>=0 && phpDirectoryIteratorSource(tokens,sourceInfo,unit,binding+3,finish,depth+1);
    }
    if (tokens[start]!=='new') return false;
    const name=phpReadName(tokens,start+1);
    if (!name || tokens[name.end]!=='(' || phpMatchingParen(tokens,name.end,end)!==end-1) return false;
    const type=phpCanonicalType(name.name,sourceInfo);
    const argumentsList=phpDispatchArguments(tokens,name.end);
    const inner=argumentsList?.[0];
    if (!inner || argumentsList.some(argument=>tokens[argument.start]==='...' || tokens[argument.start+1]===':')) return false;
    if (['directoryiterator','filesystemiterator','recursivedirectoryiterator'].includes(type)) {
        if (argumentsList.length===1) return true;
        if (type==='directoryiterator' || argumentsList.length!==2) return false;
        const flags=argumentsList[1];
        const flagType=phpReadName(tokens,flags.start);
        return Boolean(flagType && ['filesystemiterator','recursivedirectoryiterator']
            .includes(phpCanonicalType(flagType.name,sourceInfo))
            && flagType.end+2===flags.end && tokens[flagType.end]==='::'
            && tokens[flagType.end+1]==='SKIP_DOTS');
    }
    if (!['recursiveiteratoriterator','recursivecallbackfilteriterator'].includes(type)) return false;
    if (type==='recursivecallbackfilteriterator'
        && (argumentsList.length!==2 || !isInlinePhpCallable(tokens,argumentsList[1]))) return false;
    return phpDirectoryIteratorSource(tokens,sourceInfo,unit,inner.start,inner.end,depth+1);
}

/** Infer a bounded class type from one simple assignment expression.
 * @param {{content:string,parsed:object,owned:object}} entry Current PHP source entry.
 * @param {{symbol:string,tokenStart:number,tokenEnd:number,bodyTokenStart:number}} unit Owning callable.
 * @param {number} start First token in the right-hand expression.
 * @param {number} end Token after the expression terminator.
 * @param {Map<string,Set<string>>} symbols Immutable application symbol inventory.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath Declaration source lookup.
 * @param {Set<string>} active Recursion guard.
 * @returns {string|null} One proven class type or null when expression is unsupported.
 */
function phpExpressionType(entry,unit,start,end,symbols,entryForPath,active) {
    const raw=phpTokens(entry.content);
    if (!raw || start>=end) return null;
    const tokens=phpTokenValues(raw);
    if (end===start+1 && tokens[start]==='null') return 'null';
    if (end===start+1 && tokens[start]==='false') return 'false';
    if (tokens[start]==='(' && phpMatchingParen(tokens,start,end)===end-1) {
        return phpExpressionType(entry,unit,start+1,end-1,symbols,entryForPath,active);
    }
    const coalesce=phpTopLevelOperator(tokens,start,end,'??');
    if (coalesce>=0) {
        const left=phpExpressionType(entry,unit,start,coalesce,symbols,entryForPath,active);
        const right=phpExpressionType(entry,unit,coalesce+1,end,symbols,entryForPath,active);
        if (!left || !right) return null;
        // A nullable input can select the right branch. False remains a value.
        return [...new Set([...left.split('|').filter(type=>type!=='null'),...right.split('|')])].sort().join('|');
    }
    const question=phpTopLevelOperator(tokens,start,end,'?');
    if (question>=0) {
        let colon=-1,nested=0,paren=0,bracket=0,brace=0;
        for (let index=question+1;index<end;index++) {
            const value=tokens[index];
            if (value==='(') paren++;
            else if (value===')') { if (paren===0) break;paren--; }
            else if (value==='[') bracket++;
            else if (value===']') { if (bracket===0) break;bracket--; }
            else if (value==='{') brace++;
            else if (value==='}') { if (brace===0) break;brace--; }
            else if (paren===0 && bracket===0 && brace===0 && value==='?') nested++;
            else if (paren===0 && bracket===0 && brace===0 && value===':') {
                if (nested===0) { colon=index;break; }
                nested--;
            }
        }
        if (colon>question && colon+1<end) {
            const whenTrue=phpExpressionType(entry,unit,question+1,colon,symbols,entryForPath,active);
            const whenFalse=phpExpressionType(entry,unit,colon+1,end,symbols,entryForPath,active);
            if (!whenTrue || !whenFalse) return null;
            return [...new Set([...whenTrue.split('|'),...whenFalse.split('|')])].sort().join('|');
        }
    }
    if (tokens[start]==='(') {
        const close=phpMatchingParen(tokens,start,end);
        if (close<0 || !['->','?->'].includes(tokens[close+1])) return null;
        const receiver=phpExpressionType(entry,unit,start+1,close,symbols,entryForPath,active);
        return receiver?phpFollowMethodChain(tokens,close+1,receiver,end,symbols,entryForPath):null;
    }
    if (tokens[start]==='$' && /^[A-Za-z_]\w*$/.test(tokens[start+1]??'')) {
        if (start+2!==end && !['->','?->'].includes(tokens[start+2])) return null;
        const receiver=phpLocalVariableType(entry,unit,tokens[start+1],start,symbols,entryForPath,active);
        return receiver?phpFollowMethodChain(tokens,start+2,receiver,end,symbols,entryForPath):null;
    }
    if (tokens[start]==='new' && tokens[start+1]==='$'
        && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[start+2]??'')) {
        const call={name:tokens[start+2],tokenIndex:start+1};
        if (!isFiniteLocalPdoConstruction(entry.content,call,unit,entry.owned.units,entry.parsed)) return null;
        const classes=[];
        for (let index=unit.tokenStart;index<call.tokenIndex;index++) {
            if (tokens[index]!=='$' || tokens[index+1]!==call.name || tokens[index+2]!=='=') continue;
            const finish=phpStatementEnd(tokens,index+3,call.tokenIndex);
            if (finish<0) return null;
            for (let cursor=index+3;cursor<finish-2;cursor++) {
                if (tokens[cursor+1]==='::' && tokens[cursor+2]?.toLowerCase()==='class') {
                    classes.push(phpCanonicalType(tokens[cursor],entry.parsed));
                }
            }
        }
        return classes.length===2?[...new Set(classes)].sort().join('|'):null;
    }
    if (tokens[start]==='new') {
        const name=phpReadName(tokens,start+1);
        if (!name) return null;
        const type=phpCanonicalType(name.name,entry.parsed);
        return tokens[name.end]==='('
            ? phpFollowNativeChain(tokens,name.end,type,end,symbols,entryForPath)
            : name.end===end ? type : null;
    }
    const name=phpReadName(tokens,start);
    if (name && tokens[name.end]==='::'
        && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[name.end+1]??'')
        && tokens[name.end+2]==='(') {
        let receiver=phpCanonicalType(name.name,entry.parsed);
        if (name.name.toLowerCase()==='parent' && unit.classSymbol) {
            const classUnit=entry.owned.units.find(item=>item.kind==='class'&&item.symbol===unit.classSymbol);
            const parentAt=classUnit?tokens.indexOf('extends',classUnit.tokenStart):-1;
            const parent=parentAt<0?null:phpReadName(tokens,parentAt+1);
            if (!parent) return null;
            receiver=phpCanonicalType(parent.name,entry.parsed);
        }
        const result=phpMethodReturnType(receiver,tokens[name.end+1].toLowerCase(),symbols,entryForPath);
        return result?phpFollowNativeChain(tokens,name.end+2,result,end,symbols,entryForPath):null;
    }
    if (name && name.end<end && tokens[name.end]==='(') {
        const reference={name:name.name,kind:'function',namespace:entry.parsed.namespace,
            aliases:entry.parsed.aliases};
        const targets=resolvePhpSymbol(reference,entry.parsed,symbols);
        if (targets.size===1) {
            const declaration=entryForPath([...targets][0]);
            const unitFound=declaration?.owned.units.find(item=>item.kind==='function'
                && item.symbol===phpResolveQualifiedName(reference,entry.parsed));
            if (unitFound) {
                const type=phpDeclaredReturnType(declaration,unitFound);
                return type?phpFollowNativeChain(tokens,name.end,type,end,symbols,entryForPath):null;
            }
        }
    }
    return null;
}

/** Follow a direct factory result through a bounded chain of typed method calls.
 * @param {string[]} tokens Complete PHP source tokens.
 * @param {number} opening Factory call parenthesis.
 * @param {string} type Current receiver type.
 * @param {number} limit Exclusive expression end.
 * @param {Map<string,Set<string>>} symbols Immutable application symbol inventory.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath Declaration source lookup.
 * @returns {string|null} Final object type, or null when the chain leaves a known class result.
 */
function phpFollowNativeChain(tokens,opening,type,limit,symbols,entryForPath) {
    const close=phpMatchingParen(tokens,opening,limit);
    return close<0 ? null : phpFollowMethodChain(tokens,close+1,type,limit,symbols,entryForPath);
}

/** Follow all method calls on a typed expression without accepting a trailing unknown operation.
 * @param {string[]} tokens Complete PHP source tokens.
 * @param {number} start First token after the receiver expression.
 * @param {string} type Current receiver type.
 * @param {number} limit Exclusive expression end.
 * @param {Map<string,Set<string>>} symbols Immutable application symbol inventory.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath Declaration source lookup.
 * @returns {string|null} Known result type after consuming the entire exact method chain.
 */
function phpFollowMethodChain(tokens,start,type,limit,symbols,entryForPath) {
    let cursor=start;
    while (cursor<limit) {
        const operator=tokens[cursor];
        const method=tokens[cursor+1]?.toLowerCase();
        if (!['->','?->'].includes(operator) || !/^[a-z_]\w*$/.test(method??'') || tokens[cursor+2]!=='(') return null;
        const close=phpMatchingParen(tokens,cursor+2,limit);
        if (close<0) return null;
        const results=type.split('|').map(receiver=>receiver==='null' && operator==='?->'
            ? 'null' : phpMethodReturnType(receiver,method,symbols,entryForPath));
        if (results.some(result=>result===null)) return null;
        type=[...new Set(results.flatMap(result=>result.split('|')))].sort().join('|');
        cursor=close+1;
    }
    return type;
}

/** Resolve the declared class result of one statically typed method.
 * @param {string} receiverType Qualified receiver class.
 * @param {string} method Lowercase method identifier.
 * @param {Map<string,Set<string>>} symbols Immutable application method inventory.
 * @param {function(string):({content:string,parsed:object,owned:object}|null)} entryForPath Declaration source lookup.
 * @returns {string|null} Native or application return class type.
 */
function phpMethodReturnType(receiverType,method,symbols,entryForPath) {
    const symbol=receiverType+'::'+method;
    const targets=symbols.get(symbol);
    if (!targets?.size) return nativePhpResultType(phpNativeAncestorType(receiverType,symbols,entryForPath),method);
    if (targets.size!==1) return null;
    const entry=entryForPath(targets.values().next().value);
    const unit=entry?.owned.units.find(item=>item.symbol===symbol);
    return unit?phpDeclaredReturnType(entry,unit):null;
}

/** Resolve a declared PHP return type to one lowercase qualified class symbol.
 * @param {{content:string,parsed:object}} entry Function source and imports.
 * @param {{tokenStart:number,bodyTokenStart:number}} unit Named declaration range.
 * @returns {string|null} One source-level return class, or null for union/intersection/scalar declarations.
 */
function phpDeclaredReturnType(entry,unit) {
    const tokens=phpTokens(entry.content)?.map(token=>token.value);
    if (!tokens) return null;
    let open=-1,depth=0;
    for (let index=unit.tokenStart+1;index<unit.bodyTokenStart;index++) {
        if (tokens[index]==='(') { if (open<0) open=index;depth++; }
        else if (tokens[index]===')' && open>=0 && --depth===0) break;
    }
    if (open<0) return null;
    let close=open,paren=0;
    for (;close<unit.bodyTokenStart;close++) {
        if (tokens[close]==='(') paren++;
        else if (tokens[close]===')' && --paren===0) break;
    }
    if (tokens[close+1]!==':') return null;
    const name=phpReadName(tokens,close+2);
    if (!name || name.end!==unit.bodyTokenStart) return null;
    return phpCanonicalType(name.name,entry.parsed);
}

/** Read one bounded PHP qualified name from token values.
 * @param {string[]} tokens Complete PHP token values.
 * @param {number} start Candidate name token.
 * @returns {{name:string,end:number}|null} Qualified name and exclusive token end.
 */
function phpReadName(tokens,start) {
    let index=start,leading=false;
    if (tokens[index]==='\\') { leading=true;index++; }
    if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index]??'')) return null;
    const parts=[tokens[index++]];
    while (tokens[index]==='\\' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+1]??'')) {
        parts.push(tokens[index+1]);index+=2;
    }
    return {name:(leading?'\\':'')+parts.join('\\'),end:index};
}

/** Locate the start of one bounded receiver expression immediately before an arrow.
 * Type: PHP significant-token range walker. Units: original token indexes.
 * Scope: method calls whose receiver ends in a call or grouping expression.
 * Consumers: phpRuntimeSymbols. Rationale: preserve full multi-hop receiver chains for type and override resolution.
 * @param {string[]} tokens Complete PHP token values.
 * @param {number} end Exclusive receiver end, positioned before `->` or `?->`.
 * @returns {number} Receiver start token or -1 when the backwards span is unsupported.
 */
function phpExpressionStartBeforeCall(tokens,end) {
    if (end<=0) return -1;
    const last=end-1;
    if (tokens[last]===')') {
        let depth=0,open=-1;
        for (let cursor=last;cursor>=0;cursor--) {
            if (tokens[cursor]===')') depth++;
            else if (tokens[cursor]==='(' && --depth===0) { open=cursor;break; }
        }
        if (open<0) return -1;
        const callee=open-1;
        if (['return','throw','yield','echo','print'].includes(tokens[callee]?.toLowerCase())) return open;
        if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[callee]??'')) {
            if (['->','?->'].includes(tokens[callee-1])) {
                return phpExpressionStartBeforeCall(tokens,callee-1);
            }
            if (tokens[callee-1]==='::') {
                let start=callee-2;
                while (start>=2 && tokens[start-1]==='\\'
                    && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[start-2]??'')) start-=2;
                if (start>0 && tokens[start-1]==='\\') start--;
                return start>=0?start:-1;
            }
            let start=callee;
            while (start>=2 && tokens[start-1]==='\\'
                && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[start-2]??'')) start-=2;
            if (start>0 && tokens[start-1]==='\\') start--;
            if (tokens[start-1]==='new') return start-1;
            if (tokens[start-1]==='$') return tokens[start-2]==='new' ? start-2 : -1;
            return start;
        }
        if (tokens[open-1]===')' || tokens[open-1]===']') {
            return phpExpressionStartBeforeCall(tokens,open);
        }
        return open;
    }
    if (tokens[last]===']') {
        let depth=0,open=-1;
        for (let cursor=last;cursor>=0;cursor--) {
            if (tokens[cursor]===']') depth++;
            else if (tokens[cursor]==='[' && --depth===0) { open=cursor;break; }
        }
        return open<0?-1:phpExpressionStartBeforeCall(tokens,open);
    }
    if (tokens[last-1]==='$' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[last]??'')) return last-1;
    if (tokens[last]==='$' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[last+1]??'')) return last;
    if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[last]??'')
        || /^\$[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[last]??'')
        || /^['"0-9]/.test(tokens[last]??'')) return last;
    return -1;
}

/** Canonicalize one source-level PHP type through imports and namespace.
 * @param {string} name Source-level type name.
 * @param {{namespace:string,aliases:Map<string,string>}} parsed Namespace and aliases.
 * @returns {string} Lowercase qualified type symbol.
 */
function phpCanonicalType(name,parsed) {
    if (name.startsWith('\\')) return name.slice(1).toLowerCase();
    const pieces=name.toLowerCase().split('\\'),alias=parsed.aliases.get(pieces[0]);
    if (alias) return [alias,...pieces.slice(1)].join('\\');
    return [parsed.namespace?.toLowerCase(),name.toLowerCase()].filter(Boolean).join('\\');
}

/** Find the end of one assignment statement without crossing its owning declaration.
 * @param {string[]} tokens Complete token values.
 * @param {number} start Right-hand expression token.
 * @param {number} limit Exclusive owner token bound.
 * @returns {number} Semicolon index or -1 when the expression cannot be bounded.
 */
function phpStatementEnd(tokens,start,limit) {
    let paren=0,bracket=0,brace=0;
    for (let index=start;index<limit;index++) {
        const token=tokens[index];
        if (token==='(') paren++;
        else if (token===')') { if (paren===0) return -1;paren--; }
        else if (token==='[') bracket++;
        else if (token===']') { if (bracket===0) return -1;bracket--; }
        else if (token==='{') brace++;
        else if (token==='}') { if (brace===0) return -1;brace--; }
        else if (token===';' && paren===0 && bracket===0 && brace===0) return index;
    }
    return -1;
}

/** Find the closing parenthesis for one tokenized PHP opener.
 * @param {string[]} tokens Complete PHP token values.
 * @param {number} opening Parenthesis index.
 * @param {number} limit Exclusive scan bound.
 * @returns {number} Matching close index or -1 when unbounded.
 */
function phpMatchingParen(tokens,opening,limit) {
    let depth=0;
    for (let index=opening;index<limit;index++) {
        if (tokens[index]==='(') depth++;
        else if (tokens[index]===')' && --depth===0) return index;
    }
    return -1;
}

/** Locate one top-level PHP operator without crossing nested expressions.
 * @param {string[]} tokens Complete PHP token values.
 * @param {number} start First token in bounded expression.
 * @param {number} end Exclusive expression end.
 * @param {string} operator Exact operator token.
 * @returns {number} Token index or -1 when absent.
 */
function phpTopLevelOperator(tokens,start,end,operator) {
    let paren=0,bracket=0,brace=0;
    for (let index=start;index<end;index++) {
        const token=tokens[index];
        if (token===operator && paren===0 && bracket===0 && brace===0) return index;
        if (token==='(') paren++;
        else if (token===')') paren--;
        else if (token==='[') bracket++;
        else if (token===']') bracket--;
        else if (token==='{') brace++;
        else if (token==='}') brace--;
    }
    return -1;
}

/** Compute declaration names that no selected runtime code can observe.
 * Type: bounded owner-local PHP symbol analysis. Scope: loaded or loadable paths only.
 * Consumers: projectPhpDeclarations. Rationale: permit a top-level declaration suffix to be removed
 * only after existence probes, reflective observations, collisions and runtime boundaries are closed.
 * @param {Map<string,{content:string,parsed:object,owned:object}>} entries Final owner source closure.
 * @param {Map<string,Set<string>>} reachableByPath Symbols reached from exact workload roots.
 * @param {Map<string,Map<number,string[]>>} observerProofs Exact token-indexed finite observer proofs.
 * @param {Map<string,Set<string>>} symbolIndex Loaded or loadable PHP symbol owners.
 * @param {Array<{path:string,detail:string}>} [evidence] Exact reached observer sites for diagnostics.
 * @returns {Set<string>} Unique unreachable function symbols safe for suffix identity normalization.
 */
function phpUnobservableFunctionSymbols(entries,reachableByPath,observerProofs,symbolIndex,evidence=[]) {
    const observed=new Set(),counts=new Map(),declarations=[];
    const observedSourcePaths=new Set();
    let allObserved=false;
    const recordSite=(path,entry,raw,index,detail)=>{
        const offset=raw[index]?.start??0;
        const line=entry.content.slice(0,offset).split('\n').length;
        const excerpt=entry.content.split('\n')[line-1]?.trim().slice(0,160)??'';
        evidence.push({path,detail:detail+' at line '+line+': '+excerpt});
    };
    const observationPrimitives=new Set(['reflectionfunction','reflectionmethod','reflectionparameter',
        'get_defined_functions','get_declared_functions']);
    for (const [path,entry] of entries) {
        const raw=phpTokens(entry.content);
        if (!raw || !entry.owned.supported) {
            allObserved=true;
            evidence.push({path,detail:'PHP declaration observer scan is unsupported; declaration names remain binding'});
            continue;
        }
        const tokens=phpTokenValues(raw),reachable=reachableByPath.get(path)??new Set();
        const proofs=observerProofs.get(path)??new Map();
        for (let index=0;index<tokens.length;index++) {
            const value=tokens[index].toLowerCase();
            const alias=entry.parsed.aliases.get(value);
            if (value==='__file__') {
                const unit=phpInnermostUnit(entry.owned.units,index);
                if (!unit || unit.kind!=='class' && reachable.has(unit.symbol)) {
                    observedSourcePaths.add(path);
                    recordSite(path,entry,raw,index,'source-file constant is reachable');
                }
                continue;
            }
            const aliasName=alias?.replace(/^\\/,'').split('\\').at(-1);
            if (observationPrimitives.has(value) || observationPrimitives.has(aliasName)
                || alias==='get_defined_functions') {
                const unit=phpInnermostUnit(entry.owned.units,index);
                if (!unit || unit.kind!=='class' && reachable.has(unit.symbol)) {
                    allObserved=true;
                    recordSite(path,entry,raw,index,'global function reflection/enumeration is reachable');
                }
                continue;
            }
            const builtin=alias==='function_exists'||alias==='is_callable'
                ? alias
                : value==='function_exists'||value==='is_callable' ? value : null;
            if (!builtin || tokens[index+1]!=='(' || ['->','?->','::'].includes(tokens[index-1])) continue;
            const unit=phpInnermostUnit(entry.owned.units,index);
            if (unit && (unit.kind==='class' || !reachable.has(unit.symbol))) continue;
            const namespaceTarget=entry.parsed.namespace
                ? entry.parsed.namespace.toLowerCase()+'\\'+builtin : builtin;
            if (symbolIndex.has(namespaceTarget) && !alias
                && !(tokens[index-1]==='\\' && !/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index-2]??''))) {
                recordSite(path,entry,raw,index,'name observation may resolve to a repository function');
                allObserved=true;continue;
            }
            if (proofs.has(index)) {
                for (const name of proofs.get(index)??[]) observed.add(name.replace(/^\\/,'').toLowerCase());
                continue;
            }
            const close=phpMatchingParen(tokens,index+1,tokens.length);
            const comma=close<0?-1:phpTopLevelOperator(tokens,index+2,close,',');
            const argEnd=comma<0?close:comma;
            const literal=close<0?null:phpObserverLiteralString(tokens,index+2,argEnd,entry.parsed.namespace);
            if (builtin==='function_exists' && literal!==null) {
                observed.add(literal.replace(/^\\/,'').toLowerCase());
            } else if (builtin==='is_callable' && literal!==null && !literal.includes('::')) {
                observed.add(literal.replace(/^\\/,'').toLowerCase());
            } else {
                recordSite(path,entry,raw,index,builtin+' has an unproved callable value');
                allObserved=true;
            }
        }
        for (const unit of entry.owned.units) {
            if (unit.kind!=='function') continue;
            counts.set(unit.symbol,(counts.get(unit.symbol)??0)+1);
            declarations.push({path,entry,unit});
        }
    }
    if (allObserved) return new Set();
    const safe=new Set();
    for (const {path,entry,unit} of declarations) {
        if (observedSourcePaths.has(path) || (reachableByPath.get(path)??new Set()).has(unit.symbol)
            || observed.has(unit.symbol) || counts.get(unit.symbol)!==1
            || !isUnconditionalTopLevelPhpFunction(phpTokens(entry.content)??[],unit)) continue;
        const owners=symbolIndex.get(unit.symbol);
        if (!(owners instanceof Set) || owners.size!==1 || !owners.has(path)) continue;
        safe.add(unit.symbol);
    }
    return safe;
}

/** Decode one bounded literal or namespace-plus-literal observer argument.
 * @param {string[]} tokens PHP token values.
 * @param {number} start First argument token.
 * @param {number} end Exclusive argument end.
 * @param {string} namespace Lexical namespace.
 * @returns {string|null} Exact string value or null for a dynamic expression.
 */
function phpObserverLiteralString(tokens,start,end,namespace) {
    if (start>=end) return null;
    let value='',expectPart=true;
    for (let index=start;index<end;index++) {
        if (expectPart) {
            if (tokens[index]==='__NAMESPACE__') value+=namespace;
            else {
                const part=decodePhpCatalogString(tokens[index]);
                if (part===null) return null;
                value+=part;
            }
        } else if (tokens[index]!=='.') return null;
        expectPart=!expectPart;
    }
    return expectPart?null:value;
}

/** Confirm a function declaration is unconditionally file-scope code.
 * Type: offset-preserving PHP token check. Scope: one named function.
 * Consumers: phpUnobservableFunctionSymbols. Rationale: conditional, nested and bracketed-namespace declarations keep their binding effects.
 * @param {Array<{value:string,start:number,end:number}>} raw PHP tokens.
 * @param {{kind:string,tokenStart:number}} unit Candidate declaration unit.
 * @returns {boolean} Whether the function begins at brace depth zero with no alternative syntax.
 */
function isUnconditionalTopLevelPhpFunction(raw,unit) {
    if (!raw.length || unit.kind!=='function') return false;
    const tokens=phpTokenValues(raw),alternativeEndings=new Set(['endif','endwhile','endfor',
        'endforeach','endswitch']);
    if (unit.tokenStart>0 && ![';','}'].includes(tokens[unit.tokenStart-1])) return false;
    if (tokens.some(value=>alternativeEndings.has(value.toLowerCase()))) return false;
    let depth=0;
    for (let index=0;index<unit.tokenStart;index++) {
        if (tokens[index]==='{') depth++;
        else if (tokens[index]==='}') depth--;
        if (depth<0) return false;
    }
    return depth===0;
}

/** Build a behavior projection retaining load effects and selected callable declarations.
 * @param {string} source Complete PHP source bytes.
 * @param {Set<string>} reachable Qualified callable symbols owned by this file.
 * @param {Set<string>} [knownModules=new Set()] Immutable module names reachable through the proven loader.
 * @param {ReturnType<typeof phpRuntimeSymbols>} [parsed=phpRuntimeSymbols(source)] Cached token-derived source inventory.
 * @param {ReturnType<typeof phpDeclarationUnits>} [ownership=phpDeclarationUnits(source,parsed)] Cached callable ownership ranges.
 * @param {Set<string>} [unobservableFunctions=new Set()] Closed-graph proof of unobserved declaration names.
 * @returns {{source:string,identity:string,evidence:string[]}|null} Diagnostic source preserving line offsets, or null when source bounds are unsupported.
 */
function projectPhpDeclarations(source,reachable,knownModules=new Set(),
    parsed=phpRuntimeSymbols(source),ownership=phpDeclarationUnits(source,parsed),
    unobservableFunctions=new Set()) {
    if (!ownership.supported) return null;
    const raw=phpTokens(source)??[];
    if (raw.some(token=>[
        'ReflectionFunction','ReflectionMethod','ReflectionParameter','get_defined_functions',
        'get_defined_classes','get_declared_classes','get_declared_traits','get_declared_interfaces',
    ].some(name=>name.toLowerCase()===token.value.toLowerCase()))) return null;
    if (parsed.dynamicCalls.some(call=>{
        const unit=phpInnermostUnit(ownership.units,call.tokenIndex);
        if (isLocalClosureCall(source,call,unit)) return false;
        return (!unit || reachable.has(unit.symbol))
            && !(call.name==='loadDependencies' && call.module && knownModules.has(call.module));
    })) return null;
    const sourceEdits=[];
    const identityEdits=[];
    const suffixCandidates=ownership.units.filter(unit=>unit.kind==='function'
        && !reachable.has(unit.symbol) && unobservableFunctions.has(unit.symbol)
        && isUnconditionalTopLevelPhpFunction(raw,unit));
    const orderedFunctions=ownership.units.filter(unit=>unit.kind==='function')
        .sort((left,right)=>left.tokenStart-right.tokenStart);
    const trailing=suffixCandidates.filter(unit=>unit.tokenEnd===raw.length-1
        && source.slice(unit.end).trim()==='');
    const removableSuffixes=[];
    if (trailing.length===1) {
        let next=trailing[0];
        removableSuffixes.unshift(next);
        for (let cursor=orderedFunctions.indexOf(next)-1;cursor>=0;cursor--) {
            const previous=orderedFunctions[cursor];
            if (!suffixCandidates.includes(previous)) break;
            const doc=attachedFunctionDocblock(source,next.start);
            const nextStart=doc?.start??next.start;
            if (source.slice(previous.end,nextStart).trim()!=='') break;
            removableSuffixes.unshift(previous);
            next=previous;
        }
    }
    const removableSuffixSet=new Set(removableSuffixes);
    const suffixStart=removableSuffixes.length
        ? raw[removableSuffixes[0].tokenStart-1]?.end ?? null : null;
    if (removableSuffixes.length && suffixStart===null) removableSuffixSet.clear();
    const importIdentityEdits=[];
    for (const unit of ownership.units) {
        if (unit.kind!=='function' || reachable.has(unit.symbol)) continue;
        const blank=source.slice(unit.bodyStart+1,unit.bodyEnd).replace(/[^\r\n]/g,' ');
        sourceEdits.push({start:unit.bodyStart+1,end:unit.bodyEnd,replacement:blank});
        const nameToken=raw[unit.tokenStart+1]?.value==='&'?raw[unit.tokenStart+2]:raw[unit.tokenStart+1];
        if (!nameToken) return null;
        const byReference=raw[unit.tokenStart+1]?.value==='&'?'&':'';
        const doc=attachedFunctionDocblock(source,unit.start);
        if (!removableSuffixSet.has(unit)) {
            identityEdits.push({start:doc?.start ?? unit.start,end:unit.end,
                replacement:'function '+byReference+nameToken.value+'(){}'});
        }
    }
    const imports=phpImportRanges(source,ownership.units);
    const omitted=[...sourceEdits,...imports].sort((a,b)=>a.start-b.start);
    const usedTokens=new Set();
    let range=0;
    for (const token of raw) {
        while (range<omitted.length && omitted[range].end<=token.start) range++;
        if (range===omitted.length || token.start<omitted[range].start) {
            usedTokens.add(token.value.toLowerCase());
        }
    }
    if (usedTokens.has('__line__') || usedTokens.has('__file__')) return null;
    for (const imported of imports) {
        const used=imported.aliases.some(alias=>usedTokens.has(alias));
        if (!used) {
            const blank=source.slice(imported.start,imported.end).replace(/[^\r\n]/g,' ');
            sourceEdits.push({start:imported.start,end:imported.end,replacement:blank});
            const lineStart=source.lastIndexOf('\n',imported.start-1)+1;
            const newline=source.indexOf('\n',imported.end);
            const lineEnd=newline<0 ? source.length : newline;
            const standalone=!source.slice(lineStart,imported.start).trim()
                && !source.slice(imported.end,lineEnd).trim();
            importIdentityEdits.push(standalone
                ? {start:lineStart,end:newline<0 ? lineEnd : newline+1,replacement:''}
                : {start:imported.start,end:imported.end,replacement:''});
        }
    }
    if (removableSuffixSet.size) {
        const overlappingImports=importIdentityEdits.filter(edit=>edit.start<source.length
            && edit.end>suffixStart);
        const mergedStart=overlappingImports.length
            ? Math.min(suffixStart,...overlappingImports.map(edit=>edit.start)) : suffixStart;
        const clippedImports=overlappingImports.filter(edit=>edit.start<suffixStart)
            .map(edit=>({start:edit.start-mergedStart,end:Math.min(edit.end,suffixStart)-mergedStart,
                replacement:edit.replacement}));
        const normalizedPrefix=clippedImports.length
            ? applyProjectionEdits(source.slice(mergedStart,suffixStart),clippedImports)
            : source.slice(mergedStart,suffixStart);
        identityEdits.push(...importIdentityEdits.filter(edit=>!overlappingImports.includes(edit)));
        identityEdits.push({start:mergedStart,end:source.length,
            replacement:normalizedPrefix+(source.endsWith('\n')?'\n':'')});
    } else identityEdits.push(...importIdentityEdits);
    return {source:applyProjectionEdits(source,sourceEdits),
        identity:applyProjectionEdits(source,identityEdits),evidence:[
        'PHP tokens bound every named declaration and its references',
        'top-level effects, class declarations and reachable declaration bytes remain binding',
        'unreachable function bodies and adjacent PHPDoc/signatures are normalized while symbol names remain',
        ...(removableSuffixSet.size?['a trailing run of uniquely owned unobservable top-level functions is removed after closed-graph existence analysis']:[]),
        'imports unused by retained PHP units are removed from identity; diagnostic source preserves original line offsets',
    ]};
}

/** Build projected source in one pass over its non-overlapping source ranges.
 * @param {string} source Complete original source bytes.
 * @param {Array<{start:number,end:number,replacement:string}>} edits Original source offset ranges.
 * @returns {string} Edited source, or throws for overlapping/out-of-range ownership evidence.
 */
function applyProjectionEdits(source,edits) {
    if (!edits.length) return source;
    const parts=[];
    let cursor=0;
    for (const {start,end,replacement} of [...edits].sort((a,b)=>a.start-b.start)) {
        if (start<cursor || end<start || end>source.length) {
            throw new Error('BLOCKED PHP declaration projection has overlapping or invalid source ranges.');
        }
        parts.push(source.slice(cursor,start),replacement);
        cursor=end;
    }
    parts.push(source.slice(cursor));
    return parts.join('');
}

/** Resolve one source-level symbol reference against the immutable PHP inventory.
 * @param {{name:string,kind:'function'|'class'}} reference Parsed PHP reference.
 * @param {{namespace:string,aliases:Map<string,string>}} sourceInfo Namespace and import aliases of the referring file.
 * @param {Map<string,Set<string>>} symbols Immutable symbol-to-path inventory.
 * @returns {Set<string>} Exact declaration paths, or an empty set for external symbols.
 */
function resolvePhpSymbol(reference,sourceInfo,symbols) {
    const name=reference.name.replace(/^\\/,'').toLowerCase();
    const first=name.split('\\')[0];
    const alias=(reference.aliases??sourceInfo.aliases).get(first);
    const namespace=(reference.namespace??sourceInfo.namespace).toLowerCase();
    const candidates=reference.name.startsWith('\\') ? [name]
        : alias ? [name.replace(first,alias)]
            : namespace ? [namespace+'\\'+name,name]
                : [name];
    const paths=new Set();
    for (const candidate of candidates) for (const path of symbols.get(candidate)??[]) paths.add(path);
    return paths;
}

/** Resolve one name to its canonical imported or namespace-qualified form.
 * @param {{name:string,namespace?:string,aliases?:Map<string,string>}} reference Source-level PHP identifier.
 * @param {{namespace:string,aliases:Map<string,string>}} sourceInfo Namespace and import aliases.
 * @returns {string} One lowercase qualified PHP symbol name.
 */
function phpResolveQualifiedName(reference,sourceInfo) {
    const name=reference.name.replace(/^\\/,'').toLowerCase();
    if (reference.name.startsWith('\\')) return name;
    const first=name.split('\\')[0];
    const alias=(reference.aliases??sourceInfo.aliases).get(first);
    const namespace=(reference.namespace??sourceInfo.namespace).toLowerCase();
    return alias?name.replace(first,alias):namespace?namespace+'\\'+name:name;
}

/** Read literal and unresolved PHP include edges from one exact immutable source.
 * @param {string} source Complete PHP source bytes.
 * @param {string} path Canonical repository path containing the source.
 * @returns {{targets:readonly string[],unresolved:readonly {expression:string,target:string,count:number}[]}} Cached static include graph edges.
 */
function runtimeStaticEdges(source,path) {
    const key=path+'\0'+source;
    if (PHP_RUNTIME_EDGE_CACHE.has(key)) {
        const cached=PHP_RUNTIME_EDGE_CACHE.get(key);
        PHP_RUNTIME_EDGE_CACHE.delete(key);
        PHP_RUNTIME_EDGE_CACHE.set(key,cached);
        return cached;
    }
    const edges=phpStaticEdges(source,path);
    const cacheBytes=Buffer.byteLength(key,'utf8');
    if (cacheBytes>MAX_RUNTIME_EDGE_CACHE_BYTES) return edges;
    while (PHP_RUNTIME_EDGE_CACHE.size>=MAX_RUNTIME_EDGE_CACHE_ENTRIES
        || phpRuntimeEdgeCacheBytes+cacheBytes>MAX_RUNTIME_EDGE_CACHE_BYTES) {
        const oldest=PHP_RUNTIME_EDGE_CACHE.keys().next().value;
        if (oldest===undefined) break;
        phpRuntimeEdgeCacheBytes-=Buffer.byteLength(oldest,'utf8');
        PHP_RUNTIME_EDGE_CACHE.delete(oldest);
    }
    PHP_RUNTIME_EDGE_CACHE.set(key,edges);
    phpRuntimeEdgeCacheBytes+=cacheBytes;
    return edges;
}

/** Prove an exact set of unsupported include operands before applying a source-specific mapping.
 * @param {Array<{expression:string,target:string,count:number}>} actual Parser-reported operands.
 * @param {Array<[string,number]>} expected Exact normalized operand and occurrence pairs.
 * @returns {boolean} Whether the complete actual operand multiset equals the expected set.
 */
function exactDynamicPhpOperands(actual,expected) {
    if (actual.length!==expected.length) return false;
    const observed=new Map(actual.map(edge=>[edge.expression,edge.count]));
    return expected.every(([expression,count])=>observed.get(expression)===count);
}

/** Resolve only the source-bounded dynamic file loaders admitted by their literal producers.
 * @param {string} path Runtime source path containing a dynamic include.
 * @param {string} source Complete caller source.
 * @param {Array<{expression:string,target:string,count:number}>} unresolved Exact unsupported include operands.
 * @param {Set<string>} treePaths Complete immutable repository path inventory.
 * @param {function(string):(?string|object)} readSource Complete immutable source reader.
 * @param {Record<string,unknown>} plan Parsed generated runtime plan.
 * @param {Set<string>} ownerPaths Registered owner runtime path set.
 * @returns {{handled:boolean,targets:string[]}} Proven local paths, or an unhandled edge for conservative reporting.
 */
function knownDynamicPhpTargets(path,source,unresolved,treePaths,readSource,plan,ownerPaths) {
    const listed=predicate=>[...treePaths].filter(predicate).sort();
    if (path==='app/runtime/autoload.php'
        && source.includes("$prefix = 'Gallery\\\\Core\\\\';")
        && source.includes("$path = __DIR__ . '/' . $name . '.php';")
        && source.includes('require_once $path;')
        && source.includes("preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)")) {
        if (!exactDynamicPhpOperands(unresolved,[['$path',1]])) return {handled:false,targets:[]};
        const candidates=listed(item=>/^app\/runtime\/[A-Za-z_][A-Za-z0-9_]*\.php$/.test(item)
            && item!=='app/runtime/autoload.php');
        const targets=[];
        for (const candidate of candidates) {
            const raw=readSource(candidate);
            const content=typeof raw==='string'?raw:raw?.content;
            if (content===null || typeof content!=='string') return {handled:false,targets:[]};
            const className=candidate.split('/').at(-1).slice(0,-4).toLowerCase();
            if (phpRuntimeSymbols(content).classes.includes('gallery\\core\\'+className)) {
                targets.push(candidate);
            }
        }
        return {handled:targets.length>0,targets};
    }
    if (path==='app/bootstrap/configuration.php'
        && source.includes('$configFile = cms_config_path();')
        && source.includes("$configFile = dirname(__DIR__, 2) . '/config.example.php';")
        && source.includes('$loaded = require $configFile;')) {
        if (!exactDynamicPhpOperands(unresolved,[['$configFile',1]])) return {handled:false,targets:[]};
        return {handled:treePaths.has('config.example.php'),targets:['config.example.php']};
    }
    if (path==='app/services/site_url.php'
        && source.includes('$path = cms_config_path();')
        && source.includes('$config = require $path;')) {
        if (!exactDynamicPhpOperands(unresolved,[['$path',1]])) return {handled:false,targets:[]};
        return {handled:treePaths.has('config.example.php'),targets:['config.example.php']};
    }
    if (path==='app/runtime/ModuleLoader.php'
        && source.includes("require_once $this->root . '/' . $file;")
        && source.includes('private function loadComposed(')
        && source.includes('!is_file($resolved)')
        && source.includes('Invalid composed runtime module entrypoint:')) {
        if (!exactDynamicPhpOperands(unresolved,[["$this->root . '/' . $file",2]])) {
            return {handled:false,targets:[]};
        }
        return {handled:true,targets:[...ownerPaths].filter(path=>plan.file_order.includes(path))};
    }
    if (path==='app/migration_repairs.php'
        && source.includes('$projectRoot = dirname(__DIR__);')
        && source.includes("require_once $projectRoot . '/app/helpers.php';")
        && source.includes("require_once $projectRoot . '/app/models/public_paths.php';")
        && source.includes("require_once $projectRoot . '/app/services/public_paths.php';")) {
        if (!exactDynamicPhpOperands(unresolved,[
            ["$projectRoot . '/app/helpers.php'",1],
            ["$projectRoot . '/app/models/public_paths.php'",1],
            ["$projectRoot . '/app/services/public_paths.php'",1],
        ])) return {handled:false,targets:[]};
        return {handled:true,targets:[
            'app/helpers.php','app/models/public_paths.php','app/services/public_paths.php',
        ]};
    }
    if (/^database\/migrations\/.+\.php$/.test(path)
        && /\$projectRoot\s*=\s*dirname\(__DIR__,\s*2\);/.test(source)
        && /require_once\s*\$projectRoot\s*\.\s*'\/app\/(?:migration_repairs|services\/update_server_policy_reconciliation)\.php'/.test(source)) {
        const match=/require_once\s*\$projectRoot\s*\.\s*'([^']+)'/.exec(source);
        if (!match) return {handled:false,targets:[]};
        if (!exactDynamicPhpOperands(unresolved,[[`$projectRoot . '${match[1]}'`,1]])) {
            return {handled:false,targets:[]};
        }
        const target=match[1].replace(/^\//,'');
        return {handled:treePaths.has(target),targets:[target]};
    }
    if (path==='app/migration_definitions.php'
        && source.includes("$files = glob(rtrim($migrationPath, '/\\\\') . '/*.php') ?: [];")
        && source.includes('$definition = require $file;')) {
        if (!exactDynamicPhpOperands(unresolved,[['$file',1]])) return {handled:false,targets:[]};
        const callerSource=readSource('app/migrations.php');
        const caller=typeof callerSource==='string'?callerSource:callerSource?.content??'';
        if (!caller.includes("discover_migration_files(dirname(__DIR__) . '/database/migrations')")) {
            return {handled:false,targets:[]};
        }
        const targets=listed(item=>/^database\/migrations\/.+\.php$/.test(item));
        return {handled:targets.length>0,targets};
    }
    if (path==='app/services/translations.php'
        && source.includes("return dirname(__DIR__) . '/lang';")
        && source.includes("elseif (is_file($base . '.php'))")
        && source.includes("$values = require $base . '.php';")
        && /const\s+CMS_SELECTABLE_LANGUAGES\s*=\s*\['en',\s*'cs',\s*'de',\s*'sv'\]/.test(source)) {
        if (!exactDynamicPhpOperands(unresolved,[["$base . '.php'",1]])) return {handled:false,targets:[]};
        const allowed=new Set(['en','cs','de','sv']);
        const targets=listed(item=>{
            const match=/^app\/lang\/([a-z]{2})\.(?:json|php)$/.exec(item);
            return match!==null && allowed.has(match[1]);
        });
        return {handled:targets.length>0,targets};
    }
    return {handled:false,targets:[]};
}

/** Resolve graph-owned paths against both generated runtime plans.
 * A modified registered PHP file may be disjoint when both plans register it
 * outside both protected closures. Other paths need a narrow blob proof or remain
 * unresolved for the fail-closed policy.
 *
 * @param {string} beforePlan Immutable prior generated PHP literal plan bytes.
 * @param {string} afterPlan Immutable candidate generated PHP literal plan bytes.
 * @param {string[]} paths Changed canonical repository paths, including both names for renames.
 * @param {Set<string>} modifiedPaths Paths with an ordinary Git modification on both sides.
 * @param {function(string,string):(?string)} [readBlob] Immutable regular-PHP blob reader with caller-verified type and mode.
 * @param {Map<string,{reason:string,evidence:string[]}>} [evidence] Optional proof details.
 * @param {{listPaths:function('before'|'after'):Set<string>|string[],before:object,after:object}} [runtimeOptions] Optional paired immutable runtime inventories carrying declaration indexes for presentation and rename proofs.
 * @returns {Map<string,string[]>} Resolved paths and their required owners.
 */
export function deriveRuntimeCapacityImpact(beforePlan,afterPlan,paths,modifiedPaths,readBlob,evidence,runtimeOptions) {
    if (!(evidence instanceof Map) && evidence && typeof evidence==='object') {
        runtimeOptions=evidence;
        evidence=runtimeOptions.proofs instanceof Map?runtimeOptions.proofs:undefined;
    }
    const before=parseClosures(beforePlan),after=parseClosures(afterPlan);
    if (!Array.isArray(paths) || !paths.every(path=>typeof path==='string' && isCanonicalRepoPath(path))) {
        throw new Error('BLOCKED capacity dependency paths are missing or malformed.');
    }
    const archiveClosure=new Set([...before.archive,...after.archive]);
    const exportClosure=new Set([...before.exportOwners,...after.exportOwners]);
    const adminLogClosure=new Set([...before.adminLogs,...after.adminLogs]);
    const sharedRuntimeClosure=new Set([...before.sharedRuntime,...after.sharedRuntime]);
    const impact=new Map();
    for (const path of new Set(paths)) {
        const disjoint=!archiveClosure.has(path) && !exportClosure.has(path) && !adminLogClosure.has(path);
        const ordinary=modifiedPaths instanceof Set && modifiedPaths.has(path) && /^app\/.+\.php$/.test(path);
        const catalog=/^app\/lang\/[A-Za-z0-9_-]+\.php$/.test(path);
        const view=/^app\/views\/.+\.php$/.test(path);
        if (view && disjoint && (before.registered.has(path) || after.registered.has(path))) {
            const oldSource=regularPhpBlob(readBlob?.('before',path));
            const newSource=regularPhpBlob(readBlob?.('after',path));
            const presentBefore=before.registered.has(path);
            const presentAfter=after.registered.has(path);
            const oldEffects=oldSource===null?null:phpTopLevelEffects(oldSource);
            const newEffects=newSource===null?null:phpTopLevelEffects(newSource);
            const beforeSymbols=runtimeOptions?.before?.symbolIndex;
            const afterSymbols=runtimeOptions?.after?.symbolIndex;
            const oldDeclarations=oldSource!==null
                && hasUnambiguousPhpDeclarations(oldSource,path,beforeSymbols);
            const newDeclarations=newSource!==null
                && hasUnambiguousPhpDeclarations(newSource,path,afterSymbols);
            const samePresentSource=presentBefore && presentAfter
                && oldEffects!==null && newEffects!==null
                && JSON.stringify(oldEffects)===JSON.stringify(newEffects)
                && oldDeclarations && newDeclarations;
            const standaloneAddOrRemove=presentBefore!==presentAfter
                && (presentBefore?oldSource!==null && isDeclarationOnlyPhp(oldSource) && oldDeclarations
                    :newSource!==null && isDeclarationOnlyPhp(newSource) && newDeclarations);
            if (samePresentSource || standaloneAddOrRemove) {
                impact.set(path,[]);
                evidence?.set(path,{reason:'runtime-graph-disjoint-presentation',evidence:[
                    'path is registered in at least one immutable runtime plan',
                    'path is outside archive, export, and Admin log closures in both plans',
                    'named declarations are unambiguous and either top-level effects are unchanged or a standalone PHP declaration file was added, removed, or renamed',
                ]});
                continue;
            }
        }
        if (ordinary && typeof readBlob==='function' && (disjoint || catalog)) {
            const oldSource=regularPhpBlob(readBlob('before',path));
            const newSource=regularPhpBlob(readBlob('after',path));
            if (catalog) {
                if (isLiteralPhpCatalog(oldSource) && isLiteralPhpCatalog(newSource)) {
                    impact.set(path,[]);
                    evidence?.set(path,{reason:'literal-translation-catalog',evidence:['both immutable blobs return a dictionary of literal strings']});
                }
                continue;
            }
            if (oldSource!==null && newSource!==null
                && path==='app/bootstrap.php' && isVersionOnlyChange(oldSource,newSource)) {
                impact.set(path,[]);
                evidence?.set(path,{reason:'cms-version-only',evidence:['immutable regular PHP blobs differ only in one canonical numeric CMS_VERSION literal; all other source bytes match']});
                continue;
            }
            if (oldSource!==null && newSource!==null
                && path==='app/controllers/admin_cron.php'
                && isLogNavigationArmAddition(oldSource,newSource)) {
                impact.set(path,[]);
                evidence?.set(path,{reason:'read-only-log-navigation',evidence:['immutable controller blobs differ only by one safe task-to-Admin-route url_for match arm and its attached docblock']});
                continue;
            }
            if (path!=='app/controllers/admin_cron.php'
                && before.registered.has(path) && after.registered.has(path)
                && isIsolatedPresentationEdit(oldSource,newSource)) {
                impact.set(path,[]);
                evidence?.set(path,{reason:'runtime-graph-disjoint',evidence:['path is outside the owner closures in both plans','source edit is trivia or a literal display line inside a body']});
                continue;
            }
        }
        if (exportClosure.has(path) && isExportWorkerPath(path)) {
            impact.set(path,['export']);
            evidence?.set(path,{reason:'export-worker-module-root',evidence:['path is directly registered under an existing Admin log or maintenance owner module','dedicated log-export model/service path']});
        } else if (sharedRuntimeClosure.has(path)) {
            impact.set(path,['archive','export']);
            evidence?.set(path,{reason:'shared-runtime-module-root',evidence:['path belongs to a module in both archive work and Admin log route closures']});
        } else if (archiveClosure.has(path) && exportClosure.has(path)) {
            impact.set(path,['archive','export']);
        } else if (archiveClosure.has(path)) {
            impact.set(path,['archive']);
        } else if (exportClosure.has(path)) {
            impact.set(path,['export']);
        } else if (typeof readBlob!=='function' && ordinary && /^app\/views\//.test(path)
            && before.registered.has(path) && after.registered.has(path) && disjoint) {
            impact.set(path,[]);
        }
    }
    return impact;
}
