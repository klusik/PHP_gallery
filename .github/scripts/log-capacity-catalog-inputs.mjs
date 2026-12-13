/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-catalog-inputs.mjs
 * Module Type: Trusted Translation Catalog Projection
 * Purpose: Bind immutable translation inputs to workload lookups and loader cost.
 * Responsibilities:
 *   - Project catalog values from effective owner source references
 *   - Preserve catalog parsing and loading cost in the projected identity
 *   - Refuse value projection when lookup or catalog syntax is not proven
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

import {createHash} from 'node:crypto';
import {phpCapacityTokens,readLiteralPhpCatalog} from './log-capacity-dependencies.mjs';

/** Bound one catalog size envelope without making ordinary text edits a new workload.
 * Value: 65536. Type: number. Units: UTF-8 bytes per envelope. Scope: one loaded language pack.
 * Consumers: loaderCost.
 * Rationale: capacity identity tracks bounded parser resource classes; exact sizes
 *     remain in the report while small catalog edits within a class remain reusable.
 */
const CATALOG_BYTE_ENVELOPE_BYTES=64*1024;
/** Bound one resident translation dictionary table.
 * Value: 1024. Type: number. Units: unique keys per chunk. Scope: one loaded language pack.
 * Consumers: jsonChunkShape and loaderCost.
 * Rationale: mirror TRANSLATION_CATALOG_CHUNK_KEYS in translations.php while
 *     identifying parser and allocation boundary changes in the capacity digest.
 */
const CATALOG_CHUNK_KEYS=1024;

/** Hash canonical JSON projection data.
 * @param {unknown} value Trusted structured capacity identity.
 * @returns {string} Algorithm-qualified SHA-256 digest.
 */
function digest(value) {
    return 'sha256:'+createHash('sha256').update(JSON.stringify(value)).digest('hex');
}

/** Decode a catalog only when it is a plain dictionary of string values.
 * @param {string|null} source Immutable regular catalog bytes.
 * @param {boolean} php Whether the catalog uses the inert PHP literal envelope.
 * @returns {Record<string,string>|null} Decoded dictionary or null when unproven.
 */
function catalogValues(source,php) {
    if (source===null) return null;
    let value;
    try { value=php ? readLiteralPhpCatalog(source) : JSON.parse(source); }
    catch { return null; }
    if (!value || Array.isArray(value) || typeof value!=='object'
        || Object.values(value).some(entry=>typeof entry!=='string')) return null;
    return value;
}

/** Read one positional call argument without splitting nested calls or strings.
 * @param {string} source Source containing the opening parenthesis.
 * @param {number} opening Offset immediately after the opening parenthesis.
 * @param {number} position Zero-based argument index.
 * @returns {string|null} Argument source, or null when it cannot be isolated.
 */
