/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-test-dependencies.mjs
 * Module Type: Protected Capacity Dependency Policy
 * Purpose: Resolve test-owned capacity obligations from the central audit registry.
 * Responsibilities:
 *   - Read capacity test owners from immutable central registry blobs
 *   - Build immutable owner-specific graphs for centrally registered test roots
 *   - Follow PHP, Node, browser, HTML and declared child-process dependencies
 *   - Keep unresolved test edges explicit for conservative capacity decisions
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/** Maximum source bytes accepted for one immutable PHP blob.
 * Type: number. Units: UTF-8 bytes. Scope: one dependency source file.
 * Consumers: readSource.
 * Rationale: refuse truncated or unexpectedly large evidence before parsing.
 */
const MAX_SOURCE_BYTES=4*1024*1024;
/** Authoritative registry path consumed by this classifier.
 * Type: string. Units: repository path. Scope: central test owner registry.
 * Consumers: registryOwners.
 * Rationale: use the audit registry as the sole owner map.
 */
const REGISTRY_PATH='scripts/audit_registry.php';
/** Admitted capacity owner names as enforced by the central audit contract.
 * Type: string array. Units: owner identifiers. Scope: Admin log capacity.
 * Consumers: registryOwners.
 * Rationale: reject malformed registry data before it can create ownership.
 */
const VALID_OWNERS=Object.freeze(['archive','export']);
/** Names of the dedicated capacity entrypoints, obtained from the registry.
 * Type: RegExp. Units: test basenames. Scope: PHP capacity owner declarations.
 * Consumers: registryOwners.
 * Rationale: require a registered, conventionally named PHP test entrypoint.
 */
const TEST_NAME=/^[a-z0-9_]+_test\.php$/;
/** Maximum parent traversal accepted in a static dirname include.
 * Type: number. Units: parent directories. Scope: static PHP include paths.
 * Consumers: resolveStaticInclude.
 * Rationale: support common repository-root expressions with bounded path resolution.
 */
const MAX_INCLUDE_PARENT_DEPTH=4;
/** Extensions for tracked binary resources that are graph leaves.
 * Type: string array. Units: filename extensions. Scope: test-owned resource closure.
 * Consumers: analyzeRegisteredTestGraph.
 * Rationale: binary assets contribute immutable paths to the fingerprint but do not contain source edges to parse.
 */
const BINARY_TEST_ASSET_EXTENSIONS=Object.freeze(['.avif','.gif','.ico','.jpeg','.jpg','.mp3','.mp4','.otf','.pdf','.png','.ttf','.wav','.webm','.webp','.woff','.woff2','.zip']);

/** Validate a canonical repository relative path.
 * @param {string} path Candidate repository path.
 * @returns {boolean} Whether the path is canonical.
 */
function canonical(path) {
    return typeof path==='string' && path.length>0 && !path.startsWith('/')
        && !path.includes('\\') && !path.split('/').some(part=>part==='' || part==='.' || part==='..');
}

/** Read and bound an immutable source blob.
 * @param {function('before'|'after',string):(?string)} readBlob Immutable blob reader.
 * @param {'before'|'after'} side Git tree side.
 * @param {string} path Canonical repository path.
 * @returns {?string} Complete source or null when the path is absent.
 * @throws {Error} When blob evidence is malformed or truncated.
 */
function readSource(readBlob,side,path) {
    const source=readBlob(side,path);
    if (source===null) return null;
    if (typeof source!=='string' || Buffer.byteLength(source,'utf8')>MAX_SOURCE_BYTES) {
        throw new Error('BLOCKED immutable dependency source is missing, malformed, or oversized: '+path+'.');
    }
    return source;
}

/** Extract the balanced central registry declaration without evaluating PHP.
 * @param {string} source Complete central audit registry source.
 * @param {'log_capacity_tests'|'node_tests'} key Exact central registry section.
 * @returns {string} The literal registry declaration body.
 * @throws {Error} When the declaration cannot be bounded exactly.
 */
