/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-audit-inputs.mjs
 * Module Type: Capacity Audit Identity Policy
 * Purpose: Project the central PHP audit launcher onto one selected log owner.
 * Responsibilities:
 *   - Read literal owner workload rows from the central audit registry
 *   - Bind each selected row to the PHP regression launcher and dispatch arm
 *   - Reject ambiguous, dynamic or malformed registry and launcher evidence
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/** Maximum source bytes accepted for one PHP audit input.
 * Type: number. Units: UTF-8 bytes. Scope: one immutable PHP audit source.
 * Consumers: phpTokens(). Rationale: refuse incomplete or oversized evidence.
 */
const MAX_SOURCE_BYTES=4*1024*1024;

/** Bound retained exact-source PHP tokenizations used across owner projections.
 * Value: 32 MiB estimated retained bytes and at most 12 source entries.
 * Type: integer. Units: estimated bytes and entries. Scope: one classifier process.
 * Consumers: phpTokens(). Rationale: reuse large immutable audit trees without
 * allowing mutation fixtures or repeated owner projections to grow memory unbounded.
 */
const MAX_TOKEN_CACHE_BYTES=32*1024*1024;
/** Upper bound on retained exact source tokenizations.
 * Type: integer. Units: source entries. Scope: one classifier process.
 * Consumers: phpTokens(). Rationale: cap Map overhead independently of source sizes.
 */
const MAX_TOKEN_CACHE_ENTRIES=12;
/** Estimated retained heap cost per significant token.
 * Type: integer. Units: bytes per token. Scope: bounded PHP token cache.
 * Consumers: phpTokens(). Rationale: account for token object and array references
 * conservatively when enforcing the cache memory ceiling.
 */
const TOKEN_CACHE_BYTES_PER_TOKEN=96;
/** LRU cache keyed by exact immutable source text, never by repository path.
 * Type: Map<string,{tokens:Array<object>,weight:number}>. Units: source entries.
 * Scope: one classifier process. Consumers: phpTokens(). Rationale: repeated
 * projections of the same Git blob reuse its lexical parse while overrides remain distinct.
 */
const PHP_TOKEN_CACHE=new Map();
let phpTokenCacheBytes=0;

/** Tokenize PHP source sufficiently to isolate balanced declarations and literal rows.
 * @param {string} source Complete PHP source bytes decoded as UTF-8.
 * @returns {Array<{value:string,kind:string,raw:string,start:number,end:number}>} Significant PHP tokens with exact source spelling and offsets.
 * @throws {Error} When comments, strings, or source bounds are malformed.
 */