function phpCallArgument(source,opening,position) {
    let depth=0,quote='',start=opening,current=0;
    for (let index=opening;index<source.length;index++) {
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

/** Find the closing parenthesis for a token-validated PHP call.
 * @param {string} code Comment/string-free same-length source view.
 * @param {number} opening Offset immediately after the opening parenthesis.
 * @returns {number} Closing offset, or -1 when the call cannot be bounded.
 */
function phpCallClose(code,opening) {
    let depth=1;
    for (let index=opening;index<code.length;index++) {
        if (code[index]==='(') depth++;
        else if (code[index]===')' && --depth===0) return index;
    }
    return -1;
}

/** Preserve PHP code and source offsets while blanking opaque strings/comments.
 * @param {string} source Complete immutable PHP source bytes.
 * @returns {string|null} Same-length code view, or null when bounded tokenization refuses it.
 */
function phpCodeView(source) {
    const tokens=phpCapacityTokens(source);
    if (!tokens) return null;
    const view=Array(source.length).fill(' ');
    for (const token of tokens) {
        if (token.value.startsWith("'") || token.value.startsWith('"')
            || token.value.startsWith('<<<')) continue;
        for (let index=token.start;index<token.end;index++) view[index]=source[index];
    }
    return view.join('');
}

/** Identify a named function enclosing one PHP expression.
 * @param {string} source Effective immutable PHP source projection.
 * @param {number} offset Expression offset in that source.
 * @returns {{name:string,parameters:string[],start:number}|null} Function signature or null.
 */
function phpFunctionAt(source,offset) {
    const declarations=[...source.slice(0,offset).matchAll(/\bfunction\s+([A-Za-z_]\w*)\s*\(([^()]*)\)/gi)];
    const declaration=declarations.at(-1);
    if (declaration && /\b(?:function\s*\(|fn\s*\()/.test(
        source.slice(declaration.index+declaration[0].length,offset),
    )) return null;
    return declaration ? {name:declaration[1],parameters:declaration[2].split(','),start:declaration.index} : null;
}

/** Bound one named function body in the comment/string-free source view.
 * @param {string} source PHP code view with source offsets preserved.
 * @param {number} offset Call offset inside the function.
 * @returns {{start:number,end:number}|null} Body interval, or null when unsupported.
 */
function phpFunctionRange(source,offset) {
    const owner=phpFunctionAt(source,offset);
    if (!owner) return null;
    const opening=source.indexOf('{',owner.start);
    if (opening<0 || opening>offset) return null;
    let depth=0;
    for (let index=opening;index<source.length;index++) {
        if (source[index]==='{') depth++;
        else if (source[index]==='}' && --depth===0) return {start:opening,end:index+1};
    }
    return null;
}

/** Resolve a PHP translation key expression without executing candidate code.
 * @param {string} expression One source expression.
 * @param {string} source Original immutable PHP source used to recover literals.
 * @param {string} code Same-length source view with comments and strings masked.
 * @param {number} offset Expression offset in both source views.
 * @param {Array<{path:string,source:string,code:string,source_kind?:'projected'|'full_source'}>} sources
 *     Complete effective owner PHP source records.
 * @param {Set<string>} [seen=new Set()] Function/parameter pairs already traversed.
 * @returns {{keys:string[],prefixes:string[]}|null} Closed literal scope, or null.
 */
function resolveKeyExpression(expression,source,code,offset,sources,seen=new Set()) {
    const value=expression.trim().replace(/^\((.*)\)$/s,'$1').trim();
    const literal=/^(['"])([A-Za-z0-9_.-]+)\1$/;
    const prefix=/^(['"])([A-Za-z0-9_.-]+)\1\s*\.\s*\$[A-Za-z_]\w*$/;
    const exact=literal.exec(value);
    if (exact) return {keys:[exact[2]],prefixes:[]};
    const pref=prefix.exec(value);
    if (pref) return {keys:[],prefixes:[pref[2]]};
    const alternatives=/^[^?;]+\?\s*(['"])([A-Za-z0-9_.-]+)\1\s*:\s*(['"])([A-Za-z0-9_.-]+)\3$/;
    const branch=alternatives.exec(value);
    if (branch) return {keys:[branch[2],branch[4]],prefixes:[]};
    const bare=/^\$([A-Za-z_]\w*)$/;
    const variable=bare.exec(value)?.[1];
    if (!variable) return null;
    return resolveKeyVariable(source,code,offset,variable,sources,seen);
}

/** Resolve local assignments or every immutable owner-local caller of a parameter.
 * @param {string} source Source containing the variable use.
 * @param {string} code Same-length source view with comments and strings masked.
 * @param {number} offset Variable-use offset in both source views.
 * @param {string} variable PHP local/parameter name without `$`.
 * @param {Array<{path:string,source:string,code:string,source_kind?:'projected'|'full_source'}>} sources
 *     Complete effective owner PHP source records.
 * @param {Set<string>} seen Function/parameter pairs already traversed.
 * @returns {{keys:string[],prefixes:string[]}|null} Closed literal scope, or null.
 */
function resolveKeyVariable(source,code,offset,variable,sources,seen) {
    const owner=phpFunctionAt(code,offset);
    const chain=owner ? owner.name+'::$'+variable : '<top>::$'+variable;
    if (seen.has(chain)) return null;
    const nextSeen=new Set(seen).add(chain);
    const bodyStart=owner?.start ?? 0;
    const body=code.slice(bodyStart,offset);
    const assignmentPattern=new RegExp('\\$'+variable+'\\s*=(?![=>])\\s*([^;]+);','g');
    const assignments=[...body.matchAll(assignmentPattern)];
    if (assignments.length) {
        const result={keys:[],prefixes:[]};
        for (const assignment of assignments) {
            const assignmentStart=bodyStart+assignment.index;
            const equals=code.indexOf('=',assignmentStart);
            const semicolon=assignmentStart+assignment[0].lastIndexOf(';');
            const assigned=source.slice(equals+1,semicolon).trim();
            const resolved=resolveKeyExpression(
                assigned,source,code,assignmentStart,sources,nextSeen,
            );
            if (!resolved) return null;
            result.keys.push(...resolved.keys);
            result.prefixes.push(...resolved.prefixes);
        }
        return result;
    }
    if (owner) {
        const position=owner.parameters.findIndex(parameter=>new RegExp('\\$'+variable+'\\b').test(parameter));
        if (position<0) return null;
        const keys=[];
        const prefixes=[];
        let observed=false;
        for (const candidate of sources) {
            const calls=new RegExp('\\b'+owner.name+'\\s*\\(','gi');
            for (const match of candidate.code.matchAll(calls)) {
                if (isPhpFunctionDeclaration(candidate.code,match.index)) continue;
                observed=true;
                const argument=phpCallArgument(candidate.source,match.index+match[0].length,position);
                const resolved=argument && resolveKeyExpression(
                    argument,candidate.source,candidate.code,match.index,sources,nextSeen,
                );
                if (!resolved) return null;
                keys.push(...resolved.keys);
                prefixes.push(...resolved.prefixes);
            }
        }
        return observed ? {keys,prefixes} : null;
    }
    return null;
}

/** Find local PHP function aliases imported from the translation service.
 * @param {string} source Effective immutable PHP source projection.
 * @param {string} functionName Unaliased translation function basename.
 * @returns {Set<string>} Names callable in this source, including the canonical basename.
 */
function phpTranslationFunctionNames(source,functionName) {
    const names=new Set([functionName]);
    const imports=/\buse\s+function\s+([\\A-Za-z_]\w*(?:\\[A-Za-z_]\w*)*)(?:\s+as\s+([A-Za-z_]\w*))?\s*;/g;
    for (const match of source.matchAll(imports)) {
        const imported=match[1].split('\\').at(-1);
        if (imported.toLowerCase()===functionName.toLowerCase()) names.add(match[2] ?? imported);
    }
    const grouped=/\buse\s+function\s+[\\A-Za-z_]\w*(?:\\[A-Za-z_]\w*)*\\\{([^}]+)\}\s*;/g;
    for (const match of source.matchAll(grouped)) {
        for (const item of match[1].split(',')) {
            const imported=/^\s*([A-Za-z_]\w*)(?:\s+as\s+([A-Za-z_]\w*))?\s*$/.exec(item);
            if (imported?.[1].toLowerCase()===functionName.toLowerCase()) {
                names.add(imported[2] ?? imported[1]);
            }
        }
    }
    return names;
}

/** Build a call matcher for canonical and aliased function names.
 * @param {Set<string>} names Local PHP function identifiers.
 * @returns {RegExp} Global call matcher.
 */
function phpFunctionCallMatcher(names) {
    const alternatives=[...names].map(name=>name.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')).join('|');
    return new RegExp('\\b(?:'+alternatives+')\\s*\\(','gi');
}

/** Identify declaration syntax so a callable name is not mistaken for a call site.
 * @param {string} source PHP source containing a possible name token.
 * @param {number} offset Start of the name token.
 * @returns {boolean} Whether the token follows a named function declaration.
 */
function isPhpFunctionDeclaration(source,offset) {
    return /\bfunction\s*&?\s*$/i.test(source.slice(Math.max(0,offset-20),offset));
}

/** Collect every trusted catalog key and identify any computed scope left open.
 * @param {Map<string,{source:string,evidence:string[],source_kind?:'projected'|'full_source'}>} sources
 *     Effective PHP source projections keyed by canonical immutable path.
 * @returns {{keys:Set<string>,dynamic:boolean,dynamicReasons:string[],evidence:string[]}}
 *     Proven exact/prefix lookups and path:line reasons for fail-closed dynamic sites.
 */
function lookupKeys(sources) {
    const keys=new Set();
    const evidence=[];
    let dynamic=false;
    const dynamicReasons=[];
    const sourceRecords=[];
    for (const [path,projection] of sources) {
        if (!path || !projection || typeof projection.source!=='string') {
            dynamic=true;
            dynamicReasons.push(String(path)+' missing effective PHP source; full catalog bytes bound');
            continue;
        }
        const source=projection.source;
        const code=phpCodeView(source);
        if (code===null) {
            dynamic=true;
            dynamicReasons.push(path+':1 PHP tokenizer refused source; '
                +(projection.source_kind==='full_source' ? 'full-source fallback, ' : '')
                +'full catalog bytes bound');
            continue;
        }
        const record={path,source,code,source_kind:projection.source_kind};
        sourceRecords.push(record);
    }
    for (const {path,source,code,source_kind} of sourceRecords) {
        const recordScope=(scope,line,description)=>{
            for (const key of scope.keys) keys.add(key);
            for (const prefix of scope.prefixes) keys.add(prefix+'*');
            for (const key of scope.keys) evidence.push(path+':'+line+' '+description+' key '+key);
            for (const prefix of scope.prefixes) evidence.push(path+':'+line+' '+description+' prefix '+prefix+'*');
        };
        const failClosed=(line,description)=>{
            dynamic=true;
            dynamicReasons.push(path+':'+line+' '+description+'; '
                +(source_kind==='full_source' ? 'full-source fallback, ' : '')
                +'full catalog bytes bound');
        };
        const tNames=phpTranslationFunctionNames(code,'t');
        for (const match of code.matchAll(phpFunctionCallMatcher(tNames))) {
            if (isPhpFunctionDeclaration(code,match.index)) continue;
            const expression=phpCallArgument(source,match.index+match[0].length,0);
            const scope=expression && resolveKeyExpression(expression,source,code,match.index,sourceRecords);
            const line=source.slice(0,match.index).split('\n').length;
            if (!scope) failClosed(line,'dynamic t() key expression '+(expression ?? '<unparsed>'));
            else recordScope(scope,line,'t() call');
        }
        const catalogNames=phpTranslationFunctionNames(code,'translation_catalog_value');
        for (const match of code.matchAll(phpFunctionCallMatcher(catalogNames))) {
            if (isPhpFunctionDeclaration(code,match.index)) continue;
            const keyExpression=phpCallArgument(source,match.index+match[0].length,1);
            if (!keyExpression) { failClosed(source.slice(0,match.index).split('\n').length,
                'unparsed translation_catalog_value key');continue; }
            const enclosing=phpFunctionAt(code,match.index);
            // Only the production t() implementation may pass its known base
            // key or cardinal suffix probe to this low-level primitive. Its
            // complete call domain is independently derived from t() callers.
            if (enclosing?.name==='t' && /^\$key(?:\s*\.\s*\$suffix)?$/.test(keyExpression)) {
                evidence.push(path+':'+source.slice(0,match.index).split('\n').length
                    +' translation_catalog_value inherits the proven t() call domain');
                continue;
            }
            const scope=resolveKeyExpression(keyExpression,source,code,match.index,sourceRecords);
            const line=source.slice(0,match.index).split('\n').length;
            if (!scope) failClosed(line,'dynamic translation_catalog_value key '+keyExpression);
            else recordScope(scope,line,'catalog value');
        }
        const loadNames=phpTranslationFunctionNames(code,'translation_load_language');
        const loadedDictionaries=[...code.matchAll(new RegExp(
            '\\$([A-Za-z_]\\w*)\\s*=\\s*(?:'+[...loadNames].join('|')+')\\s*\\(','gi',
        ))]
            .map(match=>({variable:match[1],offset:match.index}));
        for (const dictionary of loadedDictionaries) {
            const range=phpFunctionRange(code,dictionary.offset);
            const start=range?.start ?? 0;
            const end=range?.end ?? code.length;
            const regionCode=code.slice(start,end);
            const reads=new RegExp('\\$'+dictionary.variable+'\\s*\\[\\s*\\$([A-Za-z_]\\w*)\\s*\\]','g');
            const coveredReads=new Set();
            for (const match of regionCode.matchAll(reads)) {
                const variable=match[1];
                const offset=start+match.index;
                coveredReads.add(offset);
                const scope=resolveKeyVariable(source,code,offset,variable,sourceRecords,new Set());
                const line=source.slice(0,offset).split('\n').length;
                if (!scope) failClosed(line,'dynamic translation_load_language key');
                else recordScope(scope,line,'loaded dictionary');
            }
            const symbol=new RegExp('\\$'+dictionary.variable+'\\b','g');
            for (const use of regionCode.matchAll(symbol)) {
                const offset=start+use.index;
                if (offset===dictionary.offset || coveredReads.has(offset)) continue;
                const after=regionCode.slice(use.index+use[0].length);
                const before=regionCode.slice(Math.max(0,use.index-40),use.index);
                if (/^\s*\[\s*\$[A-Za-z_]\w*\s*\]/.test(after)
                    || /array_key_exists\s*\([^)]*,\s*$/.test(before)) continue;
                failClosed(source.slice(0,offset).split('\n').length,
                    'translation_load_language dictionary escapes or is iterated');
                break;
            }
        }
        const assignedLoader=/\$[A-Za-z_]\w*\s*=\s*$/;
        for (const match of code.matchAll(phpFunctionCallMatcher(loadNames))) {
            if (isPhpFunctionDeclaration(code,match.index)) continue;
            if (assignedLoader.test(code.slice(Math.max(0,match.index-100),match.index))) continue;
            const close=phpCallClose(code,match.index+match[0].length);
            const line=source.slice(0,match.index).split('\n').length;
            if (close<0) {
                failClosed(line,'unbounded translation_load_language result');
                continue;
            }
            const remainder=code.slice(close+1);
            if (!/^\s*\[/.test(remainder)) {
                failClosed(line,'translation_load_language result is passed, returned or iterated');
                continue;
            }
            const bracketStart=close+1+remainder.indexOf('[');
            let depth=0,bracketEnd=-1;
            for (let index=bracketStart;index<code.length;index++) {
                if (code[index]==='[') depth++;
                else if (code[index]===']' && --depth===0) { bracketEnd=index;break; }
            }
            if (bracketEnd<0) {
                failClosed(line,'unbounded translation_load_language array key');
                continue;
            }
            const expression=source.slice(bracketStart+1,bracketEnd).trim();
            const scope=resolveKeyExpression(expression,source,code,bracketStart,sourceRecords);
            if (!scope) failClosed(line,'dynamic direct translation_load_language key '+expression);
            else recordScope(scope,line,'direct loaded dictionary');
        }
    }
    return {keys,dynamic,dynamicReasons,evidence:[...new Set(evidence)].sort()};
}

/** Reproduce the maintained JSON reader's key-chunk boundary without evaluating PHP.
 * @param {string} source Immutable JSON catalog bytes.
 * @returns {number|null} Actual chunk count, or null when production uses native JSON fallback.
 */
function jsonChunkShape(source) {
    const lines=source.split(/\r?\n/).map(line=>line.trim()).filter(Boolean);
    if (lines.length<2 || lines[0]!=='{' || lines.at(-1)!=='}') return null;
    let chunkCount=0;
    let current=new Set();
    for (let index=1;index<lines.length-1;index++) {
        const line=lines[index];
        const entry=line.endsWith(',') ? line.slice(0,-1) : line;
        if (line.endsWith(',') !== (index<lines.length-2)) return null;
        let parsed;
        try { parsed=JSON.parse('{'+entry+'}'); } catch { return null; }
        const keys=Object.keys(parsed);
        if (keys.length!==1) return null;
        current.add(keys[0]);
        if (current.size>=CATALOG_CHUNK_KEYS) {
            chunkCount++;
            current=new Set();
        }
    }
    if (current.size) chunkCount++;
    return chunkCount;
}

/** Describe exact loader metrics and the bounded capacity identity.
 * Type: object. Units: bytes, unique entries and chunks. Scope: one catalog file.
 * Consumers: trustedTranslationCatalogInputs and report details.
 * Rationale: exact sizes are diagnostic; digest identity tracks parser mode,
 *     actual chunk boundary and byte envelope to tolerate unrelated small edits.
 * @param {string} path Canonical immutable catalog path.
 * @param {string} source Immutable catalog bytes.
 * @param {Record<string,string>|null} values Parsed inert values, if available.
 * @returns {{bytes:number,entries:number,chunks:number,mode:string,identity:object}} Exact metrics plus digest resource identity.
 */
function loaderCost(path,source,values) {
    const bytes=Buffer.byteLength(source,'utf8');
    const entries=values ? Object.keys(values).length : -1;
    // The production reader uses a 1024 key bound. Count the ceiling across all
    // entries because loading a requested value still traverses this pack.
    let mode=values ? path.endsWith('.php') ? 'php-literal' : 'json-native' : 'native-fallback';
    let chunks=entries<0 ? -1 : Math.ceil(entries/CATALOG_CHUNK_KEYS);
    if (values && path.endsWith('.json')) {
        const chunkCount=jsonChunkShape(source);
        mode=chunkCount===null ? 'json-native-fallback' : 'json-chunk-reader';
        if (chunkCount!==null) chunks=chunkCount;
    }
    return {bytes,entries,chunks,mode,
        identity:{byte_envelope:Math.ceil(bytes/CATALOG_BYTE_ENVELOPE_BYTES),chunks,mode}};
}

/** Project trusted owner references onto catalog blobs from one immutable tree.
 * @param {{sources:Map<string,{source:string,evidence:string[],source_kind?:'projected'|'full_source'}>,catalogPaths:string[],read:function(string):(?string)}} input
 *     Effective PHP source projections keyed by canonical Git path, all catalog paths,
 *     and an immutable regular-blob reader.
 * @returns {{byPath:Record<string,{effective_digest:string,reason:string,cost:object}>,unresolved:string[]}}
 *     Per-path projected identities and unresolved source/catalog evidence.
 */
export function trustedTranslationCatalogInputs(input) {
    const {sources,catalogPaths,read}=input;
    const references=lookupKeys(sources);
    const byPath={};
    const unresolved=[];
    for (const path of [...new Set(catalogPaths)].sort()) {
        if (!/^app\/lang\/[A-Za-z0-9_-]+\.(?:json|php)$/.test(path)) {
            unresolved.push('Noncanonical translation catalog path '+path);
            continue;
        }
        const source=read(path);
        if (source===null) {
            byPath[path]={effective_digest:digest({path,absent:true}),reason:'catalog absent',cost:{bytes:0,entries:0,chunks:0,mode:'absent'}};
            continue;
        }
        if (path.endsWith('.php') && read(path.slice(0,-4)+'.json')!==null) {
            byPath[path]={effective_digest:digest({path,ignored:true}),
                reason:'JSON catalog has precedence; PHP file is not loaded',
                cost:{bytes:0,entries:0,chunks:0,mode:'shadowed-php-fallback'}};
            continue;
        }
        const values=catalogValues(source,path.endsWith('.php'));
        const cost=loaderCost(path,source,values);
        const costReason='loader mode '+cost.mode+', '+cost.chunks+' chunks, '
            +cost.identity.byte_envelope+' byte envelopes of '+CATALOG_BYTE_ENVELOPE_BYTES+' bytes';
        if (references.dynamic || !values) {
            const reason=references.dynamic
                ? references.dynamicReasons.join('; ') || 'computed lookup: full catalog bytes bound'
                : 'catalog parsing is not proven inert: full catalog bytes bound';
            byPath[path]={effective_digest:digest({path,source,cost:cost.identity}),
                reason:reason+'; '+costReason,cost};
            continue;
        }
        const exact=[...references.keys].filter(key=>!key.endsWith('*')).sort();
        const prefixes=[...references.keys].filter(key=>key.endsWith('*')).map(key=>key.slice(0,-1));
        const selected=exact.map(key=>[key,values[key] ?? null]);
        for (const key of Object.keys(values).sort()) {
            if (prefixes.some(prefix=>key.startsWith(prefix))) selected.push([key,values[key]]);
        }
        // t() may probe cardinal variants when count is supplied. Include all
        // forms for every statically referenced base key; nonused variants are
        // harmlessly conservative and keep the projection independent of PHP
        // call argument formatting.
        for (const key of references.keys) {
            for (const suffix of ['.one','.few']) {
                if (Object.hasOwn(values,key+suffix)) selected.push([key+suffix,values[key+suffix]]);
            }
        }
        byPath[path]={effective_digest:digest({path,selected,cost:cost.identity}),
            reason:'source-proven lookup values ('+references.evidence.join(', ')
                +') plus '+costReason,cost};
    }
    return {byPath,unresolved};
}
