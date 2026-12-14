/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-php-load-inputs.mjs
 * Module Type: Capacity Workload Identity
 * Purpose: Project PHP loading effects after the protected owner graph is resolved.
 * Responsibilities:
 *   - Recognize standalone, checkout-relative require_once statements
 *   - Retain observable loads and the provenance of dormant declarations
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {posix} from 'node:path';
import {phpDispatchArguments} from './log-capacity-php-dispatch.mjs';
import {phpStaticEdges} from './log-capacity-test-dependencies.mjs';

/** Source token preserving its offset in immutable PHP bytes.
 * @typedef {{value:string,start:number,end:number}} LoadToken
 */
/** Source range of one standalone PHP load and its exact checkout-relative target.
 * @typedef {{start:number,end:number,target:string,literal:number}} LiteralLoad
 */

/** Resolve direct, unused-result require_once statements in a supported source envelope.
 * @param {string} source PHP bytes, or the owner's declaration projection.
 * @param {string} path Repository-relative enclosing file.
 * @param {function(string):(?LoadToken[])} tokenize The trusted PHP tokenizer.
 * @returns {LiteralLoad[]} Proof ranges for unambiguous canonical loads.
 */
function literalLoads(source,path,tokenize) {
    if (!source.includes('require_once') || source.includes('?>')) return [];
    const tokens=tokenize(source);
    if (!tokens || tokens.some(({value})=>/^end(?:if|for|foreach|while|switch|declare)$/i.test(value))) return [];
    const loads=[];
    let depth=0;
    for (let index=0;index<tokens.length;index++) {
        const {value,start}=tokens[index];
        if (['(','[','{','#['].includes(value)) depth++;
        if ([')',']','}'].includes(value)) depth--;
        if (depth!==0 || value!=='require_once'
            || index>0 && ![';','}'].includes(tokens[index-1].value)) continue;
        const literal=tokens[index+3]?.value ?? '';
        const relative=/^(['"])(\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_.-]+\.php)\1$/.exec(literal)?.[2];
        if (tokens[index+1]?.value!=='__DIR__' || tokens[index+2]?.value!=='.'
            || !relative || tokens[index+4]?.value!==';') continue;
        const end=tokens[index+4].end;
        const lineStart=source.lastIndexOf('\n',start-1)+1;
        const newline=source.indexOf('\n',end);
        const lineEnd=newline<0?source.length:newline;
        const wholeLine=!source.slice(lineStart,start).trim() && !source.slice(end,lineEnd).trim();
        loads.push({start:wholeLine?lineStart:start,end:wholeLine && newline>=0?newline+1:end,
            target:posix.join(posix.dirname(path),relative),literal:tokens[index+3].start});
    }
    return loads;
}

/** Remove established load ranges without changing the order or bytes of remaining code.
 * @param {string} source PHP text.
 * @param {LiteralLoad[]} loads Nonoverlapping ranges in source order.
 * @returns {string} Text with selected loads removed.
 */
function withoutLoads(source,loads) {
    let offset=0,result='';
    for (const {start,end} of loads) {
        result+=source.slice(offset,start);
        offset=end;
    }
    return result+source.slice(offset);
}

/** Identify PHP path observations whose result is confined to static name filters.
 * The accepted shape scans each newly included file once, and only matching
 * names can affect the latched return value. Retain the observer's own bytes.
 * @param {string} body The enclosing named function's complete PHP body.
 * @param {function(string):(?LoadToken[])} tokenize The trusted PHP tokenizer.
 * @param {function(string):boolean} resolvesLocally Whether a builtin name may be shadowed.
 * @returns {Array<{kind:'basename'|'suffix',value:string}>|null} Closed path filters or an unproved observer.
 */
function includedFileFilters(body,tokenize,resolvesLocally) {
    const prefix="{ static $checkedFileCount = 0; static $writerOwnerLoaded = false; "+
        "if ($writerOwnerLoaded) { return true; } $includedFiles = get_included_files(); "+
        "$includedFileCount = count($includedFiles); "+
        "for (; $checkedFileCount < $includedFileCount; $checkedFileCount++) { "+
        "$path = strtolower(str_replace('\\\\', '/', $includedFiles[$checkedFileCount])); "+
        "$filename = basename($path); $invalidationMarker = match (true) {";
    const suffix="default => null, }; if ($invalidationMarker !== null && (!defined($invalidationMarker) "+
        "|| constant($invalidationMarker) !== true)) { $writerOwnerLoaded = true; return true; } } return false; }";
    const tokens=text=>tokenize('<?php '+text)?.map(token=>token.value) ?? [];
    const actual=tokens(body),first=tokens(prefix),last=tokens(suffix);
    const builtins=['get_included_files','count','strtolower','str_replace','basename',
        'str_ends_with','defined','constant'];
    if (builtins.some(resolvesLocally) || actual.length<=first.length+last.length
        || !first.every((value,index)=>value===actual[index])
        || !last.every((value,index)=>value===actual[actual.length-last.length+index])) return null;
    const arms=actual.slice(first.length,actual.length-last.length);
    const filters=[];
    for (let cursor=0;cursor<arms.length;) {
        const byName=arms[cursor]==='$' && arms[cursor+1]==='filename' && arms[cursor+2]==='===';
        const bySuffix=arms[cursor]==='str_ends_with' && arms[cursor+1]==='(' && arms[cursor+2]==='$'
            && arms[cursor+3]==='path' && arms[cursor+4]===',';
        if (!byName && !bySuffix) return null;
        cursor+=byName?3:5;
        const literal=/^'([a-z0-9_./-]+\.php)'$/.exec(arms[cursor++] ?? '')?.[1];
        if (!literal || byName && literal.includes('/') || bySuffix && (
            !literal.startsWith('/') || arms[cursor++]!==')')) return null;
        if (arms[cursor++]!=='=>' || arms[cursor++]!=='__NAMESPACE__'
            || arms[cursor++]!=='.' || !/^'\\\\[A-Z_][A-Z_0-9]*'$/.test(arms[cursor++] ?? '')
            || arms[cursor++]!==',') return null;
        filters.push({kind:byName?'basename':'suffix',value:literal});
    }
    return filters;
}

/** Read the guard of a function that exits while a literal global is absent.
 * @param {LoadToken[]} tokens Complete token offsets for the declaration source.
 * @param {{bodyTokenStart:number,tokenEnd:number}} unit One bounded callable with its body and end token indexes.
 * @returns {string|null} Absent global required to make the callable a no-op.
 */
function absentGlobalGuard(tokens,unit) {
    const body=tokens.slice(unit.bodyTokenStart,unit.tokenEnd+1).map(token=>token.value).join(' ');
    // The isolated launcher controls Gallery's trace state. PHP-populated
    // globals and globals owned outside the application have other writers.
    const slot=/^\{ if \( ! isset \( \$ GLOBALS \[ '(gallery_[A-Za-z0-9_]+)' \] \)/.exec(body)?.[1];
    if (!slot) return null;
    const read=String.raw`\$ GLOBALS \[ '${slot}'(?: \] \[ '[A-Za-z_][A-Za-z0-9_]*')* \]`;
    const guard=new RegExp(String.raw`^\{ if \( ! isset \( ${read} \)(?: \|\| ! (?:is_array|empty) \( ${read} \))* \) \{ return ; \}`);
    return guard.test(body)?slot:null;
}

/** Prove that a literal guard's state cannot be initialized before any guarded call.
 * @param {string} slot Literal PHP global name.
 * @param {Map<string,object>} entries Exact source units reached by the owner.
 * @param {Map<string,Set<string>>} reachable Owner's reachable declarations.
 * @param {function(string):(?LoadToken[])} tokenize The trusted PHP tokenizer.
 * @param {function(object[],number):object|undefined} innermostUnit Declaration lookup by token index.
 * @returns {boolean} True if the closed source graph cannot initialize this global.
 */
function closedAbsentGlobal(slot,entries,reachable,tokenize,innermostUnit) {
    for (const [path,{content,owned}] of entries) {
        if (!content.includes('$GLOBALS') && !content.includes(slot) && !/\$\s*(?:\$|\{)|\bextract\s*\(/.test(content)) continue;
        const tokens=tokenize(content);
        if (!tokens || !owned.supported) return false;
        for (let index=0;index<tokens.length;index++) {
            const value=tokens[index].value;
            const next=tokens[index+1]?.value;
            if (value!=='GLOBALS' && value!==slot && !(value==='$' && (next==='$' || next==='{'))
                && !(value.toLowerCase()==='extract' && next==='(')) continue;
            const unit=innermostUnit(owned.units,index);
            if (unit && (unit.kind==='class' || !reachable.get(path)?.has(unit.symbol)
                || absentGlobalGuard(tokens,unit)===slot)) continue;
            if (value==='GLOBALS') {
                const key=tokens[index+2]?.value;
                if (next==='[' && /^(['"])[A-Za-z_][A-Za-z0-9_]*\1$/.test(key ?? '')
                    && key.slice(1,-1)!==slot) continue;
                if (['isset','empty'].includes(tokens[index-3]?.value) && tokens[index-2]?.value==='(') continue;
            }
            return false;
        }
    }
    return true;
}

/** Identify observable filesystem names and load inventories in the complete PHP closure.
 * @param {Map<string,object>} entries Exact source units reached by the owner.
 * @param {Map<string,Set<string>>} reachable Owner's reachable declarations.
 * @param {Map<string,Set<string>>} symbols Immutable callable index.
 * @param {Map<string,LiteralLoad[]>} direct Unambiguous literal load statements.
 * @param {boolean} isolatedStartup Whether the authenticated workload proves isolated fixture startup.
 * @param {function(string):(?LoadToken[])} tokenize The trusted PHP tokenizer.
 * @param {function(object[],number):object|undefined} innermostUnit Declaration lookup by token index.
 * @returns {{all:boolean,basenames:Set<string>,suffixes:Set<string>}} Effect of closed source observations.
 */
function observedLoads(entries,reachable,symbols,direct,isolatedStartup,tokenize,innermostUnit) {
    const observers=new Set(['get_included_files','get_required_files','opcache_get_status','opcache_is_script_cached']);
    const basenames=new Set(),suffixes=new Set();
    const closedSlots=new Map();
    for (const [path,{content,parsed,owned}] of entries) {
        if (!/\.php|(?:get_(?:included|required)_files|opcache_(?:get_status|is_script_cached))/i.test(content)) continue;
        const tokens=tokenize(content);
        if (!tokens || !owned.supported) return {all:true,basenames,suffixes};
        const loads=new Set((direct.get(path) ?? []).map(load=>load.literal));
        for (let index=0;index<tokens.length;index++) {
            const {value,start}=tokens[index];
            const name=value.toLowerCase();
            const literal=/^(['"])([^'"\\$]+)\1$/.exec(name)?.[2];
            const alias=parsed.aliases.get(name)?.split('\\').at(-1);
            const inventory=observers.has(name) || observers.has(literal) || observers.has(alias);
            if (!inventory && (!literal?.endsWith('.php') || loads.has(start))) continue;
            const unit=innermostUnit(owned.units,index);
            if (unit && (unit.kind==='class' || !reachable.get(path)?.has(unit.symbol))) continue;
            if (!inventory) { basenames.add(posix.basename(literal));continue; }
            const slot=unit && isolatedStartup ? absentGlobalGuard(tokens,unit) : null;
            if (slot && !closedSlots.has(slot)) {
                closedSlots.set(slot,closedAbsentGlobal(slot,entries,reachable,tokenize,innermostUnit));
            }
            if (closedSlots.get(slot)===true) continue;
            const filters=name==='get_included_files' && unit && tokens[index+1]?.value==='('
                ? includedFileFilters(content.slice(unit.bodyStart,unit.bodyEnd+1),tokenize,builtin=>
                    parsed.aliases.has(builtin) || symbols.has(builtin)
                    || symbols.has(parsed.namespace.toLowerCase()+'\\'+builtin))
                : null;
            if (!filters) return {all:true,basenames,suffixes};
            for (const filter of filters) (filter.kind==='basename'?basenames:suffixes).add(filter.value);
        }
    }
    return {all:false,basenames,suffixes};
}

/** Prove that checkout-side sources do not observe a candidate root entry.
 * @param {string} rootEntry Candidate repository-root PHP basename.
 * @param {Map<string,string>} sources Effective checkout-side PHP source by canonical path.
 * @param {function(string):(?LoadToken[])} tokenize Bounded PHP tokenizer used by the runtime graph.
 * @param {Map<string,string>} [fixtureSources=new Map()] Application source projected to execution from the disposable copy.
 * @param {Map<string,{imports:string[]}>} [auditImports=new Map()] Independently proved audit-chain include projections.
 * @returns {string|null} First direct or unresolved checkout observation, or null when none is reachable.
 */
export function checkoutRootPhpObservation(rootEntry,sources,tokenize,fixtureSources=new Map(),auditImports=new Map()) {
    const observers=new Map([
        ...['copy','file','file_exists','file_get_contents','fileatime','filectime','filemtime',
            'filesize','fileperms','filetype','fopen','glob','is_executable','is_file','is_link',
            'is_readable','is_writable','lstat','md5_file','opendir','parse_ini_file','readfile',
            'readlink','realpath','scandir','sha1_file','simplexml_load_file','stat','unlink',
            'directoryiterator','recursivedirectoryiterator','splfileinfo','splfileobject','addfile']
            .map(name=>[name,0]),
        ['hash_file',1], ['hash_hmac_file',1],
    ]);
    const rootLower=rootEntry.toLowerCase();
    const rootLiteral=value=>{
        const literal=/^(['"])([A-Za-z0-9._/-]+)\1$/.exec(value)?.[2];
        return Boolean(literal && posix.normalize(literal).replace(/^\/+|^(?:\.\.\/)+/g,'')
            .toLowerCase()===rootLower);
    };
    for (const [path,source] of new Map([...fixtureSources,...sources])) {
        const fromCheckout=sources.has(path);
        if (!fromCheckout && !source.toLowerCase().includes(rootLower)
            && !/\bgetcwd\s*\(|['"]GITHUB_WORKSPACE['"]/.test(source)) continue;
        const tokens=tokenize(source);
        if (!tokens) return 'Unsupported checkout source scope in '+path;
        const values=tokens.map(token=>token.value);
        const includes=phpStaticEdges(source,path);
        const provedImports=auditImports.get(path)?.imports;
        if (includes.targets.includes(rootEntry) || provedImports?.includes(rootEntry)) return 'PHP source loads the root entry in '+path;
        if (fromCheckout && !provedImports && (includes.unresolved.length || values.some(value=>
            /^(?:require|require_once|include|include_once)$/i.test(value) && value!==value.toLowerCase()))) {
            return 'Unresolved PHP loads in checkout scope '+path;
        }
        // A filename can be stored in a variable or passed to a helper. Keep
        // that literal in the observed scope even without a direct file call.
        if (fromCheckout && values.some(rootLiteral)) return 'Checkout scope refers to the root entry in '+path;

        const checkoutRoots=new Set();
        const physicalRoot=fromCheckout
            ? /^(?:getcwd \( \)|dirname \( __DIR__(?: , \d+)? \))$/i : /^getcwd \( \)$/i;
        for (let index=0;index<values.length-3;index++) {
            if (values[index]!=='$' || values[index+2]!=='=') continue;
            const end=values.indexOf(';',index+3);
            if (end<0) continue;
            const operand=values.slice(index+3,end).join(' ');
            if (physicalRoot.test(operand) || operand.startsWith('getenv ( \'GITHUB_WORKSPACE\'')) {
                checkoutRoots.add(values[index+1]);
            } else if (values[index+3]==='$' && checkoutRoots.has(values[index+4])
                && !/^\$ \w+ \. ['"]\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_.-]+['"]$/.test(operand)) {
                checkoutRoots.add(values[index+1]);
            }
        }

        for (let index=0;index<values.length;index++) {
            const observer=values[index].toLowerCase();
            const position=observers.get(observer);
            if (position===undefined || values[index+1]!=='(' || values[index-1]==='function') continue;
            const span=phpDispatchArguments(values,index+1)?.[position];
            if (!span) return 'Unresolved '+observer+' operand in '+path;
            const args=values.slice(span.start,span.end);
            const expression=args.join(' ');
            const checkoutAlias=args.some((value,offset)=>value==='$' && checkoutRoots.has(args[offset+1]));
            const atCheckout=checkoutAlias || /(?:\bgetcwd\s*\(|['"]GITHUB_WORKSPACE['"])/i.test(expression)
                || fromCheckout && /\bdirname\s*\(\s*__DIR__/i.test(expression);
            const rooted=args.length===1 && /^(['"])(?:\.\.?\/?|\/?[?*][\w*.?-]*)\1$/i.test(args[0]);
            if (args.some(rootLiteral) && (fromCheckout || atCheckout || !/\b__DIR__\b/.test(expression))) {
                return 'Root entry observed by '+observer+' in '+path;
            }
            if (!atCheckout && !rooted) continue;
            // A canonical literal child path cannot name this unrelated root
            // entry. Computed or whole-directory checkout observations cannot
            // prove which PHP bytes the child consumes.
            const literalChild=args.at(-1);
            const confined=/^(['"])\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_.-]+\1$/.test(literalChild ?? '')
                && !rootLiteral(literalChild) && (checkoutAlias && /^\$ \w+ \. ['"][^'"]+['"]$/.test(expression)
                    || /^(?:__DIR__|dirname \( __DIR__(?: , \d+)? \)) \. ['"][^'"]+['"]$/.test(expression));
            if (!confined) return 'Unresolved checkout path observed by '+observer+' in '+path;
        }
    }
    return null;
}

/** Determine which complete PHP load subgraphs are demonstrably unobservable.
 * @param {{entries:Map<string,object>,paths:Set<string>,edges:Array<{from:string,to:string,kind:string}>,reachable:Map<string,Set<string>>,symbols:Map<string,Set<string>>,roots:Set<string>,projections:Map<string,{identity:string,evidence:string[]}>,unobservableFunctions:Set<string>,loadObservers:Map<string,object>,mode:function(string):(?string),isolatedStartup:boolean}} owner Closed runtime graph, diagnostic projections, protected roots and isolated startup evidence.
 * @param {function(string):(?LoadToken[])} tokenize The trusted PHP tokenizer.
 * @param {function(string,string):{targets:readonly string[],unresolved:readonly object[]}} staticEdges Trusted PHP include resolver.
 * @param {function(object[],number):object|undefined} innermostUnit Declaration lookup by token index.
 * @returns {Map<string,string[]>} Omitted paths and their proven literal loading parents.
 */
export function projectOwnerPhpLoads(owner,tokenize,staticEdges,innermostUnit) {
    const {entries,paths,edges,reachable,symbols,roots,projections,unobservableFunctions,loadObservers,
        mode,isolatedStartup}=owner;
    const candidates=new Map(),direct=new Map(),projectedLoads=new Map();
    for (const [path,projection] of projections) {
        const entry=entries.get(path);
        const rawLoads=literalLoads(entry.content,path,tokenize);
        if (rawLoads.length) direct.set(path,rawLoads);
        const loads=literalLoads(projection.identity,path,tokenize);
        if (loads.length) projectedLoads.set(path,loads);
        if (!paths.has(path) || roots.has(path) || reachable.has(path) || mode(path)!=='100644'
            || entry.content.includes('?>') || entry.owned.units.some(unit=>
                unit.kind!=='function' || !unit.symbol.startsWith('gallery\\') || !unobservableFunctions.has(unit.symbol))) continue;
        const header=tokenize(withoutLoads(projection.identity,loads))?.map(token=>token.value).join(' ');
        if (header!==undefined && /^(?:declare \( strict_types = 1 \) ;(?: |$))?(?:namespace [A-Za-z_][A-Za-z0-9_]*(?: \\ [A-Za-z_][A-Za-z0-9_]*)* ;)?$/.test(header)) {
            candidates.set(path,{parents:new Set(),children:new Set()});
        }
    }
    if (candidates.size===0) return new Map();
    const observed=observedLoads(loadObservers,reachable,symbols,direct,isolatedStartup,tokenize,innermostUnit);
    if (observed.all) return new Map();
    for (const path of candidates.keys()) {
        const name=path.toLowerCase();
        if (observed.basenames.has(posix.basename(name))
            || [...observed.suffixes].some(suffix=>('/'+name).endsWith(suffix))) candidates.delete(path);
    }
    const removable=new Map();
    for (const [path,loads] of direct) {
        const selected=loads.filter(load=>candidates.has(load.target));
        if (selected.length===0) continue;
        const residual=staticEdges(withoutLoads(entries.get(path).content,selected),path);
        if (residual.unresolved.length) continue;
        const intact=new Set(residual.targets);
        const projected=new Set(projectedLoads.get(path)?.map(load=>load.target));
        removable.set(path,new Set(selected.filter(load=>!intact.has(load.target)
            && projected.has(load.target)).map(load=>load.target)));
    }
    for (const {from,to,kind} of edges) {
        candidates.get(from)?.children.add(to);
        if (!candidates.has(to)) continue;
        if (kind!=='php-include' || !removable.get(from)?.has(to)) candidates.delete(to);
        else candidates.get(to).parents.add(from);
    }
    const omitted=new Map();
    let changed=true;
    while (changed) {
        changed=false;
        for (const [path,{parents,children}] of candidates) {
            if (parents.size===0 || omitted.has(path) || [...children].some(child=>!omitted.has(child))) continue;
            omitted.set(path,[...parents].sort());
            changed=true;
        }
    }
    for (const [path,loads] of projectedLoads) {
        const selected=loads.filter(load=>omitted.has(load.target) && removable.get(path)?.has(load.target));
        if (!selected.length) continue;
        const projection=projections.get(path);
        projection.identity=withoutLoads(projection.identity,selected);
        projection.evidence.push('literal require_once effects are unobservable and their declaration files are excluded from owner identity');
    }
    return omitted;
}