function registryBody(source,key) {
    const markers=[];
    for (let index=0;index<source.length;) {
        const char=source[index];
        if (source.startsWith('//',index) || char==='#') {
            const end=source.indexOf('\n',index);index=end<0?source.length:end+1;continue;
        }
        if (source.startsWith('/*',index)) {
            const end=source.indexOf('*/',index+2);
            if (end<0) throw new Error('BLOCKED central audit registry has an unterminated comment.');
            index=end+2;continue;
        }
        if (char==="'" || char==='"') {
            const quote=char;let value='',escape=false;index++;
            while (index<source.length) {
                const next=source[index++];
                if (escape) { value+=next;escape=false;continue; }
                if (next==='\\') { escape=true;continue; }
                if (next===quote) break;
                value+=next;
            }
            if (value===key) {
                let cursor=index;while (/\s/.test(source[cursor]??'')) cursor++;
                if (source.startsWith('=>',cursor)) markers.push(cursor+2);
            }
            continue;
        }
        index++;
    }
    if (markers.length!==1) throw new Error('BLOCKED central log capacity test registry key is absent or ambiguous.');
    let start=markers[0];while (/\s/.test(source[start]??'')) start++;
    if (source[start]!=='[') throw new Error('BLOCKED central log capacity test registry is malformed.');
    let depth=0,quote='',escape=false;
    for (let index=start;index<source.length;index++) {
        const char=source[index];
        if (quote) {
            if (escape) escape=false;
            else if (char==='\\') escape=true;
            else if (char===quote) quote='';
            continue;
        }
        if (char==="'" || char==='"') { quote=char;continue; }
        if (source.startsWith('//',index) || char==='#') {
            const end=source.indexOf('\n',index);
            if (end<0) break;
            index=end;continue;
        }
        if (source.startsWith('/*',index)) {
            const end=source.indexOf('*/',index+2);
            if (end<0) throw new Error('BLOCKED central capacity registry has an unterminated comment.');
            index=end+1;continue;
        }
        if (char==='[') depth++;
        if (char===']' && --depth===0) return source.slice(start,index+1);
    }
    throw new Error('BLOCKED central log capacity registry declaration is truncated.');
}

/** Parse the centrally registered test entrypoints and owners.
 * @param {string} source Complete central audit registry source.
 * @returns {Map<string,string>} Test basename to centrally declared owner.
 * @throws {Error} When ownership is missing, duplicate, or malformed.
 */