function phpTokens(source) {
    if (typeof source!=='string') {
        throw new Error('BLOCKED capacity audit PHP source is missing or oversized.');
    }
    const sourceBytes=Buffer.byteLength(source,'utf8');
    if (sourceBytes>MAX_SOURCE_BYTES) {
        throw new Error('BLOCKED capacity audit PHP source is missing or oversized.');
    }
    const cached=PHP_TOKEN_CACHE.get(source);
    if (cached) {
        PHP_TOKEN_CACHE.delete(source);
        PHP_TOKEN_CACHE.set(source,cached);
        return cached.tokens;
    }
    const tokens=[];
    for (let index=0;index<source.length;) {
        const char=source[index];
        if (/\s/.test(char)) { index++;continue; }
        if (source.startsWith('//',index) || (char==='#' && source[index+1]!=='[')) {
            const end=source.indexOf('\n',index);index=end<0?source.length:end+1;continue;
        }
        if (source.startsWith('/*',index)) {
            const end=source.indexOf('*/',index+2);
            if (end<0) throw new Error('BLOCKED capacity audit PHP comment is unterminated.');
            index=end+2;continue;
        }
        if (source.startsWith('<<<',index)) {
            const opener=/^<<<\s*(?:(['"])([A-Za-z_][A-Za-z0-9_]*)\1|([A-Za-z_][A-Za-z0-9_]*))\s*\r?\n/.exec(source.slice(index));
            if (!opener) throw new Error('BLOCKED capacity audit PHP heredoc opener is malformed.');
            const label=opener[2]??opener[3],start=index;
            let lineStart=index+opener[0].length,end=-1;
            while (lineStart<source.length) {
                const lineEnd=source.indexOf('\n',lineStart),next=lineEnd<0?source.length:lineEnd+1;
                const line=source.slice(lineStart,lineEnd<0?source.length:lineEnd);
                const terminator=new RegExp('^[\\t ]*'+label+'(?=$|[;,\\)\\]])');
                const match=terminator.exec(line);
                if (match) { end=lineStart+match[0].length;break; }
                lineStart=next;
            }
            if (end<0) throw new Error('BLOCKED capacity audit PHP heredoc terminator is missing.');
            const raw=source.slice(start,end);
            tokens.push({value:raw,kind:'string',raw,start,end});index=end;continue;
        }
        if (char==="'" || char==='"') {
            const start=index++,quote=char;let value='',closed=false;
            while (index<source.length) {
                const next=source[index++];
                if (next==='\\') {
                    if (index>=source.length) break;
                    const escaped=source[index++];
                    value+=quote==="'" && escaped!=="'" && escaped!=='\\' ? `\\${escaped}` : escaped;
                } else if (next===quote) { closed=true;break; }
                else value+=next;
            }
            if (!closed) throw new Error('BLOCKED capacity audit PHP string is unterminated.');
            tokens.push({value,kind:'string',raw:source.slice(start,index),start,end:index});continue;
        }
        const identifier=/^[A-Za-z_$][A-Za-z0-9_$]*/.exec(source.slice(index));
        if (identifier) {
            tokens.push({value:identifier[0],kind:'word',raw:identifier[0],start:index,end:index+identifier[0].length});
            index+=identifier[0].length;continue;
        }
        const number=/^(?:0|[1-9][0-9]*)\b/.exec(source.slice(index));
        if (number) {
            tokens.push({value:number[0],kind:'number',raw:number[0],start:index,end:index+number[0].length});
            index+=number[0].length;continue;
        }
        const operator=['=>','??','->','::','===','!==','&&','||','...'].find(item=>source.startsWith(item,index));
        const value=operator??char;
        tokens.push({value,kind:'punctuation',raw:value,start:index,end:index+value.length});index+=value.length;
    }
    const weight=sourceBytes+tokens.length*TOKEN_CACHE_BYTES_PER_TOKEN;
    if (weight<=MAX_TOKEN_CACHE_BYTES) {
        while (PHP_TOKEN_CACHE.size>=MAX_TOKEN_CACHE_ENTRIES
            || phpTokenCacheBytes+weight>MAX_TOKEN_CACHE_BYTES) {
            const oldest=PHP_TOKEN_CACHE.entries().next().value;
            if (!oldest) break;
            PHP_TOKEN_CACHE.delete(oldest[0]);phpTokenCacheBytes-=oldest[1].weight;
        }
        PHP_TOKEN_CACHE.set(source,{tokens,weight});phpTokenCacheBytes+=weight;
    }
    return tokens;
}

/** Find a unique literal-key array and return its balanced token interval.
 * @param {Array<{value:string,kind:string,raw:string,start:number,end:number}>} tokens Significant PHP tokens.
 * @param {string} key Exact literal array key.
 * @returns {{start:number,end:number,open:number,close:number}} Token and source interval for the array value.
 * @throws {Error} When the key is duplicated or its value is not a literal array.
 */
function literalArray(tokens,key) {
    const matches=[];
    for (let index=0;index<tokens.length-2;index++) {
        if (tokens[index].kind==='string' && tokens[index].value===key
            && tokens[index+1].value==='=>') matches.push(index);
    }
    if (matches.length!==1) throw new Error(`BLOCKED capacity audit key ${key} is missing or ambiguous.`);
    const keyIndex=matches[0],open=keyIndex+2;
    if (tokens[open]?.value!=='[') throw new Error(`BLOCKED capacity audit key ${key} is not a literal array.`);
    let depth=0;
    for (let index=open;index<tokens.length;index++) {
        if (tokens[index].value==='[') depth++;
        else if (tokens[index].value===']' && --depth===0) {
            return {start:tokens[open].start,end:tokens[index].end,open,close:index};
        }
    }
    throw new Error(`BLOCKED capacity audit array ${key} is truncated.`);
}

/** Detect PHP variable interpolation in a double-quoted string or heredoc token.
 * @param {{kind:string,raw:string}} token Significant PHP token.
 * @returns {boolean} Whether PHP evaluates a variable interpolation in the string.
 */
function phpStringInterpolates(token) {
    if (token.kind!=='string') return false;
    const heredoc=token.raw.startsWith('<<<');
    if (heredoc && /^<<<\s*'/.test(token.raw)) return false;
    if (!heredoc && token.raw[0]!=='"') return false;
    const start=heredoc ? token.raw.indexOf('\n')+1 : 1;
    const end=heredoc ? token.raw.length : token.raw.length-1;
    for (let index=start;index<end;index++) {
        if (token.raw[index]==='\\') { index++;continue; }
        if (token.raw[index]==='$') return true;
    }
    return false;
}

/** Read the registry's inert preflight binding, which supplies profile list items only.
 * @param {Array<{value:string,kind:string,raw:string,start:number,end:number}>} tokens Significant PHP tokens.
 * @param {number} start First token after the required registry import.
 * @param {number} end Index of the registry assignment.
 * @returns {boolean} Whether a standalone list of literal preflight suite strings was bound.
 * @throws {Error} When the optional binding contains executable or unsupported syntax.
 */
function hasLiteralPreflightBinding(tokens,start,end) {
    if (start===end) return false;
    if (end<=start || tokens[start]?.kind!=='word' || tokens[start].value!=='$sourcePreflight'
        || tokens[start+1]?.raw!=='=' || tokens[start+2]?.raw!=='['
        || tokens[end-2]?.raw!==']' || tokens[end-1]?.raw!==';') {
        throw new Error('BLOCKED central audit registry has unreviewed pre-array executable effects.');
    }
    let index=start+3;
    while (index<end-2) {
        const token=tokens[index++];
        if (token.kind!=='string' || !["'",'"'].includes(token.raw[0]) || phpStringInterpolates(token)) {
            throw new Error('BLOCKED central audit source preflight must contain only literal strings.');
        }
        if (index<end-2 && tokens[index++].raw!==',') {
            throw new Error('BLOCKED central audit source preflight must be an unkeyed literal list.');
        }
    }
    return true;
}

/** Validate an array expression contains only inert PHP literal syntax.
 * @param {Array<{value:string,kind:string,raw:string,start:number,end:number}>} tokens Significant PHP tokens.
 * @param {number} open Index of the opening bracket token.
 * @param {number} [profilesOpen=-1] Opening bracket of the profiles list with a proven preflight binding.
 * @returns {number} Index of the matching closing bracket.
 * @throws {Error} When the array contains executable or malformed expressions.
 */
function inertArrayEnd(tokens,open,profilesOpen=-1) {
    const arrays=[];
    for (let index=open;index<tokens.length;index++) {
        const token=tokens[index];
        if (token.raw==='[') arrays.push(index);
        else if (token.raw===']') {
            arrays.pop();
            if (arrays.length===0) return index;
        } else if (token.raw==='...') {
            const profile=arrays[2];
            if (arrays.length!==3 || arrays[1]!==profilesOpen
                || tokens[profile-2]?.kind!=='string' || tokens[profile-1]?.raw!=='=>'
                || !['[',','].includes(tokens[index-1]?.raw)
                || tokens[index+1]?.kind!=='word' || tokens[index+1].value!=='$sourcePreflight'
                || ![',',']'].includes(tokens[index+2]?.raw)) {
                throw new Error('BLOCKED central PHP registry has an unsupported array spread.');
            }
            index++; // The spread operand is the previously proven literal list.
        } else if (phpStringInterpolates(token)) {
            throw new Error('BLOCKED central PHP registry array contains an interpolated string.');
        }
        else if (token.kind==='word' && !['true','false','null'].includes(token.value)) {
            throw new Error('BLOCKED central PHP registry array contains an executable identifier.');
        } else if (token.kind==='punctuation' && !['=>','[',']',',','-','.'].includes(token.value)) {
            throw new Error('BLOCKED central PHP registry array contains an executable operator.');
        } else if (token.raw==='.' && (tokens[index-1]?.kind!=='string' || tokens[index+1]?.kind!=='string')) {
            throw new Error('BLOCKED central PHP registry concatenation is not string-literal-only.');
        }
    }
    throw new Error('BLOCKED central PHP registry literal array is truncated.');
}

/** Bind registry-side executable framing while leaving unrelated literal rows independent.
 * @param {string} source Complete central audit registry source.
 * @returns {{prefix:string[],postlude:string[]}} Exact non-row executable framing.
 * @throws {Error} When registry literals or executable framing are not recognized.
 */
function registryExecutableEnvelope(source) {
    const tokens=phpTokens(source),anchors=[];
    for (let index=0;index<tokens.length-2;index++) {
        if (tokens[index].raw==='$registry' && tokens[index+1].raw==='=' && tokens[index+2].raw==='[') anchors.push(index+2);
    }
    if (anchors.length!==1) throw new Error('BLOCKED central audit registry literal assignment is missing or ambiguous.');
    const open=anchors[0];
    const expectedPrefix=['<','?','php','declare','(','strict_types','=','1',')',';','$phpRegistry','=','require','__DIR__','.'];
    const path=tokens[expectedPrefix.length];
    if (!expectedPrefix.every((value,index)=>tokens[index]?.raw===value)
        || path?.kind!=='string' || path.value!=='/audit_php_registry.php' || phpStringInterpolates(path)
        || tokens[expectedPrefix.length+1]?.raw!==';') {
        throw new Error('BLOCKED central audit registry has unreviewed pre-array executable effects.');
    }
    const preflightStart=expectedPrefix.length+2;
    const hasPreflight=hasLiteralPreflightBinding(tokens,preflightStart,open-2);
    const profilesOpen=hasPreflight ? literalArray(tokens,'profiles').open : -1;
    const close=inertArrayEnd(tokens,open,profilesOpen);
    const prefix=tokens.slice(0,open).map((token,index)=>
        index>=preflightStart && index<open-2 ? token.raw : token.value);
    const postlude=tokens.slice(close+1).map(item=>item.value);
    if (!postlude.includes('foreach') || !postlude.includes('serial_tests') || !postlude.includes('return')) {
        throw new Error('BLOCKED central audit registry postlude is incomplete.');
    }
    return {prefix,postlude};
}

/** Require the secondary PHP registry to be one pure returned literal array.
 * @param {string} source Complete PHP subregistry source.
 * @returns {void} No value; successful return proves no pre/post execution code.
 * @throws {Error} When the file is not a single inert array return.
 */
function assertPhpRegistryEnvelope(source) {
    const tokens=phpTokens(source);
    let start=-1;
    for (let index=0;index<tokens.length-2;index++) {
        if (tokens[index].value==='return' && tokens[index+1].value==='[') {
            if (start>=0) throw new Error('BLOCKED PHP audit subregistry has duplicate return arrays.');
            start=index;
        }
    }
    if (start<0) throw new Error('BLOCKED PHP audit subregistry has no literal return.');
    const expectedPrefix=['<','?','php','declare','(','strict_types','=','1',')',';'];
    if (tokens.slice(0,start).map(item=>item.value).join('\u001f')!==expectedPrefix.join('\u001f')) {
        throw new Error('BLOCKED PHP audit subregistry has pre-return executable effects.');
    }
    const close=inertArrayEnd(tokens,start+1);
    if (tokens[close+1]?.value!==';' || close!==tokens.length-2) {
        throw new Error('BLOCKED PHP audit subregistry has post-return executable effects.');
    }
}

/** Read the exact scalar fields from one registered capacity profile.
 * @param {string} source Complete central audit registry source.
 * @param {'archive'|'export'} owner Capacity workload owner.
 * @returns {{suite:string,test:string,owner:string,workload:number,routine_workload:number,timeout:number}} Literal selected registry row.
 * @throws {Error} When the row contains duplicates, missing fields or executable values.
 */
function registryRow(source,owner) {
    const tokens=phpTokens(source),section=literalArray(tokens,'log_capacity_tests');
    const suite=`log-${owner}-capacity`,matches=[];
    for (let index=section.open+1;index<section.close;index++) {
        if (tokens[index].kind==='string' && tokens[index].value===suite
            && tokens[index+1]?.value==='=>') matches.push(index);
    }
    if (matches.length!==1) throw new Error('BLOCKED selected capacity suite is missing or duplicated.');
    const open=matches[0]+2,values=Object.create(null);let depth=0,close=-1;
    if (tokens[open]?.value!=='[') throw new Error('BLOCKED selected capacity suite value is not a literal array.');
    for (let index=open;index<section.close;index++) {
        if (tokens[index].value==='[') depth++;
        else if (tokens[index].value===']') { if (--depth===0) { close=index;break; } }
        if (depth===1 && tokens[index].kind==='string' && tokens[index+1]?.value==='=>') {
            const field=tokens[index].value,value=tokens[index+2];
            if (Object.hasOwn(values,field) || !value || !['string','number'].includes(value.kind)
                || ![';',',',']'].includes(tokens[index+3]?.value)) {
                throw new Error('BLOCKED selected capacity row has duplicate or executable fields.');
            }
            values[field]=value.kind==='number'?Number(value.value):value.value;
        }
    }
    if (close<0 || Object.keys(values).sort().join(',')!=='owner,routine_workload,test,timeout,workload'
        || values.owner!==owner || !/^[a-z0-9_]+_test\.php$/.test(values.test)
        || !Number.isSafeInteger(values.workload) || !Number.isSafeInteger(values.routine_workload)
        || !Number.isSafeInteger(values.timeout) || values.workload<=0 || values.routine_workload<=0 || values.timeout<=0) {
        throw new Error('BLOCKED selected capacity row has an unsupported shape.');
    }
    return {suite,test:values.test,owner,workload:values.workload,
        routine_workload:values.routine_workload,timeout:values.timeout};
}

/** Preserve one literal nested registry row as owner-specific evidence.
 * @param {string} source Complete central audit registry source.
 * @param {string} sectionName Literal containing array key.
 * @param {string} rowName Selected test filename.
 * @returns {string} Exact source bytes for the selected row's literal value.
 * @throws {Error} When the row is absent, duplicated or not a literal array.
 */
function registryNestedRow(source,sectionName,rowName) {
    const tokens=phpTokens(source),section=literalArray(tokens,sectionName),matches=[];
    for (let index=section.open+1;index<section.close;index++) {
        if (tokens[index].kind==='string' && tokens[index].value===rowName
            && tokens[index+1]?.value==='=>') matches.push(index);
    }
    if (matches.length>1) throw new Error('BLOCKED selected PHP requirements row is duplicated.');
    if (!matches.length) return 'implicit-default';
    const open=matches[0]+2;
    if (tokens[open]?.value!=='[') throw new Error('BLOCKED selected PHP requirements row is not a literal array.');
    let depth=0;
    for (let index=open;index<section.close;index++) {
        if (tokens[index].value==='[') depth++;
        else if (tokens[index].value===']' && --depth===0) {
            return source.slice(tokens[open].start,tokens[index].end);
        }
    }
    throw new Error('BLOCKED selected PHP requirements row is truncated.');
}

/** Read one literal scalar from a keyed central subregistry.
 * @param {string} source Complete PHP registry source.
 * @param {string} sectionName Literal containing array key.
 * @param {string} rowName Selected filename key.
 * @returns {string|number|boolean|null} Scalar value or null when the row is absent.
 * @throws {Error} When the selected value is duplicate or executable.
 */
function registryScalar(source,sectionName,rowName) {
    const tokens=phpTokens(source),section=literalArray(tokens,sectionName),matches=[];
    for (let index=section.open+1;index<section.close;index++) {
        if (tokens[index].kind==='string' && tokens[index].value===rowName
            && tokens[index+1]?.value==='=>') matches.push(tokens[index+2]);
    }
    if (matches.length>1) throw new Error('BLOCKED selected PHP subregistry row is duplicated.');
    if (!matches.length) return null;
    const value=matches[0];
    if (!value || !['string','number','word'].includes(value.kind)
        || ![';',',',']'].includes(tokens[tokens.indexOf(value)+1]?.value)) {
        throw new Error('BLOCKED selected PHP subregistry value is not a literal scalar.');
    }
    if (value.kind==='number') return Number(value.value);
    if (value.kind==='string') return value.value;
    if (value.value==='true') return true;
    if (value.value==='false') return false;
    if (value.value==='null') return null;
    throw new Error('BLOCKED selected PHP subregistry value is unsupported.');
}

/** Locate exact PHP token sequences in significant tokens.
 * @param {Array<{value:string,kind:string,raw:string,start:number,end:number}>} tokens Significant PHP tokens.
 * @param {string[]} sequence Significant token values in order.
 * @returns {number[]} Starting token indexes of exact occurrences.
 */
function tokenSequenceIndexes(tokens,sequence) {
    const matches=[];
    for (let index=0;index<=tokens.length-sequence.length;index++) {
        if (sequence.every((value,offset)=>tokens[index+offset].value===value)) matches.push(index);
    }
    return matches;
}

/** Verify a required exact PHP token sequence occurs once in source.
 * @param {string} source PHP source bytes.
 * @param {string[]} sequence Significant token values in order.
 * @returns {boolean} Whether exactly one sequence was observed.
 */
function hasOneTokenSequence(source,sequence) {
    return tokenSequenceIndexes(phpTokens(source),sequence).length===1;
}

/** Find the closing brace paired with one opening brace.
 * @param {Array<{value:string,kind:string,raw:string,start:number,end:number}>} tokens Significant PHP tokens.
 * @param {number} open Index of the opening brace.
 * @returns {number} Index of its closing brace.
 * @throws {Error} When the brace block is unbalanced.
 */
function closingBrace(tokens,open) {
    if (tokens[open]?.value!=='{') throw new Error('BLOCKED expected PHP branch opening brace.');
    let depth=0;
    for (let index=open;index<tokens.length;index++) {
        if (tokens[index].value==='{') depth++;
        else if (tokens[index].value==='}' && --depth===0) return index;
    }
    throw new Error('BLOCKED PHP branch closing brace is missing.');
}

/** Prove an imported PHP helper has declaration-only load effects.
 * @param {string} path Repository path of the imported module.
 * @param {string} source Complete PHP module source.
 * @returns {{identity:unknown,imports:string[],evidence:string[]}} Symbol inventory and its exact static imports.
 * @throws {Error} When top-level executable statements exceed the reviewed guard/include forms.
 */
function declarationOnlyModule(path,source) {
    const tokens=phpTokens(source),symbols=[],imports=[],effects=[];
    let index=0;
    while (index<tokens.length) {
        const token=tokens[index];
        if (token.value==='<' && tokens[index+1]?.value==='?' && tokens[index+2]?.value==='php') { index+=3;continue; }
        if (token.value==='declare') {
            while (index<tokens.length && tokens[index++].value!==';') {}
            continue;
        }
        if (token.value==='namespace') {
            const start=index++;
            while (index<tokens.length && tokens[index++].value!==';') {}
            symbols.push(['namespace',tokens.slice(start,index).map(item=>item.value)]);continue;
        }
        if (token.value==='use') {
            const start=index++;
            while (index<tokens.length && tokens[index++].value!==';') {}
            symbols.push(['use',tokens.slice(start,index).map(item=>item.value)]);continue;
        }
        if (token.value==='const') {
            const declarationStart=index++;
            let expectName=true,brackets=0;
            while (index<tokens.length && tokens[index].value!==';') {
                if (tokens[index].value==='[') brackets++;
                else if (tokens[index].value===']') brackets--;
                if (brackets===0 && expectName && tokens[index].kind==='word') {
                    symbols.push(['const',tokens[index].value]);expectName=false;
                } else if (brackets===0 && tokens[index].value===',') expectName=true;
                index++;
            }
            if (tokens[index]?.value!==';') throw new Error('BLOCKED imported PHP constant declaration is truncated.');
            symbols.push(['const',tokens.slice(declarationStart,index+1).map(item=>item.value)]);
            index++;continue;
        }
        if (token.value==='function') {
            const start=index++;if (tokens[index]?.value==='&') index++;
            const name=tokens[index++];
            if (!name || name.kind!=='word' || tokens[index]?.value!=='(') throw new Error('BLOCKED imported PHP function declaration is dynamic.');
            let parens=0;
            for (;index<tokens.length;index++) {
                if (tokens[index].value==='(') parens++;
                else if (tokens[index].value===')' && --parens===0) { index++;break; }
            }
            if (parens!==0) throw new Error('BLOCKED imported PHP function signature is truncated.');
            const signature=tokens.slice(start,index).map(item=>item.value);
            while (index<tokens.length && tokens[index].value!=='{') {
                if (tokens[index].value===';') throw new Error('BLOCKED imported PHP function has no body.');
                signature.push(tokens[index++].value);
            }
            if (tokens[index]?.value!=='{') throw new Error('BLOCKED imported PHP function body is missing.');
            symbols.push(['function',name.value,signature]);
            let depth=0;
            for (;index<tokens.length;index++) {
                if (tokens[index].value==='{') depth++;
                else if (tokens[index].value==='}' && --depth===0) { index++;break; }
            }
            if (depth!==0) throw new Error('BLOCKED imported PHP function body is truncated.');
            continue;
        }
        if (token.value==='require_once' || token.value==='require') {
            const start=index;
            while (index<tokens.length && tokens[index].value!==';') index++;
            const expression=tokens.slice(start,index).map(item=>item.value);
            const include=/^require_once,__DIR__,\.,(\/[^/][A-Za-z0-9_./-]*\.php)$/.exec(expression.join(','));
            if (!include || include[1].split('/').some(part=>part==='..')) {
                throw new Error('BLOCKED imported PHP module has an unresolved top-level include.');
            }
            imports.push(path.slice(0,path.lastIndexOf('/')+1)+include[1].slice(1));index++;continue;
        }
        if (token.value==='\\' && tokens[index+1]?.value==='gallery_guard_cli_entrypoint'
            && tokens[index+2]?.value==='(' && tokens[index+3]?.value==='__FILE__'
            && tokens[index+4]?.value===')' && tokens[index+5]?.value===';') {
            effects.push(['cli-entrypoint-guard','__FILE__']);index+=6;continue;
        }
        const guardedEntry=[
            'if','(','isset','(','$_SERVER','[','SCRIPT_FILENAME',']',')','&&',
            'realpath','(','(','string',')','$_SERVER','[','SCRIPT_FILENAME',']',')','===','__FILE__',')',
            '{','exit','(','route_performance_cli','(',')',')',';','}',
        ];
        if (path==='scripts/audit_route_performance.php'
            && guardedEntry.every((value,offset)=>tokens[index+offset]?.value===value)) {
            effects.push(['direct-execution-guard',guardedEntry]);index+=guardedEntry.length;continue;
        }
        throw new Error(`BLOCKED imported PHP module has an unreviewed top-level effect: ${path}.`);
    }
    const names=symbols.filter(item=>item[0]==='function').map(item=>item[1]);
    if (new Set(names).size!==names.length) throw new Error('BLOCKED imported PHP module declares duplicate functions.');
    return {identity:{symbols,effects},imports,evidence:['top-level declarations and exact executable effects parsed for '+path]};
}

/** Verify the registry consumes only selected PHP serial policy for this workload.
 * @param {string} source Complete central audit registry source.
 * @returns {boolean} Whether the exact serial overlay remains declarative and centralized.
 */
function serialOverlayIsCentral(source) {
    return hasOneTokenSequence(source,['foreach','(','$phpRegistry','[','serial_tests',']','as','$name','=>','$reason',')'])
        && hasOneTokenSequence(source,['array_replace','(','$registry','[','php_test_requirements',']','[','$name',']','??','[',']',',','[','serial','=>','true',',','serial_reason','=>','$reason',']',',',')']);
}

/** Prove selected capacity source does not call declaration-only helper routines.
 * @param {string[]} sources Complete selected launcher and dispatch source snippets.
 * @param {Array<{identity:{symbols:Array<Array<unknown>>}}>} projections Proven declaration-only module projections.
 * @returns {boolean} Whether no direct call to any projected helper function appears.
 */
function selectedSourceAvoidsDeclarationHelpers(sources,projections) {
    const names=projections.flatMap(projection=>projection.identity.symbols
        .filter(symbol=>symbol[0]==='function').map(symbol=>symbol[1]));
    return sources.every(source=>{
        const tokens=phpTokens(source);
        return names.every(name=>!tokens.some((token,index)=>token.kind==='word'
            && token.value===name && tokens[index+1]?.value==='('));
    });
}

/** Prove the release-only helper is unreachable for the explicit suite selector.
 * @param {string} source Complete central audit runner source.
 * @param {string} suite Exact selected capacity suite.
 * @returns {boolean} Whether the exact CLI selector fixes a non-release label
 *     and the sole release helper require remains guarded by `profileLabel === 'release'`.
 */
function releaseImportIsUnreachable(source,suite) {
    const tokens=phpTokens(source);
    const assignmentCount=tokens.filter((token,index)=>token.value==='$profileLabel'
        && tokens[index+1]?.value==='=').length;
    const unsafeProfileWrites=tokens.some((token,index)=>token.value==='$GLOBALS'
        || token.value==='extract' || token.value==='parse_str' || token.value==='get_defined_vars'
        || token.value==='eval' || (token.value==='global' && tokens[index+1]?.value==='$profileLabel')
        || (token.value==='&' && (tokens[index-1]?.value==='$profileLabel'
            || tokens[index+1]?.value==='$profileLabel'))
        || token.value.startsWith('$$')
        || (token.value==='$' && (tokens[index+1]?.kind==='word' || tokens[index+1]?.value==='{')));
    const suiteLabel=['$profileLabel','=','suite:','.','$options','[','suite',']'];
    const optionGate=['if','(','$options','[','suite',']','!==','null',')','{'];
    const suiteIds=['$suiteIds','=','[','(','string',')','$options','[','suite',']',']'];
    const releaseGuard=['if','(','$profileLabel','===','release',')','{','try','{',
        'require_once','__DIR__','.','/release_qualification_lib.php',';'];
    const gateStarts=tokenSequenceIndexes(tokens,optionGate);
    const labelStarts=tokenSequenceIndexes(tokens,suiteLabel);
    const suiteIdsStarts=tokenSequenceIndexes(tokens,suiteIds);
    let suiteBranchProven=false;
    if (gateStarts.length===1 && labelStarts.length===1 && suiteIdsStarts.length===1) {
        const open=gateStarts[0]+optionGate.length-1,close=closingBrace(tokens,open);
        const directChild=start=>{
            if (start<=open || start>=close) return false;
            let depth=1;
            for (let index=open+1;index<start;index++) {
                if (tokens[index].value==='{') depth++;
                else if (tokens[index].value==='}') depth--;
            }
            return depth===1;
        };
        suiteBranchProven=directChild(labelStarts[0]) && directChild(suiteIdsStarts[0])
            && tokens[labelStarts[0]-1]?.value===';'
            && suiteIdsStarts[0]===open+1;
    }
    return !unsafeProfileWrites
        && assignmentCount===2
        && suiteBranchProven
        && hasOneTokenSequence(source,releaseGuard)
        && suiteAllowlistContains(source,suite);
}

/** Enumerate literal audit.php imports, omitting only a proven inactive release-only edge.
 * @param {string} source Complete central audit runner source.
 * @param {string} suite Selected capacity suite.
 * @param {boolean} [excludeRelease=releaseImportIsUnreachable(source,suite)] Whether the release-only helper edge was independently proven unreachable for this suite.
 * @returns {string[]} Canonical direct include paths in source order.
 * @throws {Error} When a direct include operand is dynamic or ambiguous.
 */
function auditDirectImports(source,suite,excludeRelease=releaseImportIsUnreachable(source,suite)) {
    const tokens=phpTokens(source),imports=new Map();
    const registryPrefix=['$registryPath','=','__DIR__','.','/audit_registry.php',
        ';','if','(','!','is_file','(','$registryPath',')',')','{','fwrite','(','STDERR',','];
    const registryBinding=tokenSequenceIndexes(tokens,registryPrefix);
    const registryDiagnostic=registryBinding[0]+registryPrefix.length;
    const registryTail=[')',';','exit','(','2',')',';','}','$registry','='];
    const registryUses=tokens.filter(token=>token.kind==='word' && token.value==='$registryPath');
    for (let index=0;index<tokens.length;index++) {
        const token=tokens[index];
        const kind=token.value.toLowerCase();
        if (token.kind!=='word' || !['require','require_once','include','include_once'].includes(kind)) continue;
        let relative=null;
        const path=tokens[index+3];
        if (tokens[index+1]?.raw==='__DIR__' && tokens[index+2]?.raw==='.'
            && path?.kind==='string' && /^(['"])\/[A-Za-z0-9_./-]+\.php\1$/.test(path.raw)
            && tokens[index+4]?.raw===';') {
            relative=path.value.slice(1);
        } else if (tokens[index+1]?.value==='$registryPath' && tokens[index+2]?.value===';'
            && registryBinding.length===1 && registryUses.length===3
            && tokens[registryDiagnostic]?.kind==='string' && !phpStringInterpolates(tokens[registryDiagnostic])
            && index===registryDiagnostic+registryTail.length+1
            && registryTail.every((value,offset)=>tokens[registryDiagnostic+offset+1]?.value===value)) {
            relative='audit_registry.php';
        } else {
            throw new Error('BLOCKED audit runner contains a dynamic direct include.');
        }
        if (relative.split('/').some(part=>!part || part==='.' || part==='..')) throw new Error('BLOCKED audit runner include path is noncanonical.');
        const target='scripts/'+relative;
        if (imports.has(target) && (kind!=='require_once' || imports.get(target)!==kind
            || target==='scripts/release_qualification_lib.php')) {
            throw new Error('BLOCKED audit runner repeats a direct include.');
        }
        // All literal require_once occurrences stay in the runner identity. An
        // ordinary canonical target contributes one dependency edge regardless
        // of which branch reaches it. The release guard proves a sole site only.
        imports.set(target,kind);
    }
    const paths=[...imports.keys()];
    return excludeRelease ? paths.filter(path=>path!=='scripts/release_qualification_lib.php') : paths;
}

/** Prove one selected suite is a literal member of the audit runner allowlist.
 * @param {string} source Complete central audit runner source.
 * @param {string} suite Selected suite identifier.
 * @returns {boolean} Whether exactly one literal suite entry is admitted.
 */
function suiteAllowlistContains(source,suite) {
    const tokens=phpTokens(source),anchors=[];
    for (let index=0;index<tokens.length-2;index++) {
        if (tokens[index].value==='$knownSuites' && tokens[index+1].value==='=' && tokens[index+2].value==='[') anchors.push(index+2);
    }
    if (anchors.length!==1) return false;
    let depth=0,occurrences=0;
    for (let index=anchors[0];index<tokens.length;index++) {
        if (tokens[index].value==='[') depth++;
        else if (tokens[index].value===']' && --depth===0) break;
        if (depth===1 && tokens[index].kind==='string' && tokens[index].value===suite) occurrences++;
    }
    return occurrences===1;
}

/** Preserve the actual CLI and profile-selection executable block.
 * @param {string} source Complete central audit runner source.
 * @returns {string} Exact source from registry loading through profile admission.
 * @throws {Error} When the executable block anchors are absent or ambiguous.
 */
function auditSelectionBlock(source) {
    const tokens=phpTokens(source),starts=[],ends=[];
    for (let index=0;index<tokens.length-2;index++) {
        if (tokens[index].value==='$registryPath' && tokens[index+1].value==='=') starts.push(index);
        if (tokens[index].value==='$knownSuites' && tokens[index+1].value==='=') ends.push(index);
    }
    if (starts.length!==1 || ends.length!==1 || starts[0]>=ends[0]) {
        throw new Error('BLOCKED central audit CLI/profile selection block is missing or ambiguous.');
    }
    return source.slice(tokens[starts[0]].start,tokens[ends[0]].start);
}

/** Isolate a named PHP function declaration by balanced braces.
 * @param {string} source Complete PHP source.
 * @param {Array<{value:string,kind:string,raw:string,start:number,end:number}>} tokens Significant PHP tokens.
 * @param {string} name Exact function name.
 * @returns {string} Exact function source including its declaration.
 * @throws {Error} When the declaration is missing, duplicated or malformed.
 */
function functionSource(source,tokens,name) {
    const starts=[];
    for (let index=0;index<tokens.length-2;index++) {
        if (tokens[index].value==='function' && tokens[index+1].value===name && tokens[index+2].value==='(') starts.push(index);
    }
    if (starts.length!==1) throw new Error(`BLOCKED capacity launcher function ${name} is missing or ambiguous.`);
    let parens=0,body=-1;
    for (let index=starts[0]+2;index<tokens.length;index++) {
        if (tokens[index].value==='(') parens++;
        else if (tokens[index].value===')' && --parens===0) {
            for (let cursor=index+1;cursor<tokens.length;cursor++) {
                if (tokens[cursor].value==='{') { body=cursor;break; }
                if (tokens[cursor].value===';') break;
            }
            break;
        }
    }
    if (body<0) throw new Error(`BLOCKED capacity launcher function ${name} has no body.`);
    let depth=0;
    for (let index=body;index<tokens.length;index++) {
        if (tokens[index].value==='{') depth++;
        else if (tokens[index].value==='}' && --depth===0) {
            return source.slice(tokens[starts[0]].start,tokens[index].end);
        }
    }
    throw new Error(`BLOCKED capacity launcher function ${name} is truncated.`);
}

/** Extract one selected arm from audit.php's final central suite dispatcher.
 * @param {string} source Complete central audit runner source.
 * @param {string} suite Exact selected capacity suite.
 * @returns {string} Exact source of the selected dispatch arm.
 * @throws {Error} When the dispatcher arm is missing, duplicated or unexpected.
 */
function dispatchArm(source,suite) {
    const tokens=phpTokens(source),matches=[];
    for (let index=0;index<tokens.length-4;index++) {
        if (tokens[index].value==='match' && tokens[index+1].value==='(' && tokens[index+2].value==='$suiteId') matches.push(index);
    }
    const arms=[];
    for (const match of matches) {
        let open=match+3;
        while (open<tokens.length && tokens[open].value!==')') open++;
        if (tokens[open+1]?.value!=='{') continue;
        let depth=0,close=-1;
        for (let index=open+1;index<tokens.length;index++) {
            if (tokens[index].value==='{') depth++;
            else if (tokens[index].value==='}' && --depth===0) { close=index;break; }
        }
        if (close<0) throw new Error('BLOCKED central audit suite dispatcher is truncated.');
        for (let index=open+2;index<close;index++) {
            if (tokens[index].kind!=='string' || tokens[index].value!==suite) continue;
            let arrow=index+1;
            while (arrow<close && tokens[arrow].value!=='=>') arrow++;
            if (arrow>=close) throw new Error('BLOCKED selected audit dispatch arm is malformed.');
            let end=arrow+1,paren=0,bracket=0,brace=0;
            for (;end<close;end++) {
                const value=tokens[end].value;
                if (value==='(') paren++; else if (value===')') paren--;
                else if (value==='[') bracket++; else if (value===']') bracket--;
                else if (value==='{') brace++; else if (value==='}') brace--;
                if (value===',' && paren===0 && bracket===0 && brace===0) break;
            }
            const arm=source.slice(tokens[index].start,tokens[end-1]?.end??tokens[arrow].end);
            const armTokens=phpTokens(arm),expected=['audit_run_php_regression','(','$registry',',','$suiteId',')'];
            if (armTokens.some((token,offset)=>expected.every((value,position)=>armTokens[offset+position]?.value===value))) {
                arms.push(arm);
            }
        }
    }
    if (arms.length!==1) throw new Error('BLOCKED selected audit suite does not have one expected PHP regression dispatch arm.');
    return arms[0];
}

/** Build the per-owner projection of registry and PHP launcher semantics.
 * @param {function(string):(?string)} read Immutable source reader.
 * @param {'archive'|'export'} owner Central capacity owner.
 * @returns {Map<string,{identity:unknown,imports:string[],evidence:string[]}>} Proven path projections for this owner.
 * @throws {Error} When any selected registry or launcher evidence is unresolved.
 */
export function capacityAuditProjection(read,owner) {
    if (!['archive','export'].includes(owner)) throw new Error('BLOCKED unknown capacity audit owner.');
    const registry=read('scripts/audit_registry.php'),audit=read('scripts/audit.php');
    const phpRegistry=read('scripts/audit_php_registry.php');
    if (typeof registry!=='string' || typeof audit!=='string' || typeof phpRegistry!=='string') {
        throw new Error('BLOCKED central audit input is missing.');
    }
    const row=registryRow(registry,owner),launcher=functionSource(audit,phpTokens(audit),'audit_run_php_regression');
    const arm=dispatchArm(audit,row.suite);
    const registryFrame=registryExecutableEnvelope(registry);
    assertPhpRegistryEnvelope(phpRegistry);
    const requirements=registryNestedRow(registry,'php_test_requirements',row.test);
    const serialPolicy=registryScalar(phpRegistry,'serial_tests',row.test);
    const releaseImportExcluded=releaseImportIsUnreachable(audit,row.suite);
    const directImports=auditDirectImports(audit,row.suite,releaseImportExcluded);
    const winappPath='scripts/audit_winapp.php',routePath='scripts/audit_route_performance.php';
    const winappSource=read(winappPath),routeSource=read(routePath);
    const admissionChecks=[
        ['serial-row',serialPolicy!==null],
        ['serial-overlay',serialOverlayIsCentral(registry)],
        ['known-suite',suiteAllowlistContains(audit,row.suite)],
        ['option-parser',hasOneTokenSequence(audit,['$options','=','parse_options','('])],
        ['suite-selector',hasOneTokenSequence(audit,['$suiteIds','=','[','(','string',')','$options','[','suite',']',']'])],
        ['capacity-row-lookup',hasOneTokenSequence(launcher,['$capacity','=','$registry','[','log_capacity_tests',']','[','$suiteId',']','??','null'])],
        ['capacity-argument',hasOneTokenSequence(launcher,['command','=>','$capacity','===','null','?','[','PHP_BINARY',',','$file',']',':','[','PHP_BINARY',',','$file',',','--capacity',']'])],
    ];
    const failedAdmissions=admissionChecks.filter(([,passed])=>!passed).map(([name])=>name);
    if (failedAdmissions.length) throw new Error('BLOCKED selected capacity admission is unresolved: '+failedAdmissions.join(', ')+'.');
    if (typeof winappSource!=='string' || typeof routeSource!=='string'
        || !directImports.includes(winappPath) || !directImports.includes(routePath)
        || directImports.filter(path=>path===winappPath || path===routePath).length!==2) {
        throw new Error('BLOCKED ordinary WinApp/route audit imports are missing or ambiguous.');
    }
    const winappProjection=declarationOnlyModule(winappPath,winappSource);
    const routeProjection=declarationOnlyModule(routePath,routeSource);
    if (!selectedSourceAvoidsDeclarationHelpers([launcher,arm],[winappProjection,routeProjection])) {
        throw new Error('BLOCKED selected capacity launcher reaches an independently projected audit helper.');
    }
    const output=new Map();
    output.set('scripts/audit_registry.php',{identity:{row,requirements,serial:serialPolicy},
        imports:['scripts/audit_php_registry.php','scripts/audit_performance_registry.php','scripts/audit_route_probe_registry.php'],evidence:[
        'literal log_capacity_tests row '+row.suite,'literal php_test_requirements row '+row.test,
        'literal serial_tests policy row '+row.test,
        'inert literal registry data and exact executable prelude/postlude',
    ]});
    output.set('scripts/audit.php',{identity:{tokens:phpTokens(audit).map(({kind,raw})=>[kind,raw]),function:launcher,dispatch:arm,
        selection:auditSelectionBlock(audit),selector:'--suite '+row.suite,
        known_suite:row.suite},imports:directImports,evidence:[
        'audit_run_php_regression declaration','central suite dispatch arm '+row.suite,
        'explicit --suite selector and known-suite admission','PHP capacity child argument construction',
        'complete central PHP audit source, including executable code and callable implementations',
        releaseImportExcluded
            ? 'release-only import omitted under the exact selected-suite guard proof'
            : 'release-only import retained because selected-suite guard proof was unresolved',
    ]});
    output.set(winappPath,winappProjection);
    output.set(routePath,routeProjection);
    output.set('scripts/audit_php_registry.php',{identity:{serial:serialPolicy,pureLiteralEnvelope:true},imports:[],
        evidence:['single inert returned PHP registry array','selected serial_tests row '+row.test]});
    for (const path of ['scripts/audit_performance_registry.php','scripts/audit_route_probe_registry.php']) {
        const source=read(path);
        if (typeof source!=='string') throw new Error('BLOCKED imported audit data registry is missing: '+path+'.');
        assertPhpRegistryEnvelope(source);
        output.set(path,{identity:{pureLiteralEnvelope:true},imports:[],
            evidence:['single inert returned literal array; data is unrelated to selected PHP capacity suite']});
    }
    // Keep source-level executable framing in the identity; ordinary literal rows are projected by owner.
    output.get('scripts/audit_registry.php').identity.executableFrame=registryFrame;
    return output;
}
