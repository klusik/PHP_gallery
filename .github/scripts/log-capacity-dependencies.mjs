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
    const moduleClosure=root=>{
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
        visit(root);return names;
    };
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

/** A deterministic owner-specific subset of the generated module plan.
 * @typedef {{schema_version:number,route_modules:Record<string,string>,file_order:string[],modules:Array<{name:string,depends:string[],files:string[]}>,sharedRuntimeFiles:string[],sourceEdges:Array<{from:string,to:string,kind:string}>}} RuntimeOwnerModulePlan
 */
/** One runtime owner's source paths and unresolved evidence.
 * @typedef {{paths:Set<string>,unresolvedReasons:string[],modulePlan:RuntimeOwnerModulePlan|null}} RuntimeOwnerEntry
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
 * @returns {RuntimeOwnerInventoryResult} Owner paths, graph evidence and a non-fingerprinted declaration index.
 */
export function runtimeOwnerInventory(source,readBlob,side,listPaths,workloadPaths) {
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
        const workloadFor=owner=>{
            const key=`capacity:${owner}`;
            const paths=workloadPaths instanceof Map
                ? workloadPaths.get(key)??workloadPaths.get(owner)
                : workloadPaths?.[key]??workloadPaths?.[owner];
            return new Set(Array.isArray(paths)?paths.filter(isCanonicalRepoPath)
                : paths instanceof Set?[...paths].filter(isCanonicalRepoPath):[]);
        };
        const inventory={};
        let treePaths=null;
        let symbolInventory=null;
        const sourceCache=new Map();
        const readSource=path=>{
            if (sourceCache.has(path)) return sourceCache.get(path);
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
                    for (const symbol of [...parsed.functions,...parsed.classes]) {
                        if (!symbolInventory.has(symbol)) symbolInventory.set(symbol,new Set());
                        symbolInventory.get(symbol).add(path);
                    }
                    sourceCache.set(path,{content,parsed});
                }
            }
        }
        for (const owner of ['archive','export']) {
            const paths=ownerPaths[owner];
            const ownerModuleNames=ownerModules[owner];
            const workload=workloadFor(owner);
            const queue=[...new Set([...paths,...workload])].sort();
            const processed=new Set();
            while (queue.length>0 && queue.length<=MAX_RUNTIME_SYMBOL_FILES) {
                const path=queue.shift();
                if (processed.has(path)) continue;
                processed.add(path);
                if (typeof readBlob!=='function' || typeof side!=='string') continue;
                const cached=sourceCache.get(path);
                const content=typeof cached==='string' ? cached : cached?.content ?? readSource(path);
                if (content===null || Buffer.byteLength(content,'utf8')>MAX_PLAN_BYTES) {
                    unresolved[owner].push('runtime module source is missing, non-regular, or oversized: '+path);
                    continue;
                }
                if (!path.endsWith('.php')) continue;
                const inspectRuntimePath=paths.has(path);
                if (inspectRuntimePath) {
                    const edges=phpStaticEdges(content,path);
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
                const inspectCalls=workload.has(path);
                if (inspectCalls && path.startsWith('app/')) for (const reason of parsed.unresolved) {
                    unresolved[owner].push(reason+' '+path);
                }
                if (inspectCalls && path.startsWith('app/')) for (const call of parsed.dynamicCalls) {
                    if (call.name==='loadDependencies' && call.module && Object.hasOwn(plan.modules,call.module)) {
                        sourceEdges[owner].push({from:path,to:'module:'+call.module,kind:'module-load'});
                        const visit=(name,active=new Set())=>{
                            if (active.has(name)) {
                                unresolved[owner].push('dynamic module loader reaches a cycle: '+name);
                                return;
                            }
                            if (ownerModuleNames.has(name)) return;
                            ownerModuleNames.add(name);
                            const next=new Set(active);next.add(name);
                            for (const dependency of plan.modules[name].depends) visit(dependency,next);
                            for (const file of plan.modules[name].files) if (!paths.has(file)) {
                                paths.add(file);queue.push(file);
                            }
                        };
                        visit(call.module);
                    } else {
                        unresolved[owner].push('unresolved dynamic PHP call in '+path+': '+call.name+'.');
                    }
                }
                if (inspectCalls && symbolInventory instanceof Map) for (const reference of parsed.references) {
                    const targets=resolvePhpSymbol(reference,parsed,symbolInventory);
                    if (targets.size>1) unresolved[owner].push('PHP symbol collision for '+reference.name+' in '+path+'.');
                    for (const target of targets) {
                        sourceEdges[owner].push({from:path,to:target,kind:'php-'+reference.kind});
                        if (!paths.has(target)) { paths.add(target);queue.push(target); }
                    }
                }
            }
            if (queue.length>MAX_RUNTIME_SYMBOL_FILES) unresolved[owner].push(
                'resolved PHP runtime dependency closure exceeds its bounded path count.');
            const modules=[...ownerModuleNames]
                .sort().map(name=>({name,depends:[...plan.modules[name].depends],
                    files:plan.modules[name].files.filter(path=>paths.has(path))}));
            const moduleNames=new Set(modules.map(module=>module.name));
            const routePattern=owner==='export'
                ? /(?:^|_)export(?:_|$)/i : /(?:archive|maintenance|cron)/i;
            const uniqueEdges=new Map(sourceEdges[owner].map(edge=>[
                edge.from+'\0'+edge.to+'\0'+edge.kind,edge,
            ]));
            const effectivePlan={schema_version:plan.schema_version,
                route_modules:Object.fromEntries(Object.entries(plan.route_modules ?? {})
                    .filter(([route,module])=>moduleNames.has(module) && routePattern.test(route))),
                file_order:(plan.file_order ?? []).filter(path=>paths.has(path)),modules,
                sharedRuntimeFiles:SHARED_RUNTIME_PATHS.filter(path=>paths.has(path)),
                sourceEdges:[...uniqueEdges.values()].sort((a,b)=>a.from.localeCompare(b.from)
                    || a.to.localeCompare(b.to) || a.kind.localeCompare(b.kind))};
            if (treePaths instanceof Set) {
                for (const path of paths) if (!treePaths.has(path)) {
                    unresolved[owner].push('runtime module path is absent from immutable tree: '+path);
                }
            }
            inventory[owner]={paths,unresolvedReasons:[...new Set(unresolved[owner])].sort(),
                modulePlan:effectivePlan};
        }
        return {...inventory,symbolIndex:symbolInventory??new Map()};
    } catch (error) {
        const reason=error instanceof Error ? error.message : String(error);
        return {
            archive:{paths:new Set(),unresolvedReasons:[reason],modulePlan:null},
            export:{paths:new Set(),unresolvedReasons:[reason],modulePlan:null},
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
 * Strings are opaque tokens; heredocs and backticks are refused.
 * @param {string} source Complete PHP source bytes decoded as UTF-8.
 * @returns {Array<{value:string,start:number,end:number}>|null} Significant PHP tokens and byte offsets, or null for unsupported PHP.
 */
function phpTokens(source) {
    if (typeof source!=='string' || source.length>MAX_PLAN_BYTES
        || !source.startsWith('<?php')) return null;
    const tokens=[];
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
        const whitespace=/\s+/y;
        whitespace.lastIndex=offset;
        const whitespaceMatch=whitespace.exec(source);
        if (whitespaceMatch) { offset=whitespace.lastIndex;continue; }
        if (source.startsWith('//',offset) || source[offset]==='#' && !source.startsWith('#[',offset)) {
            const newline=source.indexOf('\n',offset);
            offset=newline<0?source.length:newline+1;continue;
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
        const identifier=/[A-Za-z_][A-Za-z0-9_]*/y;
        const number=/(?:0[xX][0-9A-Fa-f]+|\d+(?:\.\d+)?)/y;
        const operator=/(?:===|!==|=>|::|->|\?->|==|!=|<=|>=|\+\+|--|&&|\|\||\?\?|\.\.\.)/y;
        identifier.lastIndex=offset;number.lastIndex=offset;operator.lastIndex=offset;
        const token=(identifier.exec(source)??number.exec(source)??operator.exec(source))?.[0]??source[offset];
        tokens.push({value:token,start:offset,end:offset+token.length});offset+=token.length;
        if (tokens.length>MAX_LITERAL_NODES) return null;
    }
    return tokens;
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
 * @returns {{namespace:string,aliases:Map<string,string>,functions:string[],classes:string[],references:Array<{name:string,kind:'function'|'class',namespace:string,aliases:Map<string,string>}>,dynamicCalls:Array<{name:string,module:string|null}>,unresolved:string[]}} PHP symbols and potential runtime edges.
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
            || tokens[cursor-1]==='new') continue;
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
        if (tokens[index]==='namespace') {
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
            result.dynamicCalls.push({name:tokens[index+1],module});
            continue;
        }
        if (tokens[index]==='$' && ['->','?->','::'].includes(tokens[index-1])
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index+1]??'')) {
            result.dynamicCalls.push({name:'dynamic member '+tokens[index+1],module:null});
            continue;
        }
        if (tokens[index]==='new') {
            const name=readName(index+1);
            if (name && !['class'].includes(name.name)) {
                result.references.push({name:name.name,kind:'class',namespace,aliases:new Map(result.aliases)});
                index=name.end-1;
            }
            continue;
        }
        const parsed=readName(index);
        if (!parsed) continue;
        const previous=tokens[index-1]??'';
        const next=tokens[parsed.end]??'';
        if (next==='(' && !['function','new','->','?->','::','fn'].includes(previous)) {
            result.references.push({name:parsed.name,kind:'function',namespace,aliases:new Map(result.aliases)});
            index=parsed.end-1;
        } else if (next==='::' && !['new','extends','implements','instanceof'].includes(previous)) {
            result.references.push({name:parsed.name,kind:'class',namespace,aliases:new Map(result.aliases)});
            index=parsed.end-1;
        }
    }
    result.namespace=namespace;
    return cacheResult(result);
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