function registryOwners(source) {
    const body=registryBody(source,'log_capacity_tests'),owners=new Map(),suites=new Set(),ownerNames=new Set();
    const entries=/['"]log-(archive|export)-capacity['"]\s*=>\s*\[([\s\S]*?)\]/g;
    let match;
    while ((match=entries.exec(body))!==null) {
        const owner=match[1];
        const testMatch=/['"]test['"]\s*=>\s*['"]([^'"]+)['"]/.exec(match[2]);
        const ownerMatch=/['"]owner['"]\s*=>\s*['"]([^'"]+)['"]/.exec(match[2]);
        const suite='log-'+owner+'-capacity';
        if (!VALID_OWNERS.includes(owner) || !testMatch || !ownerMatch || ownerMatch[1]!==owner
            || !TEST_NAME.test(testMatch[1]) || owners.has(testMatch[1])
            || suites.has(suite) || ownerNames.has(owner)) {
            throw new Error('BLOCKED central capacity test owner declaration is invalid.');
        }
        owners.set(testMatch[1],owner);suites.add(suite);ownerNames.add(owner);
    }
    if (owners.size!==2 || !VALID_OWNERS.every(owner=>ownerNames.has(owner))) {
        throw new Error('BLOCKED central capacity test owners are incomplete or duplicated.');
    }
    return owners;
}

/** Decode literal include operands from PHP source.
 * @param {string} source PHP source bytes decoded as UTF-8.
 * @param {string} from Repository path containing the include.
 * @returns {{paths:string[],dynamic:boolean,unresolved:Array<{expression:string,target:string,count:number}>}} Canonical include targets and exact unresolved operands.
 */
function staticIncludes(source,from) {
    const paths=[];
    let dynamic=false;
    const expressions=[];
    const unresolvedCounts=new Map();
    const recordUnresolved=operand=>{
        const expression=String(operand).replace(/\s+/g,' ').trim()||'<empty include operand>';
        const existing=unresolvedCounts.get(expression);
        if (existing) existing.count++;
        else unresolvedCounts.set(expression,{expression,target:expression,count:1});
    };
    for (let index=0;index<source.length;) {
        const char=source[index];
        if (source.startsWith('//',index) || (char==='#' && source[index+1]!=='[')) {
            const end=source.indexOf('\n',index);index=end<0?source.length:end+1;continue;
        }
        if (source.startsWith('/*',index)) {
            const end=source.indexOf('*/',index+2);
            if (end<0) { dynamic=true;recordUnresolved(source.slice(index));break; }
            index=end+2;continue;
        }
        if (char==="'" || char==='"' || char==='`') {
            const quote=char;index++;
            while (index<source.length) {
                if (source[index]==='\\') { index+=2;continue; }
                if (source[index++]===quote) break;
            }
            continue;
        }
        if (/[A-Za-z_]/.test(char)) {
            const start=index++;
            while (/[A-Za-z0-9_]/.test(source[index]??'')) index++;
            const keyword=source.slice(start,index);
            if (!/^(?:require|require_once|include|include_once)$/.test(keyword)) continue;
            const previous=source[start-1]??'';
            if (/[A-Za-z0-9_$]/.test(previous)) continue;
            const expressionStart=index;
            let depth=0,quote='',escape=false;
            for (;index<source.length;index++) {
                const current=source[index];
                if (quote) {
                    if (escape) escape=false;
                    else if (current==='\\') escape=true;
                    else if (current===quote) quote='';
                    continue;
                }
                if (current==="'" || current==='"') { quote=current;continue; }
                if (source.startsWith('//',index) || current==='#') {
                    const end=source.indexOf('\n',index);index=end<0?source.length:end;continue;
                }
                if (source.startsWith('/*',index)) {
                    const end=source.indexOf('*/',index+2);
                    if (end<0) { dynamic=true;recordUnresolved(source.slice(expressionStart));index=source.length;break; }
                    index=end+1;continue;
                }
                if (current==='(') depth++;
                else if (current===')') depth--;
                else if (current===';' && depth<=0) break;
            }
            if (index>=source.length) { dynamic=true;recordUnresolved(source.slice(expressionStart));break; }
            expressions.push(source.slice(expressionStart,index).trim());
            continue;
        }
        index++;
    }
    for (let expression of expressions) {
        while (expression.startsWith('(') && expression.endsWith(')')) expression=expression.slice(1,-1).trim();
        const normalizedExpression=expression.replace(/\s+/g,' ').trim();
        const fixtureBootstrap=/^\$(?:fixtureRoot|fixtureDirectory)\s*\.\s*(['"])\/app\/bootstrap_full\.php\1$/.test(expression);
        const seedBootstrap=from==='tests/support/gallery_workflow_seed.php'
            && /^\$directory\s*\.\s*(['"])\/app\/bootstrap_full\.php\1$/.test(expression)
            && /\btry\s*\{\s*\$directory\s*=\s*validateFixture\s*\(\s*\(string\)\s*\(\$argv\[1\]\s*\?\?\s*''\)\s*,\s*\(string\)\s*\(\$argv\[2\]\s*\?\?\s*''\)\s*,\s*\)\s*;\s*require\s+\$directory\s*\.\s*'\/app\/bootstrap_full\.php'\s*;/.test(source);
        const generatedConfig=from==='tests/support/gallery_workflow_safety.php'
            && /^\$directory\s*\.\s*(['"])\/config\.php\1$/.test(expression);
        if (fixtureBootstrap || seedBootstrap) { paths.push('app/bootstrap_full.php');continue; }
        if (generatedConfig) continue;
        const staticPath=/^(?:(__DIR__)|dirname\s*\(\s*__DIR__\s*(?:,\s*(\d+)\s*)?\s*\))\s*\.\s*(['"])([\w./-]+)\3$/.exec(expression);
        const rootLiteral=/^(['"])(tests\/[\w./-]+)\1$/.exec(expression);
        if (!staticPath && !rootLiteral) { dynamic=true;recordUnresolved(normalizedExpression);continue; }
        let target;
        if (rootLiteral) target=rootLiteral[2];
        else {
            const base=from.split('/').slice(0,-1);
            const count=staticPath[1] ? 0 : Number(staticPath[2]??1);
            if (!Number.isSafeInteger(count) || count>MAX_INCLUDE_PARENT_DEPTH || count>base.length) {
                dynamic=true;recordUnresolved(normalizedExpression);continue;
            }
            base.splice(base.length-count,count);
            const relative=staticPath[4];
            target=[...base,...relative.split('/')].join('/');
        }
        const stack=[];let bad=false;
        for (const part of target.split('/')) {
            if (part==='.' || part==='') continue;
            if (part==='..') { if (stack.length===0) { bad=true;break; } stack.pop(); }
            else stack.push(part);
        }
        const normalized=stack.join('/');
        if (bad || !canonical(normalized)) { dynamic=true;recordUnresolved(normalizedExpression);continue; }
        paths.push(normalized);
    }
    return {paths:[...new Set(paths)],dynamic,unresolved:[...unresolvedCounts.values()]};
}

/** Resolve literal PHP include edges for a repository source file.
 * @param {string} source Complete PHP source bytes.
 * @param {string} from Canonical repository path containing the PHP source.
 * @returns {{targets:readonly string[],unresolved:readonly {expression:string,target:string,count:number}[]}} Frozen local include edges and exact normalized unresolved operands with occurrence counts.
 */
export function phpStaticEdges(source,from) {
    if (typeof source!=='string' || !canonical(from) || !from.endsWith('.php')) {
        throw new Error('BLOCKED PHP static edge inputs are invalid.');
    }
    const parsed=staticIncludes(source,from);
    return Object.freeze({targets:Object.freeze([...parsed.paths].sort()),
        unresolved:Object.freeze(parsed.unresolved.map(edge=>Object.freeze({...edge})))});
}

/** Follow static test fixture includes for one immutable tree side.
 * @param {'before'|'after'} side Git tree side.
 * @param {string} entry Registered capacity PHP test basename.
 * @param {function('before'|'after',string):(?string)} readBlob Immutable blob reader.
 * @param {Set<string>} changedPaths Paths named by trusted Git status evidence.
 * @returns {{files:Set<string>,dynamic:boolean}} Reachable test files and uncertainty flag.
 */
function testClosure(side,entry,readBlob,changedPaths) {
    const files=new Set(),active=new Set();
    let dynamic=false;
    const visit=path=>{
        if (files.has(path)) return;
        if (active.has(path)) throw new Error('BLOCKED cyclic static test fixture dependency: '+path+'.');
        active.add(path);
        const source=readSource(readBlob,side,path);
        if (source===null) {
            const otherSide=side==='before'?'after':'before';
            if (!changedPaths.has(path) || readSource(readBlob,otherSide,path)===null) {
                throw new Error('BLOCKED registered capacity test dependency is absent: '+path+'.');
            }
            files.add(path);active.delete(path);return;
        }
        files.add(path);
        const found=staticIncludes(source,path);dynamic ||= found.dynamic;
        for (const dependency of found.paths) {
            if (!dependency.startsWith('tests/')) continue;
            if (readSource(readBlob,side,dependency)===null) {
                const otherSide=side==='before'?'after':'before';
                if (!changedPaths.has(dependency) || readSource(readBlob,otherSide,dependency)===null) {
                    throw new Error('BLOCKED static test dependency is absent: '+dependency+'.');
                }
                files.add(dependency);continue;
            }
            visit(dependency);
        }
        active.delete(path);
    };
    visit('tests/'+entry);
    return {files,dynamic};
}

/** Normalize a source-relative or repository-root path without allowing escape.
 * @param {string} from Repository path containing the edge.
 * @param {string} target Literal local dependency target.
 * @returns {?string} Canonical repository path, or null for nonlocal targets.
 */
function localTarget(from,target) {
    if (typeof target!=='string' || target==='' || /^(?:[a-z][a-z0-9+.-]*:|\/\/|#)/i.test(target)) return null;
    const clean=target.split(/[?#]/,1)[0];
    if (!clean) return null;
    const stack=clean.startsWith('/')?[]:from.split('/').slice(0,-1);
    for (const part of clean.replace(/^\//,'').replaceAll('\\','/').split('/')) {
        if (!part || part==='.') continue;
        if (part==='..') { if (stack.length===0) return null;stack.pop(); }
        else stack.push(part);
    }
    const result=stack.join('/');
    return canonical(result)?result:null;
}

/** Find literal local dependencies and report source expressions we cannot resolve.
 * The scanner intentionally recognizes only stable literal forms. Unsupported
 * computed local paths stay visible as unresolved edges instead of disappearing.
 * @param {string} source Complete source bytes.
 * @param {string} from Repository path containing the source.
 * @returns {{targets:string[],prefixes:string[],unresolved:Array<{target:string,reason:string}>}} Literal repository dependencies, tracked-directory prefixes, and unresolved expressions.
 */
function sourceEdges(source,from) {
    const targets=new Set(),prefixes=new Set(),unresolved=[],declaredPaths=new Map();
    const pathFromJoin=(expression)=>{
        const args=expression.split(',').map(part=>part.trim());
        let pieces=[],started=false,dynamic=false;
        for (const arg of args) {
            const literal= /^(?:['"])([^'"\n]+)(?:['"])$/.exec(arg);
            if (!started) {
                if (!literal) continue;
                const normalized=literal[1].replace(/^\.\//,'').replace(/^\//,'');
                if (!/^(?:tests|app|public|scripts|\.github|website|winapp|docs)(?:\/|$)/.test(normalized)) continue;
                started=true;pieces.push(normalized);continue;
            }
            if (!literal) { dynamic=true;break; }
            const normalized=literal[1].replace(/^\.\//,'').replace(/^\//,'');
            if (normalized==='.' || normalized==='') continue;
            pieces.push(normalized);
        }
        if (!started) return null;
        const joined=pieces.join('/').replace(/\/{2,}/g,'/');
        const resolved=localTarget('root',joined);
        if (!resolved) return null;
        return {path:resolved,directory:dynamic};
    };
    const add=(target,kind)=>{
        if (kind==='module import' && !/^(?:\.\.?\/|\/|tests\/|app\/|public\/|scripts\/|\.github\/|website\/|winapp\/|docs\/)/.test(target)) return;
        const path=localTarget(from,target);
        if (path) targets.add(path);
        else if (typeof target==='string' && target && !/^(?:[a-z][a-z0-9+.-]*:|\/\/|#)/i.test(target)) {
            unresolved.push({target,reason:`${kind} path is not a canonical local repository path`});
        }
    };
    if (/\.(?:m?js|cjs|ts)$/.test(from)) {
        for (const match of source.matchAll(/(?:^|[^A-Za-z0-9_.-])((?:tests|app|public|scripts|\.github|website|winapp|docs)\/[A-Za-z0-9_./-]+)/g)) {
            const raw=match[1],target=localTarget('root',raw);
            if (target && raw.endsWith('/')) prefixes.add(target.replace(/\/?$/,'/'));
            else if (target) targets.add(target);
        }
        for (const match of source.matchAll(/\b(?:import\s+(?:[^'";]*?\s+from\s+)?|from\s*|import\s*\(|require\s*\()\s*(['"])([^'"\n]+)\1/g)) add(match[2],'module import');
        for (const match of source.matchAll(/\bimport\s*\(\s*([^'"`][^)]{0,180})\)/g)) {
            unresolved.push({target:match[1].trim(),reason:'dynamic JavaScript module specifier'});
        }
        for (const match of source.matchAll(/\brequire\s*\(\s*([A-Za-z_$][\w$]*)\s*\)/g)) {
            unresolved.push({target:match[1],reason:'dynamic JavaScript module specifier'});
        }
        for (const match of source.matchAll(/\bnew\s+URL\s*\(\s*(['"])([^'"\n]+)\1\s*,\s*import\.meta\.url/g)) add(match[2],'URL resource');
        for (const match of source.matchAll(/\b(?:readFileSync|readFile|accessSync|statSync|existsSync)\s*\(\s*(['"])([^'"\n]+)\1/g)) add(match[2],'file read');
        for (const match of source.matchAll(/\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*path\.(?:join|resolve)\s*\(([^;\n]+?)\)/g)) {
            const resolved=pathFromJoin(match[2]);
            if (resolved) {
                declaredPaths.set(match[1],resolved);
                if (resolved.directory) prefixes.add(resolved.path.replace(/\/?$/,'/'));
                else targets.add(resolved.path);
            }
        }
        for (const match of source.matchAll(/\bpath\.(?:join|resolve)\s*\(([^;\n]+?)\)/g)) {
            const resolved=pathFromJoin(match[1]);
            if (resolved) {
                if (resolved.directory) prefixes.add(resolved.path.replace(/\/?$/,'/'));
                else targets.add(resolved.path);
            }
        }
        for (const match of source.matchAll(/\b(?:readFileSync|readFile|accessSync|statSync|existsSync|execFileSync|execFile|spawn|spawnSync|fork)\s*\(([^;\n]{1,240})/g)) {
            for (const [name,resolved] of declaredPaths) {
                if (!new RegExp(`\\b${name.replace(/[$]/g,'\\$')}\\b`).test(match[1])) continue;
                if (resolved.directory) prefixes.add(resolved.path.replace(/\/?$/,'/'));
                else targets.add(resolved.path);
            }
        }
        for (const match of source.matchAll(/\b(?:spawn|spawnSync|execFile|execFileSync|fork)\s*\([^,]+,\s*\[\s*(['"])([^'"\n]+)\1/g)) {
            if (/^(?:\.\.?\/|tests\/|scripts\/|\.github\/)/.test(match[2])) add(match[2],'subprocess');
        }
        if (/\b(?:readFileSync|readFile|execFileSync|spawnSync|fork)\s*\(/.test(source)
            && /(?:import\.meta\.url|__dirname|path\.join|fileURLToPath)/.test(source)) {
            for (const match of source.matchAll(/\b(?:readFileSync|readFile|execFileSync|spawnSync|fork)\s*\(([^;\n]{1,240})/g)) {
                if (!/(['"])(?:\.\.?\/|tests\/|scripts\/|\.github\/)[^'"\n]+\1/.test(match[1])
                    && ![...declaredPaths.keys()].some(name=>new RegExp(`\\b${name.replace(/[$]/g,'\\$')}\\b`).test(match[1]))
                    && !pathFromJoin(match[1])
                    && /(?:import\.meta\.url|__dirname|path\.join\s*\(\s*(?:root|projectRoot|repoRoot)\b|fileURLToPath)/.test(match[1])) {
                    unresolved.push({target:match[1].trim(),reason:'computed Node file or subprocess path'});
                }
            }
        }
    }
    if (/\.php$/.test(from) && !from.startsWith('app/')) {
        const includes=staticIncludes(source,from);
        for (const target of includes.paths) targets.add(target);
        for (const edge of includes.unresolved) unresolved.push({target:edge.expression,
            reason:`dynamic or unsupported PHP include (occurrences: ${edge.count})`});
        const phpPath=/\b(?:file_get_contents|readfile|fopen|is_file|file_exists|require|require_once|include|include_once)\s*\(\s*(?:\(?\s*__DIR__\s*\.\s*)?(['"])([^'"\n]+)\1/g;
        for (const match of source.matchAll(phpPath)) add(match[2],'PHP file read');
        for (const match of source.matchAll(/\b(?:file_get_contents|readfile|fopen|require|require_once|include|include_once)\s*\(([^;\n]{1,220})/g)) {
            if (/(?:__DIR__|dirname\s*\(|\$fixture(?:Root|Directory)|\$directory)/.test(match[1])
                && !/(['"])[^'"\n]+\1/.test(match[1])) {
                unresolved.push({target:match[1].trim(),reason:'computed PHP fixture or include path'});
            }
        }
    }
    if (/\.(?:html?|svg)$/.test(from)) {
        for (const match of source.matchAll(/\b(?:src|href|poster|data|action)\s*=\s*(['"])([^'"\n]+)\1/gi)) add(match[2],'HTML resource');
        for (const match of source.matchAll(/url\(\s*(['"]?)([^)'"\s]+)\1\s*\)/gi)) add(match[2],'HTML style resource');
        if (/\b(?:src|href|poster|data)\s*=\s*\{\{|\b(?:src|href|poster|data)\s*=\s*\$\{/.test(source)) {
            unresolved.push({target:'computed HTML resource',reason:'dynamic HTML resource URL'});
        }
    }
    if (/\.css$/.test(from)) {
        for (const match of source.matchAll(/@import\s+(?:url\()?\s*(['"])([^'"\n]+)\1\s*\)?/gi)) add(match[2],'CSS import');
        for (const match of source.matchAll(/url\(\s*(['"]?)([^)'"\s]+)\1\s*\)/gi)) add(match[2],'CSS resource');
    }
    return {targets:[...targets].sort(),prefixes:[...prefixes].sort(),unresolved};
}

/** Read the literal roots in a central registry section without evaluating PHP.
 * @param {string} source Complete PHP registry source.
 * @param {string} key Exact registry array key.
 * @returns {string[]} Centrally registered test basenames.
 */
function registeredBasenames(source,key) {
    const body=registryBody(source,key),names=[];
    const expression=/['"]([A-Za-z0-9_.-]+_test\.(?:php|mjs|js))['"]\s*=>/g;
    for (const match of body.matchAll(expression)) names.push(match[1]);
    return [...new Set(names)].sort();
}

/** Analyze the trusted test graph for one immutable Git tree.
 *
 * `pathsByOwner` and `rootsByOwner` are frozen plain objects whose values are
 * sorted frozen path arrays. `unresolvedEdges` preserves owner and source identity for every edge
 * that could not be statically resolved. The caller supplies `listPaths` when
 * it has a complete immutable tree listing; without it, central Node roots and
 * changed roots can still be analyzed by callers that provide them in `roots`.
 *
 * @param {{side:'before'|'after',readBlob:function('before'|'after',string):(?string),listPaths?:(function('before'|'after'):string[]),registrySource?:string,roots?:Array<{owner:string,path:string}>,includeOrdinary?:boolean}} options Immutable tree reader and optional complete path listing. Build ordinary test ownership when matching a changed test or fixture.
 * @returns {{side:'before'|'after',pathsByOwner:Readonly<Record<string,readonly string[]>>,rootsByOwner:Readonly<Record<string,readonly string[]>>,unresolvedEdges:readonly {owner:string,from:string,target:string,reason:string}[]}} Frozen owner-specific roots, dependency closures and unresolved edges.
 */
export function analyzeRegisteredTestGraph(options) {
    const {side,readBlob}=options??{};
    if (!['before','after'].includes(side) || typeof readBlob!=='function') {
        throw new Error('BLOCKED immutable test graph inputs are invalid.');
    }
    const paths=typeof options.listPaths==='function'?options.listPaths(side):[];
    if (!Array.isArray(paths) || !paths.every(canonical)) throw new Error('BLOCKED immutable test graph path listing is invalid.');
    const roots=[...(options.roots??[])];
    const registry=options.registrySource ?? readSource(readBlob,side,REGISTRY_PATH) ?? '';
    if (options.includeOrdinary!==false) {
        for (const name of registeredBasenames(registry,'node_tests')) roots.push({owner:`test:node:${name}`,path:`tests/${name}`});
        for (const name of registeredBasenames(registry,'website_tests')) roots.push({owner:`test:website:${name}`,path:`tests/${name}`});
    }
    for (const [name,owner] of registryOwners(registry)) {
        roots.push({owner:`capacity:${owner}`,path:`tests/${name}`});
    }
    if (options.includeOrdinary!==false) {
        for (const path of paths.filter(item=>/^tests\/[^/]+_test\.php$/.test(item))) roots.push({owner:`test:php:${path}`,path});
    }
    const uniqueRoots=new Map();
    for (const root of roots) {
        if (!root || typeof root.owner!=='string' || !root.owner || !canonical(root.path)) throw new Error('BLOCKED immutable test graph root is invalid.');
        const key=`${root.owner}\0${root.path}`;uniqueRoots.set(key,root);
    }
    const ownerPaths=new Map(),ownerRoots=new Map(),unresolvedEdges=[],edgeCache=new Map();
    const listedPaths=new Set(paths);
    const enqueue=(owner,from,target,reason)=>unresolvedEdges.push(Object.freeze({owner,from,target,reason}));
    for (const {owner,path} of uniqueRoots.values()) {
        const selectedRoots=ownerRoots.get(owner)??new Set();selectedRoots.add(path);ownerRoots.set(owner,selectedRoots);
        const owned=ownerPaths.get(owner)??new Set(),seen=new Set(),queue=[path];
        while (queue.length) {
            const current=queue.shift();if (seen.has(current)) continue;seen.add(current);
            if (BINARY_TEST_ASSET_EXTENSIONS.some(extension=>current.toLowerCase().endsWith(extension))) {
                if (typeof options.listPaths==='function' && !listedPaths.has(current)) {
                    enqueue(owner,path,current,'registered binary resource is absent from immutable tree');
                } else owned.add(current);
                continue;
            }
            const source=readSource(readBlob,side,current);
            if (source===null) { enqueue(owner,path,current,'registered test root or dependency is absent from immutable tree');continue; }
            owned.add(current);
            let edges=edgeCache.get(current);
            if (!edges) { edges=sourceEdges(source,current);edgeCache.set(current,edges); }
            for (const edge of edges.unresolved) enqueue(owner,current,edge.target,edge.reason);
            for (const prefix of edges.prefixes) {
                const matches=paths.filter(candidate=>candidate.startsWith(prefix));
                if (matches.length===0) enqueue(owner,current,prefix,'declared resource directory has no tracked immutable files');
                for (const target of matches) queue.push(target);
            }
            for (const target of edges.targets) queue.push(target);
        }
        ownerPaths.set(owner,owned);
    }
    const frozenPaths={};
    for (const [owner,owned] of [...ownerPaths].sort(([a],[b])=>a.localeCompare(b))) {
        frozenPaths[owner]=Object.freeze([...owned].sort());
    }
    const frozenRoots={};
    for (const [owner,selected] of [...ownerRoots].sort(([a],[b])=>a.localeCompare(b))) {
        frozenRoots[owner]=Object.freeze([...selected].sort());
    }
    return Object.freeze({side,pathsByOwner:Object.freeze(frozenPaths),rootsByOwner:Object.freeze(frozenRoots),
        unresolvedEdges:Object.freeze(unresolvedEdges)});
}

/** Determine each changed test path's real registered capacity owner.
 * A routine top-level `tests/*_test.php` entry is known to run in ordinary FULL,
 * while capacity profiles each select only their registered entrypoint. Such an
 * ordinary test remains out of capacity closure unless a static fixture edge
 * from a capacity owner proves otherwise.
 *
 * @param {string[]} paths Canonical immutable changed paths.
 * @param {Array<{status:string,path?:string,oldPath?:string,newPath?:string}>} changes Trusted parsed Git name-status records.
 * @param {function('before'|'after',string):(?string)} readBlob Immutable complete blob reader.
 * @param {Map<string,{reason:string,evidence:string[]}>} evidence Output explanation map.
 * @param {{beforeGraph:ReturnType<typeof analyzeRegisteredTestGraph>,afterGraph:ReturnType<typeof analyzeRegisteredTestGraph>}|null} [graphs=null] Optional cached immutable before/after test graphs.
 * @returns {Map<string,string[]>} Per-path owners; unresolved paths are omitted.
 */
export function deriveTestCapacityImpact(paths,changes,readBlob,evidence,graphs=null) {
    const impact=new Map();
    if (!Array.isArray(paths) || !Array.isArray(changes) || typeof readBlob!=='function'
        || !(evidence instanceof Map) || !paths.every(canonical)) {
        throw new Error('BLOCKED test dependency classification inputs are invalid.');
    }
    evidence.clear();
    const unresolved=(path,reason,proof=[])=>evidence.set(path,{reason,evidence:proof});
    try {
        if (graphs && graphs.beforeGraph && graphs.afterGraph) {
            const before=graphs.beforeGraph,after=graphs.afterGraph;
            if (before.side!=='before' || after.side!=='after'
                || !before.pathsByOwner || !after.pathsByOwner
                || !Array.isArray(before.unresolvedEdges) || !Array.isArray(after.unresolvedEdges)) {
                throw new Error('BLOCKED immutable before/after test graph evidence is malformed.');
            }
            const registryBefore=readSource(readBlob,'before',REGISTRY_PATH)??'';
            const registryAfter=readSource(readBlob,'after',REGISTRY_PATH)??'';
            const oldOwners=registryOwners(registryBefore),newOwners=registryOwners(registryAfter);
            if (JSON.stringify([...oldOwners])!==JSON.stringify([...newOwners])) {
                for (const path of paths) unresolved(path,'Central capacity ownership changed; candidate registry cannot self-authorize test classification.',[REGISTRY_PATH]);
                return impact;
            }
            const capacityOwnerKeys={archive:'capacity:archive',export:'capacity:export'};
            const closures=[before.pathsByOwner,after.pathsByOwner];
            const unknownOwners=new Set([...before.unresolvedEdges,...after.unresolvedEdges]
                .map(edge=>/^capacity:(archive|export)$/.exec(edge.owner)?.[1]).filter(Boolean));
            for (const path of paths) {
                const owners=Object.entries(capacityOwnerKeys).filter(([,key])=>closures.some(closure=>closure[key]?.includes(path))).map(([owner])=>owner);
                const uncertain=[...unknownOwners].filter(owner=>!owners.includes(owner));
                if (uncertain.length) {
                    impact.set(path,uncertain.sort());
                    unresolved(path,'A capacity owner has an unresolved test dependency edge; qualification is conservatively required.',uncertain.sort());
                    continue;
                }
                if (owners.length) {
                    impact.set(path,owners.sort());
                    evidence.set(path,{reason:'Path is in the immutable before/after closure of centrally registered capacity test owner(s).',evidence:owners.sort().map(owner=>capacityOwnerKeys[owner])});
                    continue;
                }
                const ordinaryOwners=Object.entries(before.pathsByOwner).concat(Object.entries(after.pathsByOwner))
                    .filter(([owner,owned])=>!owner.startsWith('capacity:') && owned.includes(path)).map(([owner])=>owner);
                if (ordinaryOwners.length) {
                    impact.set(path,[]);
                    evidence.set(path,{reason:'Path belongs to a centrally registered ordinary test closure and no capacity owner closure.',evidence:[...new Set(ordinaryOwners)].sort()});
                    continue;
                }
                unresolved(path,'Test path is absent from every complete centrally registered test closure.',[]);
            }
            return impact;
        }
        const oldSource=readSource(readBlob,'before',REGISTRY_PATH) ?? '';
        const newSource=readSource(readBlob,'after',REGISTRY_PATH) ?? '';
        const oldRegistry=registryOwners(oldSource);
        const newRegistry=registryOwners(newSource);
        const changedPathSet=new Set();
        for (const change of changes) {
            if (!change || typeof change.status!=='string') continue;
            if (typeof change.path==='string') changedPathSet.add(change.path);
            if (typeof change.oldPath==='string') changedPathSet.add(change.oldPath);
            if (typeof change.newPath==='string') changedPathSet.add(change.newPath);
        }
        if (JSON.stringify([...oldRegistry])!==JSON.stringify([...newRegistry])) {
            for (const path of paths.filter(item=>item.startsWith('tests/'))) unresolved(path,'Central capacity ownership changed; candidate registry cannot self-authorize test classification.',[REGISTRY_PATH]);
            return impact;
        }
        const ownerClosures=new Map(),dynamicOwners=new Set();
        for (const [test,owner] of oldRegistry) {
            for (const side of ['before','after']) {
                const closure=testClosure(side,test,readBlob,changedPathSet);
                if (closure.dynamic) dynamicOwners.add(owner);
                for (const path of closure.files) {
                    const owners=ownerClosures.get(path) ?? new Set();owners.add(owner);ownerClosures.set(path,owners);
                }
            }
        }
        for (const path of paths) {
            const owners=ownerClosures.get(path);
            if ([...dynamicOwners].some(owner=>!owners?.has(owner))) {
                unresolved(path,'A capacity owner has an unresolved include that could reach this test path.',[...dynamicOwners].sort());
                continue;
            }
            if (owners) {
                impact.set(path,[...owners].sort());
                evidence.set(path,{reason:'Path is an effective dependency of centrally registered capacity test owner(s).',evidence:[...owners].sort().map(owner=>[...oldRegistry].find(([,value])=>value===owner)?.[0]).filter(Boolean)});
                continue;
            }
            if (/^tests\/[A-Za-z0-9_-]+_test\.(?:mjs|js)$/.test(path)) {
                const name=path.slice('tests/'.length);
                const before=registeredBasenames(oldSource,'node_tests');
                const after=registeredBasenames(newSource,'node_tests');
                const change=changes.find(item=>item.path===path);
                if (change?.status==='M' && before.includes(name) && after.includes(name)
                    && readSource(readBlob,'before',path)!==null && readSource(readBlob,'after',path)!==null) {
                    impact.set(path,[]);
                    evidence.set(path,{reason:'registered-ordinary-node-regression',
                        evidence:[`${REGISTRY_PATH}: node_tests`,'capacity profiles select a PHP entrypoint']});
                    continue;
                }
            }
            if (/^tests\/[A-Za-z0-9_-]+_test\.php$/.test(path)) {
                const change=changes.find(item=>item.path===path || item.newPath===path || item.oldPath===path);
                if (!change || !/^(?:A|M|D)$/.test(change.status)) {
                    unresolved(path,'Test path is added, removed, or renamed without independently verifiable ordinary discovery evidence.');
                    continue;
                }
                const before=readSource(readBlob,'before',path),after=readSource(readBlob,'after',path);
                const source=after ?? before;
                const discovered=source ? staticIncludes(source,path) : {dynamic:true};
                if (!source || discovered.dynamic
                    || discovered.paths.some(dependency=>[...oldRegistry.keys()].some(test=>dependency==='tests/'+test))
                    || /(?:--capacity|log-archive-capacity|log-export-capacity|proc_open|exec\s*\(|shell_exec|passthru|pcntl_exec)/.test(source)) {
                    unresolved(path,'Ordinary discovery is ambiguous or the changed test references capacity admission.');
                    continue;
                }
                impact.set(path,[]);
                evidence.set(path,{reason:'Top-level PHP regression is discovered by ordinary FULL; capacity suites select only their central registered entrypoints.',evidence:['scripts/audit.php: audit_run_php_regression top-level *_test.php discovery',REGISTRY_PATH]});
                continue;
            }
            unresolved(path,'Test fixture or discovery path has no complete static capacity ownership proof.');
        }
    } catch (error) {
        if (error instanceof Error && /(?:cryptographic|git proof|(?:sha(?:-?1|-?256)?|hash|git (?:blob|object)).{0,80}(?:mismatch|does not match|differs|invalid))/i.test(error.message)) {
            throw error;
        }
        impact.clear();
        evidence.clear();
        for (const path of paths.filter(item=>item.startsWith('tests/'))) unresolved(path,error instanceof Error?error.message:'Capacity test dependency evidence failed.');
    }
    return impact;
}
