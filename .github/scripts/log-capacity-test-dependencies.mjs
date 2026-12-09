/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-test-dependencies.mjs
 * Module Type: Protected Capacity Dependency Policy
 * Purpose: Resolve test-owned capacity obligations from the central audit registry.
 * Responsibilities:
 *   - Read capacity test owners from immutable central registry blobs
 *   - Follow static PHP include dependencies for capacity test fixtures
 *   - Keep ordinary discovered PHP regressions outside capacity ownership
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
 * @returns {{paths:string[],dynamic:boolean}} Canonical local include targets and dynamic flag.
 */
function staticIncludes(source,from) {
    const paths=[];
    let dynamic=false;
    const expressions=[];
    for (let index=0;index<source.length;) {
        const char=source[index];
        if (source.startsWith('//',index) || (char==='#' && source[index+1]!=='[')) {
            const end=source.indexOf('\n',index);index=end<0?source.length:end+1;continue;
        }
        if (source.startsWith('/*',index)) {
            const end=source.indexOf('*/',index+2);
            if (end<0) { dynamic=true;break; }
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
                    if (end<0) { dynamic=true;index=source.length;break; }
                    index=end+1;continue;
                }
                if (current==='(') depth++;
                else if (current===')') depth--;
                else if (current===';' && depth<=0) break;
            }
            if (index>=source.length) { dynamic=true;break; }
            expressions.push(source.slice(expressionStart,index).trim());
            continue;
        }
        index++;
    }
    for (let expression of expressions) {
        while (expression.startsWith('(') && expression.endsWith(')')) expression=expression.slice(1,-1).trim();
        const fixtureBootstrap=/^\$(?:fixtureRoot|fixtureDirectory)\s*\.\s*(['"])\/app\/bootstrap_full\.php\1$/.test(expression);
        const generatedConfig=from==='tests/support/gallery_workflow_safety.php'
            && /^\$directory\s*\.\s*(['"])\/config\.php\1$/.test(expression);
        if (fixtureBootstrap || generatedConfig) continue;
        const staticPath=/^(?:(__DIR__)|dirname\s*\(\s*__DIR__\s*(?:,\s*(\d+)\s*)?\s*\))\s*\.\s*(['"])([\w./-]+)\3$/.exec(expression);
        const rootLiteral=/^(['"])(tests\/[\w./-]+)\1$/.exec(expression);
        if (!staticPath && !rootLiteral) { dynamic=true;continue; }
        let target;
        if (rootLiteral) target=rootLiteral[2];
        else {
            const base=from.split('/').slice(0,-1);
            const count=staticPath[1] ? 0 : Number(staticPath[2]??1);
            if (!Number.isSafeInteger(count) || count>MAX_INCLUDE_PARENT_DEPTH || count>base.length) { dynamic=true;continue; }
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
        if (bad || !canonical(normalized)) { dynamic=true;continue; }
        if (normalized.startsWith('tests/')) paths.push(normalized);
    }
    return {paths:[...new Set(paths)],dynamic};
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
 * @returns {Map<string,string[]>} Per-path owners; unresolved paths are omitted.
 */
export function deriveTestCapacityImpact(paths,changes,readBlob,evidence) {
    const impact=new Map();
    if (!Array.isArray(paths) || !Array.isArray(changes) || typeof readBlob!=='function'
        || !(evidence instanceof Map) || !paths.every(canonical)) {
        throw new Error('BLOCKED test dependency classification inputs are invalid.');
    }
    evidence.clear();
    const unresolved=(path,reason,proof=[])=>evidence.set(path,{reason,evidence:proof});
    try {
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
            if (/^tests\/[A-Za-z0-9_-]+_test\.mjs$/.test(path)
                && !/^tests\/(?:develop_log_capacity|log_capacity_policy)_test\.mjs$/.test(path)) {
                const marker=`'${path.slice('tests/'.length)}' => [`;
                const before=registryBody(oldSource,'node_tests');
                const after=registryBody(newSource,'node_tests');
                const change=changes.find(item=>item.path===path);
                if (change?.status==='M' && before===after && before.split(marker).length===2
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
