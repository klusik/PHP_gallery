/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-php-dispatch.mjs
 * Module Type: PHP Indirect Dispatch Boundary
 * Purpose: Refuse unresolved callbacks and indirect execution in reachable capacity PHP.
 * Responsibilities:
 *   - Inspect only tokenized top-level and reachable declaration scopes
 *   - Validate callback arguments at trusted native dispatch APIs
 *   - Preserve exact token indexes for bounded diagnostics
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/** Maximum actionable findings retained from one immutable PHP source.
 * Type: number. Units: findings. Scope: one source file per capacity owner.
 * Consumers: validateReachablePhpDispatch. Rationale: keep unresolved policy evidence bounded.
 */
const MAX_DISPATCH_FINDINGS=32;

/** Exact token span in a caller-supplied PHP token array.
 * @typedef {{start:number,end:number}} PhpArgumentSpan
 */
/** Offset-preserving token from the bounded PHP lexer.
 * @typedef {{value:string,start:number,end:number}} PhpDispatchToken
 */
/** Reachable PHP source scope using JavaScript source offsets.
 * @typedef {{start:number,end:number,symbol:string}} PhpDispatchScope
 */
/** One bounded unresolved indirect-dispatch reason.
 * @typedef {{reason:string,index:number}} PhpDispatchFinding
 */
/** Exact literal repository callback target discovered during validation.
 * @typedef {{name:string,kind:'function'|'method'|'instance-method',index:number,paths?:string[],receiver?:string}} PhpDispatchTarget
 */
/** Safe global PHP builtins accepted as literal callbacks only after repository shadow checks.
 * Type: readonly Set<string>. Units: PHP callable names. Scope: trusted literal callback classification.
 * Consumers: classifyLiteralCallback. Rationale: unrelated external names remain unresolved.
 */
const TRUSTED_GLOBAL_CALLBACKS=new Set([
    'intval','strval','floatval','count','trim','strtolower','strtoupper','basename','rawurlencode',
    'is_array','is_string',
]);

/** Read token values without changing the lexer's original token indexes.
 * @param {Array<string|PhpDispatchToken>} tokens Exact PHP token array or its value projection.
 * @returns {string[]} Token values in original order.
 */
function tokenValues(tokens) {
    if (!Array.isArray(tokens)) return [];
    if (!tokens.length || typeof tokens[0]==='string') return tokens;
    return tokens.map(token=>typeof token==='string'?token:token?.value);
}

/** Find a delimiter's matching close while respecting nested parentheses, brackets and braces.
 * @param {string[]} tokens Token values from the immutable PHP lexer.
 * @param {number} openIndex Index of an opening `(`, `[` or `{` token.
 * @returns {number} Matching close index, or -1 when nesting is malformed.
 */
function matchingDelimiter(tokens,openIndex) {
    const pairs={'(':')','[':']','{':'}'};
    const first=pairs[tokens[openIndex]];
    if (!first) return -1;
    const stack=[first];
    for (let index=openIndex+1;index<tokens.length;index++) {
        const value=tokens[index];
        if (pairs[value]) stack.push(pairs[value]);
        else if (value===')' || value===']' || value==='}') {
            if (stack.pop()!==value) return -1;
            if (!stack.length) return index;
        }
    }
    return -1;
}

/** Split a call's positional arguments while preserving nested expression spans.
 * @param {Array<string|PhpDispatchToken>} tokens Exact original token array or its value projection.
 * @param {number} openIndex Index of the call's opening parenthesis.
 * @returns {PhpArgumentSpan[]|null} Zero-based half-open argument token spans, or null for malformed nesting.
 */
export function phpDispatchArguments(tokens,openIndex) {
    const values=tokenValues(tokens);
    if (!Number.isSafeInteger(openIndex) || values[openIndex]!=='(') return null;
    const args=[];
    let start=openIndex+1,paren=0,bracket=0,brace=0;
    for (let index=openIndex+1;index<values.length;index++) {
        const value=values[index];
        if (value==='(') paren++;
        else if (value===')') {
            if (paren===0 && bracket===0 && brace===0) {
                if (start<index) args.push({start,end:index});
                else if (args.length && values[index-1]!==',') return null;
                return args;
            }
            if (paren===0) return null;
            paren--;
        } else if (value==='[') bracket++;
        else if (value===']') { if (bracket===0) return null; bracket--; }
        else if (value==='{') brace++;
        else if (value==='}') { if (brace===0) return null; brace--; }
        else if (value===',' && paren===0 && bracket===0 && brace===0) {
            args.push({start,end:index});start=index+1;
        }
    }
    return null;
}

/** Remove only fully enclosing parentheses from one argument span.
 * @param {string[]} tokens Original token values.
 * @param {PhpArgumentSpan} argument Positional expression span.
 * @returns {PhpArgumentSpan} Span without balanced outer parentheses.
 */
function stripOuterParentheses(tokens,argument) {
    let {start,end}=argument;
    while (start<end && tokens[start]==='(' && matchingDelimiter(tokens,start)===end-1) {
        start++;end--;
    }
    return {start,end};
}

/** Prove one complete argument is an inline anonymous closure or arrow callable.
 * @param {Array<string|PhpDispatchToken>} tokens Exact original token array or its value projection.
 * @param {PhpArgumentSpan} argument Positional callback argument span.
 * @returns {boolean} True for one exact anonymous function or arrow expression, optionally `static`.
 */
export function isInlinePhpCallable(tokens,argument) {
    const values=tokenValues(tokens);
    if (!Number.isSafeInteger(argument?.start) || !Number.isSafeInteger(argument?.end)
        || argument.start<0 || argument.end>values.length || argument.start>=argument.end) return false;
    const {start,end}=stripOuterParentheses(values,argument);
    let cursor=start;
    if (values[cursor]==='static') cursor++;
    if (values[cursor]==='fn') {
        const open=values[cursor+1]==='('?cursor+1:-1;
        const close=open<0?-1:matchingDelimiter(values,open);
        if (close<0 || close>=end) return false;
        let arrow=close+1;
        if (values[arrow]===':') {
            arrow++;
            let paren=0,bracket=0;
            for (;arrow<end;arrow++) {
                const token=values[arrow];
                if (token==='(') paren++;
                else if (token===')') { if (paren===0) return false;paren--; }
                else if (token==='[') bracket++;
                else if (token===']') { if (bracket===0) return false;bracket--; }
                else if (token==='=>' && paren===0 && bracket===0) break;
                else if ((token===',' || token===';') && paren===0 && bracket===0) return false;
                else if (!/^(?:[A-Za-z_][A-Za-z0-9_]*|\\|\?|\||&|\(|\)|\[|\])$/.test(token)) return false;
            }
        }
        return arrow<end && values[arrow]==='=>' && arrow+1<end;
    }
    if (values[cursor]!=='function') return false;
    cursor++;
    if (values[cursor]==='&') cursor++;
    if (values[cursor]!=='(') return false;
    const signatureEnd=matchingDelimiter(values,cursor);
    if (signatureEnd<0 || signatureEnd>=end) return false;
    let body=-1,paren=0,bracket=0;
    for (let index=signatureEnd+1;index<end;index++) {
        const value=values[index];
        if (value==='(') paren++;
        else if (value===')') { if (paren===0) return false;paren--; }
        else if (value==='[') bracket++;
        else if (value===']') { if (bracket===0) return false;bracket--; }
        else if (value==='{' && paren===0 && bracket===0) { body=index;break; }
        else if (value===';' && paren===0 && bracket===0) return false;
    }
    return body>=0 && matchingDelimiter(values,body)===end-1;
}

/** Unwrap one simple callback literal without interpreting PHP escapes or interpolation.
 * @param {string} token Exact quoted token value.
 * @returns {string|null} Plain PHP callable name, or null for computed/escaped strings.
 */
function literalCallableName(token) {
    if (typeof token!=='string' || token.length<3 || !['\'', '"'].includes(token[0]) || token.at(-1)!==token[0]) return null;
    let value=token.slice(1,-1);
    if (token[0]==='\'') value=value.replace(/\\\\|\\'/g,escape=>escape==='\\\\'?'\\':"'");
    else {
        if (/\\(?![\\"])/.test(value)) return null;
        value=value.replace(/\\\\|\\"/g,escape=>escape==='\\\\'?'\\':'"');
    }
    return /^\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*(?:::[A-Za-z_][A-Za-z0-9_]*)?$/.test(value)
        ? value.replace(/^\\/,'') : null;
}

/** Resolve only the exact `__NAMESPACE__ . '\\name'` callback expression.
 * @param {string[]} tokens Original PHP token values.
 * @param {PhpArgumentSpan} argument Callback expression span.
 * @param {string} namespace Lexical PHP namespace at the expression.
 * @returns {string|null} Fully qualified callback symbol, or null if not exact.
 */
function namespaceCallbackName(tokens,argument,namespace) {
    const span=stripOuterParentheses(tokens,argument);
    if (span.end-span.start!==3 || tokens[span.start]!=='__NAMESPACE__' || tokens[span.start+1]!=='.') return null;
    const suffix=literalStringValue(tokens[span.start+2]);
    if (!suffix || !suffix.startsWith('\\')) return null;
    const name=(namespace+suffix).replace(/^\\/,'');
    return /^\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*(?:::[A-Za-z_][A-Za-z0-9_]*)?$/.test(name)
        ? name.replace(/^\\/,'') : null;
}

/** Decode one plain quoted PHP string, rejecting interpolation and uncertain escapes.
 * @param {string} token Exact token spelling.
 * @returns {string|null} Literal string contents, or null for unsupported forms.
 */
function literalStringValue(token) {
    if (typeof token!=='string' || token.length<2 || !['\'', '"'].includes(token[0]) || token.at(-1)!==token[0]) return null;
    const quote=token[0],source=token.slice(1,-1);
    if (quote==='"' && source.includes('$')) return null;
    let value='';
    for (let index=0;index<source.length;index++) {
        if (source[index]!=='\\') { value+=source[index];continue; }
        const next=source[++index];
        if (next==='\\' || next===quote) value+=next;
        else if (quote==="'" && next!==undefined) value+='\\'+next;
        else return null;
    }
    return value;
}

/** Find repository declarations that could satisfy a literal callback under PHP's case-insensitive callable names.
 * @param {string} name Literal function or class-method callback name.
 * @param {Map<string,Set<string>>} symbolIndex Complete immutable application PHP symbol index.
 * @returns {string[]} Matching indexed symbols, including conservative unqualified basename matches.
 */
function matchingRepositorySymbols(name,symbolIndex) {
    const wanted=name.toLowerCase(),unqualified=!name.includes('\\') && !name.includes('::');
    const matches=[];
    for (const [symbol,paths] of symbolIndex) {
        if (!(paths instanceof Set) || paths.size===0) continue;
        const normalized=String(symbol).replace(/^\\/,'').toLowerCase();
        if (normalized===wanted || unqualified && normalized.split('\\').at(-1)===wanted) matches.push(String(symbol));
    }
    return matches.sort();
}

/** Classify a literal callback only when no immutable application declaration can resolve it.
 * @param {string[]} tokens Original token values.
 * @param {PhpArgumentSpan} argument Callback expression span.
 * @param {Map<string,Set<string>>} symbolIndex Complete immutable application PHP symbol index.
 * @param {string} [namespace=''] Proven lexical PHP namespace for the namespace constant.
 * @returns {{state:'safe'|'unknown'|'repository',detail?:string,name?:string}} Conservative callback origin classification.
 */
function classifyLiteralCallback(tokens,argument,symbolIndex,namespace='') {
    const span=stripOuterParentheses(tokens,argument);
    const name=span.end-span.start===1?literalCallableName(tokens[span.start])
        :namespaceCallbackName(tokens,span,namespace);
    if (name) {
        if (!(symbolIndex instanceof Map)) return {state:'unknown',detail:'immutable PHP symbol index is unavailable'};
        const matches=matchingRepositorySymbols(name,symbolIndex);
        if (matches.length===1 && matches[0].toLowerCase()===name.toLowerCase()) {
            return {state:'repository',detail:'literal callback resolves to repository symbol '+matches[0],name:matches[0]};
        }
        if (matches.length) return {state:'unknown',detail:'literal callback has a possible or ambiguous repository declaration'};
        if (!name.includes('\\') && !name.includes('::') && TRUSTED_GLOBAL_CALLBACKS.has(name.toLowerCase())) {
            return {state:'safe',detail:'literal callback is an allowlisted global PHP builtin',name};
        }
        return {state:'unknown',detail:'unindexed literal callback is not an allowlisted global PHP builtin'};
    }
    if (tokens[span.start]==='[' && matchingDelimiter(tokens,span.start)===span.end-1) {
        const close=span.end-1;
        const comma=span.start+2;
        if (comma<close && tokens[comma]===',' && comma+2===close) {
            const className=literalCallableName(tokens[span.start+1]);
            const methodName=literalCallableName(tokens[comma+1]);
            if (className && methodName) {
                const target=className+'::'+methodName;
                if (!(symbolIndex instanceof Map)) return {state:'unknown',detail:'immutable PHP symbol index is unavailable'};
                const matches=matchingRepositorySymbols(target,symbolIndex);
                if (matches.length===1 && matches[0].toLowerCase()===target.toLowerCase()) {
                    return {state:'repository',detail:'literal callback resolves to repository symbol '+matches[0],name:matches[0]};
                }
                if (matches.length) return {state:'unknown',detail:'literal callback has a possible or ambiguous repository declaration'};
            }
        }
        const receiverStart=span.start+1,methodIndex=span.start+4;
        if (comma+2<close && tokens[receiverStart]==='$'
            && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[receiverStart+1]??'')
            && tokens[span.start+3]===',' && methodIndex===close-1) {
            const method=literalCallableName(tokens[methodIndex]);
            if (method && /^[A-Za-z_][A-Za-z0-9_]*$/.test(method)) {
                return {state:'instance-method',detail:'literal method callback on a local variable requires typed receiver resolution',
                    name:method,receiver:tokens[receiverStart+1],index:methodIndex};
            }
        }
    }
    return {state:'unknown',detail:'callback origin is not an exact inline closure, null, or indexed literal name'};
}

/** Read callback spans from a literal preg_replace_callback_array map.
 * @param {string[]} tokens Original token values.
 * @param {PhpArgumentSpan} argument First API argument.
 * @returns {PhpArgumentSpan[]|null} Callback values, or null for any nonliteral/ambiguous map.
 */
function callbackMapValues(tokens,argument) {
    const span=stripOuterParentheses(tokens,argument);
    const open=span.start;
    if (tokens[open]!=='[' || matchingDelimiter(tokens,open)!==span.end-1) return null;
    const values=[];
    let start=open+1,paren=0,bracket=0,brace=0;
    for (let index=open+1;index<span.end-1;index++) {
        const value=tokens[index];
        if (value==='(') paren++;
        else if (value===')') paren--;
        else if (value==='[') bracket++;
        else if (value===']') bracket--;
        else if (value==='{') brace++;
        else if (value==='}') brace--;
        else if (value===',' && paren===0 && bracket===0 && brace===0) {
            const pair=tokens.slice(start,index);
            const arrow=pair.indexOf('=>');
            if (arrow<0 || arrow===pair.length-1) return null;
            values.push({start:start+arrow+1,end:index});start=index+1;
        }
    }
    if (start<span.end-1) {
        const pair=tokens.slice(start,span.end-1),arrow=pair.indexOf('=>');
        if (arrow<0 || arrow===pair.length-1) return null;
        values.push({start:start+arrow+1,end:span.end-1});
    }
    return values;
}

/** Prove an inline literal callback map with a confined foreach value and an existence guard.
 * @param {string[]} values Complete PHP token values.
 * @param {PhpDispatchToken[]} tokens Original PHP token ranges.
 * @param {number} loop First token of the foreach statement.
 * @param {PhpDispatchScope} scope Containing reachable declaration or load scope.
 * @param {string} namespace Lexical PHP namespace of the literal callbacks.
 * @param {function(number,string):boolean} isBuiltinName Whether the existence guard resolves to the PHP builtin.
 * @returns {{call:number,guard:number,names:Array<{name:string,index:number}>}|null} One invocation, its observer and every literal callback name.
 */
function finiteForeachCallbacks(values,tokens,loop,scope,namespace,isBuiltinName) {
    if (!scope) return null;
    const open=loop+2;
    const close=matchingDelimiter(values,open);
    if (close<0 || !namespace || values[close+1]!=='as' || values[close+2]!=='$'
        || !/^[A-Za-z_]\w*$/.test(values[close+3] ?? '') || values[close+4]!=='=>'
        || values[close+5]!=='$' || !/^[A-Za-z_]\w*$/.test(values[close+6] ?? '')
        || values[close+7]!==')' || values[close+8]!=='{') return null;
    const binding=close+5,name=values[binding+1];
    if (values[close+3]===name) return null;
    const guard=close+9;
    const guardPrefix=['if','(','!','function_exists','(','$',name,')',')','{'];
    if (!guardPrefix.every((token,index)=>values[guard+index]===token)
        || !isBuiltinName(guard+3,'function_exists')
        || values.some((value,index)=>value.toLowerCase()==='function_exists'
            && (values[index-1]==='as' || values[index+1]!=='('))) return null;
    const guardEnd=matchingDelimiter(values,guard+9);
    const loopEnd=matchingDelimiter(values,close+8);
    if (guardEnd<0 || loopEnd<=guardEnd || values[guardEnd-2]!=='continue' || values[guardEnd-1]!==';'
        || ![';','{','}'].includes(values[guardEnd-3])) return null;
    const map=callbackMapValues(values,{start:open,end:close+1});
    if (!map?.length) return null;
    const names=[];
    let fieldStart=open+1;
    for (const span of map) {
        const key=literalStringValue(values[fieldStart]);
        const target=namespaceCallbackName(values,span,namespace);
        if (key===null || span.start!==fieldStart+2 || values[fieldStart+1]!=='=>'
            || !target || target.includes('::')) return null;
        names.push({name:target.toLowerCase(),index:span.start});
        fieldStart=span.end+1;
    }
    let scopeStart=loop;
    while (scopeStart>0 && tokens[scopeStart-1].start>=scope.start) scopeStart--;
    let call=-1;
    for (let index=scopeStart;index<tokens.length && tokens[index].start<scope.end;index++) {
        if (['eval','extract','require','require_once','include','include_once','goto']
            .some(keyword=>values[index].toLowerCase()===keyword) || values[index].includes('$'+name)) return null;
        if (values[index]!=='$') continue;
        if (['$','{'].includes(values[index+1])) return null;
        if (values[index+1]!==name || index===binding || index===guard+5) continue;
        if (call>=0 || index<=guardEnd || index>=loopEnd
            || values[index+2]!=='(' || values[index+3]!==')') return null;
        call=index;
    }
    return call>=0 ? {call,guard:guard+3,names} : null;
}

/** Prove the names observed by a function_exists argument with one local literal binding.
 * @param {string[]} values Complete PHP token values.
 * @param {PhpDispatchToken[]} tokens Original PHP token ranges.
 * @param {number} observer Index of the native function_exists call name.
 * @param {PhpDispatchScope} scope Containing reachable scope.
 * @param {string} namespace Lexical PHP namespace.
 * @returns {string[]|null} Closed name set or null for unknown local values or escapes.
 */
function finiteLocalFunctionObserver(values,tokens,observer,scope,namespace) {
    const name=values[observer+3];
    if (!scope || values[observer+2]!=='$' || !/^[A-Za-z_]\w*$/.test(name ?? '')
        || values[observer+4]!==')') return null;
    let start=observer;
    while (start>0 && tokens[start-1].start>=scope.start) start--;
    let binding=-1;
    for (let index=start;index<tokens.length && tokens[index].start<scope.end;index++) {
        const value=values[index];
        if (['eval','extract','require','require_once','include','include_once','goto']
            .includes(value.toLowerCase()) || value.includes('$'+name)) return null;
        if (value!=='$') continue;
        if (['$','{'].includes(values[index+1])) return null;
        if (values[index+1]!==name || index===observer+2) continue;
        if (values[index+2]==='===' && literalStringValue(values[index+3])==='') continue;
        if (index>=observer || binding>=0 || values[index+2]!=='=') return null;
        binding=index;
    }
    if (binding<0) return null;
    const expression=binding+3;
    const end=values.indexOf(';',expression);
    if (end<0 || end>=observer) return null;
    const literal=end===expression+1 ? literalCallableName(values[expression])
        : namespaceCallbackName(values,{start:expression,end},namespace);
    if (literal && !literal.includes('::')) return [literal.toLowerCase()];
    return literalMatchFunctionNames(values,expression,end);
}

/** Read exhaustive literal function names from one PHP match expression.
 * @param {string[]} values Complete PHP token values.
 * @param {number} start First token of the complete expression.
 * @param {number} end Token after the complete expression.
 * @returns {string[]|null} Supported names, with an empty string denoting no matching function.
 */
function literalMatchFunctionNames(values,start,end) {
    if (values[start]!=='match' || values[start+1]!=='(') return null;
    const subjectEnd=matchingDelimiter(values,start+1);
    if (subjectEnd<0 || values[subjectEnd+1]!=='{' || matchingDelimiter(values,subjectEnd+1)!==end-1) return null;
    const names=[];
    for (let index=subjectEnd+2;index<end-1;index+=4) {
        const value=literalStringValue(values[index+2]);
        if (index+3>=end-1 || values[index+1]!=='=>' || values[index+3]!==','
            || (values[index]!=='default' && literalStringValue(values[index])===null)
            || value===null) return null;
        const name=literalCallableName(values[index+2]);
        if (value!=='' && (!name || name.includes('::'))) return null;
        if (name) names.push(name.toLowerCase());
    }
    return names.length ? [...new Set(names)] : null;
}

/** Recognized PHP native functions whose positional arguments can dispatch callbacks.
 * Type: readonly Map<string,number|'last'|'last-two'>. Units: callback argument positions. Scope: reachable PHP call sites.
 * Consumers: validateReachablePhpDispatch. Rationale: constrain the proof to known callback-taking builtins.
 */
const CALLBACK_ARGUMENTS=new Map([
    ['call_user_func',0],['call_user_func_array',0],['array_map',0],['array_filter',1],['array_reduce',1],
    ['array_walk',1],['array_walk_recursive',1],['usort',1],['uasort',1],['uksort',1],
    ['preg_replace_callback',1],['register_shutdown_function',0],['set_error_handler',0],
    ['set_exception_handler',0],['spl_autoload_register',0],['register_tick_function',0],['ob_start',0],
    ['forward_static_call',0],['forward_static_call_array',0],['iterator_apply',1],
    ['array_udiff','last'],['array_udiff_assoc','last'],['array_diff_uassoc','last'],
    ['array_udiff_uassoc','last-two'],['array_uintersect','last'],['array_uintersect_assoc','last'],
    ['array_uintersect_uassoc','last-two'],['array_intersect_ukey','last'],['array_intersect_uassoc','last'],
    ['array_diff_ukey','last'],
]);
/** Builtin callbacks with a separately handled literal map argument.
 * Type: readonly Set<string>. Units: PHP builtin names. Scope: callback import aliases and dispatch calls.
 * Consumers: importedCallbackAliases and validateReachablePhpDispatch.
 * Rationale: keep special map-shaped callback inputs explicit.
 */
const CALLBACK_MAP_APIS=new Set(['preg_replace_callback_array']);
/** Native dispatch APIs that can change the class name binding.
 * Type: readonly Set<string>. Units: PHP builtin names. Scope: class resolution.
 * Consumers: importedCallbackAliases and validateReachablePhpDispatch.
 * Rationale: class aliases require a separate immutable ownership proof.
 */
const CLASS_RESOLUTION_APIS=new Set(['class_alias']);
/** Parse simple `use function` aliases for known callback APIs.
 * Type: function. Units: token indexes. Scope: one PHP file's namespace imports.
 * Consumers: validateReachablePhpDispatch.
 * Rationale: imported builtin callback names have the same indirect dispatch boundary as their global spelling.
 * @param {string[]} tokens Original PHP token values.
 * @returns {Map<string,string>} Lowercase alias to canonical native callback API name.
 */
function importedCallbackAliases(tokens) {
    const aliases=new Map();
    const known=new Set([...CALLBACK_ARGUMENTS.keys(),...CALLBACK_MAP_APIS,...CLASS_RESOLUTION_APIS]);
    for (let index=0;index<tokens.length-2;index++) {
        if (tokens[index]!=='use' || tokens[index+1]!=='function') continue;
        let cursor=index+2,name='';
        if (tokens[cursor]==='\\') { name='\\';cursor++; }
        while (/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[cursor]??'')) {
            name+=tokens[cursor++];
            if (tokens[cursor]!=='\\' || !/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[cursor+1]??'')) break;
            name+='\\';cursor++;
        }
        if (!name) continue;
        const unqualified=name.replace(/^\\/,'');
        if (unqualified.includes('\\')) continue;
        const canonical=unqualified.toLowerCase();
        if (!known.has(canonical)) continue;
        let alias=unqualified;
        if (tokens[cursor]==='as' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[cursor+1]??'')) alias=tokens[cursor+1];
        else if (tokens[cursor]==='{') continue;
        aliases.set(alias.toLowerCase(),canonical);
    }
    return aliases;
}

/** Resolve simple imports of global Reflection classes to their local aliases.
 * Type: function. Units: token indexes. Scope: one PHP file's class imports.
 * Consumers: validateReachablePhpDispatch.
 * Rationale: aliases cannot hide reflection-based callable resolution.
 * @param {string[]} tokens Original PHP token values.
 * @returns {Set<string>} Lowercase names for imported global Reflection classes.
 */
function importedReflectionAliases(tokens) {
    const aliases=new Set();
    for (let index=0;index<tokens.length-2;index++) {
        if (tokens[index]!=='use' || tokens[index+1]==='function') continue;
        let cursor=index+1,name='';
        if (tokens[cursor]==='\\') { name='\\';cursor++; }
        while (/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[cursor]??'')) {
            name+=tokens[cursor++];
            if (tokens[cursor]!=='\\' || !/^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[cursor+1]??'')) break;
            name+='\\';cursor++;
        }
        const globalName=name.replace(/^\\/,'');
        if (!/^Reflection(?:Function|Method|Class|Object|Property|Parameter|Extension|Generator|Fiber|Reference|ZendExtension|Attribute|Enum|IntersectionType|NamedType|UnionType)$/i.test(globalName)) continue;
        const alias=tokens[cursor]==='as' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[cursor+1]??'')
            ? tokens[cursor+1] : globalName;
        aliases.add(alias.toLowerCase());
    }
    return aliases;
}
/** Builtins for which PHP permits an omitted/explicit null callback as their default behavior.
 * Type: readonly Set<string>. Units: PHP builtin names. Scope: callback argument classification.
 * Consumers: validateReachablePhpDispatch. Rationale: retain documented native no-callback behavior.
 */
const NULLABLE_CALLBACKS=new Set(['array_map','array_filter','set_error_handler','set_exception_handler',
    'spl_autoload_register','ob_start']);
/** Control statements whose closing parenthesis does not represent a callable value.
 * Type: readonly Set<string>. Units: PHP control keywords. Scope: computed-call token checks.
 * Consumers: validateReachablePhpDispatch.
 * Rationale: preserve normal control syntax when checking adjacent parentheses.
 */
const CONTROL_PARENTHESIS=new Set(['if','elseif','while','for','foreach','switch','catch','declare']);
/** PHP cast type spellings which produce a harmless `)(` token adjacency.
 * Type: readonly Set<string>. Units: PHP cast keywords. Scope: computed-call token checks.
 * Consumers: validateReachablePhpDispatch. Rationale: distinguish casts from returned-callable invocation.
 */
const PHP_CAST_TYPES=new Set(['array','bool','boolean','double','float','int','integer','object','real','string','unset']);

/** Record one bounded unresolved dispatch finding with the original token index.
 * @param {PhpDispatchFinding[]} findings Accumulated source findings.
 * @param {string} reason Fixed bounded reason text.
 * @param {number} index Original token index.
 * @returns {void} Appends until the documented finding cap, then adds one truncation finding.
 */
function addFinding(findings,reason,index) {
    if (findings.length<MAX_DISPATCH_FINDINGS) findings.push({reason,index});
    else if (!findings.some(finding=>finding.reason==='additional indirect-dispatch findings omitted')) {
        findings.push({reason:'additional indirect-dispatch findings omitted',index});
    }
}

/** Validate reachable indirect dispatch using exact PHP tokens and immutable symbol ownership.
 * @param {string} source Complete immutable PHP source bytes.
 * @param {string} path Canonical repository-relative source path for diagnostics.
 * @param {PhpDispatchScope[]} scopes Top-level and reachable declaration byte ranges.
 * @param {PhpDispatchToken[]} tokens Exact offset-preserving tokens from `phpCapacityTokens(source)`.
 * @param {Map<string,Set<string>>} symbolIndex Complete immutable application PHP declaration index.
 * @returns {{unresolved:PhpDispatchFinding[],targets:PhpDispatchTarget[],evidence:Array<{name:string,index:number,reason:string}>,provenVariableCalls:Set<number>,provenFunctionObservers:Map<number,string[]>}} Bounded findings, exact callbacks, and known function observers.
 */
export function validateReachablePhpDispatch(source,path,scopes,tokens,symbolIndex) {
    const findings=[];
    const targets=[],evidence=[];
    const provenVariableCalls=new Set();
    const provenFunctionObservers=new Map();
    const values=tokenValues(tokens);
    if (typeof source!=='string' || typeof path!=='string' || !Array.isArray(scopes)
        || !Array.isArray(tokens) || values.length!==tokens.length
        || !tokens.every((token,index)=>token && Number.isSafeInteger(token.start) && Number.isSafeInteger(token.end)
            && token.start>=0 && token.end>token.start && source.slice(token.start,token.end)===token.value
            && (index===0 || token.start>=tokens[index-1].end))
        || !scopes.every(scope=>scope && Number.isSafeInteger(scope.start) && Number.isSafeInteger(scope.end)
            && typeof scope.symbol==='string' && scope.start>=0 && scope.end>=scope.start
            && scope.end<=source.length)) {
        return {unresolved:[{reason:'exact bounded PHP tokens or reachable scopes are unavailable',index:0}],
            targets,evidence,provenVariableCalls,provenFunctionObservers};
    }
    const sortedScopes=[...scopes].sort((left,right)=>left.start-right.start || right.end-left.end);
    const scopeRanges=[];
    for (const scope of sortedScopes) {
        const last=scopeRanges.at(-1);
        if (last && scope.start<=last.end) last.end=Math.max(last.end,scope.end);
        else scopeRanges.push({start:scope.start,end:scope.end});
    }
    const inScope=index=>{
        const offset=tokens[index].start;
        let low=0,high=scopeRanges.length;
        while (low<high) {
            const middle=(low+high)>>1;
            if (scopeRanges[middle].start<=offset) low=middle+1;else high=middle;
        }
        const range=scopeRanges[low-1];
        return Boolean(range && tokens[index].end<=range.end);
    };
    const scopeFor=index=>sortedScopes.find(scope=>scope.start<=tokens[index].start && tokens[index].end<=scope.end);
    const callbackAliases=importedCallbackAliases(values);
    const reflectionAliases=importedReflectionAliases(values);
    const symbolNames=new Set(symbolIndex instanceof Map
        ? [...symbolIndex.keys()].map(symbol=>String(symbol).replace(/^\\/,'').toLowerCase()) : []);
    const semicolonNamespaces=[],blockNamespaces=[];
    for (let cursor=0;cursor<values.length;cursor++) {
        if (values[cursor]!=='namespace' || values[cursor-1]==='$' || values[cursor+1]==='\\') continue;
        let end=cursor+1,name='';
        while (/^[A-Za-z_][A-Za-z0-9_]*$/.test(values[end]??'')) {
            name+=values[end++];
            if (values[end]!=='\\' || !/^[A-Za-z_][A-Za-z0-9_]*$/.test(values[end+1]??'')) break;
            name+='\\';end++;
        }
        if (values[end]===';') semicolonNamespaces.push({start:end+1,name});
        else if (values[end]==='{') {
            const close=matchingDelimiter(values,end);
            if (close<0) addFinding(findings,'PHP namespace block is not structurally bounded',cursor);
            else { blockNamespaces.push({start:end+1,end:close,name});cursor=close; }
        }
    }
    const namespaceAt=index=>{
        const block=blockNamespaces.find(range=>range.start<=index && index<range.end);
        if (block) return block.name;
        let namespace='';
        for (const range of semicolonNamespaces) {
            if (range.start>index) break;
            namespace=range.name;
        }
        return namespace;
    };
    const repositoryBindingAt=(index,name)=>{
        if (!(symbolIndex instanceof Map)) return false;
        const scope=scopeFor(index),symbol=String(scope?.symbol??'');
        const namespace=symbol==='<top-level>'?namespaceAt(index):symbol.split('::')[0].split('\\').slice(0,-1).join('\\');
        const local=namespace?namespace+'\\'+name:name;
        return symbolNames.has(local.replace(/^\\/,'').toLowerCase()) || symbolNames.has(name.toLowerCase());
    };
    const isBuiltinName=(index,name)=>{
        const previous=values[index-1]??'';
        if (previous==='->' || previous==='?->' || previous==='::' || previous==='function') return false;
        if (previous==='\\' && /^[A-Za-z_][A-Za-z0-9_]*$/.test(values[index-2]??'')) return false;
        if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(previous) && values[index-2]==='\\') return false;
        if (values[index].toLowerCase()!==name) return false;
        if (repositoryBindingAt(index,name)) return false;
        return true;
    };
    const reportCallback=(api,args,argumentIndex,index)=>{
        const nullable=NULLABLE_CALLBACKS.has(api);
        const spans=api==='preg_replace_callback_array'
            ? callbackMapValues(values,args[0]??{start:0,end:0})
            : argumentIndex==='last' ? [args.at(-1)].filter(Boolean)
                : argumentIndex==='last-two' ? args.slice(-2)
                    : args[argumentIndex] ? [args[argumentIndex]] : [];
        if (!spans) {
            addFinding(findings,'native callback argument container is not a literal pattern-to-callable map',index);return;
        }
        if (!spans.length) {
            if (!nullable) addFinding(findings,'native callback argument is missing',index);
            return;
        }
        for (const span of spans) {
            if (isInlinePhpCallable(values,span)) continue;
            const stripped=stripOuterParentheses(values,span);
            if (nullable && stripped.end-stripped.start===1 && values[stripped.start]==='null') continue;
            const classified=classifyLiteralCallback(values,span,symbolIndex,namespaceAt(span.start));
            if (classified.state==='safe') {
                if (evidence.length<MAX_DISPATCH_FINDINGS) evidence.push({name:classified.name ?? api,index:span.start,reason:classified.detail});
                else addFinding(findings,'safe callback evidence exceeds its bound',span.start);
                continue;
            }
            if (classified.state==='repository') {
                const owners=symbolIndex.get(classified.name);
                const kind=classified.name.includes('::')?'method':'function';
                if (owners instanceof Set && owners.size===1) {
                    if (targets.length<MAX_DISPATCH_FINDINGS) {
                        targets.push({name:classified.name,kind,index:span.start,paths:[...owners]});continue;
                    }
                    addFinding(findings,'literal callback targets exceed their bound',span.start);continue;
                }
            }
            if (classified.state==='instance-method') {
                if (targets.length<MAX_DISPATCH_FINDINGS) {
                    targets.push({name:classified.name,kind:'instance-method',receiver:classified.receiver,
                        index:classified.index,paths:[]});continue;
                }
                addFinding(findings,'literal callback targets exceed their bound',classified.index);continue;
            }
            addFinding(findings,classified.detail ?? 'native callback origin is unresolved',span.start);
        }
    };
    for (let index=0;index<values.length;index++) {
        if (!inScope(index)) continue;
        const value=values[index],next=values[index+1]??'';
        if (value==='foreach' && next==='(' && values[index+2]==='[' && symbolIndex instanceof Map) {
            const loop=finiteForeachCallbacks(values,tokens,index,scopeFor(index),namespaceAt(index),isBuiltinName);
            if (loop) {
                const resolved=loop.names.filter(item=>symbolIndex.has(item.name));
                if (targets.length+resolved.length<=MAX_DISPATCH_FINDINGS && evidence.length<MAX_DISPATCH_FINDINGS
                    && resolved.every(item=>symbolIndex.get(item.name).size===1)) {
                    for (const item of resolved) targets.push({...item,kind:'function',paths:[...symbolIndex.get(item.name)]});
                    provenVariableCalls.add(loop.call);
                    provenFunctionObservers.set(loop.guard,loop.names.map(item=>item.name));
                    evidence.push({name:'guarded foreach callback',index:loop.call,
                        reason:'callback values are confined to the literal namespaced map and tested with function_exists'});
                }
            }
        }
        if ((value.startsWith('"') || value.startsWith('<<<')) && hasExecutableInterpolation(value)) {
            addFinding(findings,'executable PHP string interpolation contains unproved callable syntax',index);
        }
        if (value.toLowerCase()==='eval' && next==='(') addFinding(findings,'eval execution is reachable',index);
        if ((/^Reflection(?:Function|Method|Class|Object|Property|Parameter|Extension|Generator|Fiber|Reference|ZendExtension|Attribute|Enum|IntersectionType|NamedType|UnionType)/i.test(value)
            || reflectionAliases.has(value.toLowerCase()))
            && (next==='(' || next==='::' || values[index-1]==='new')) {
            addFinding(findings,'reflection-based dispatch or symbol resolution is reachable',index);
        }
        if (/^(?:invoke|invokeArgs|newInstance|newInstanceArgs)$/i.test(value)
            && ['->','?->','::'].includes(values[index-1]) && next==='(') {
            addFinding(findings,'reflection invocation or dynamic construction is reachable',index);
        }
        if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(value) && next==='(') {
            const api=value.toLowerCase();
            if (api==='function_exists' && values[index+2]==='$' && !provenFunctionObservers.has(index)
                && isBuiltinName(index,api) && !values.some((token,position)=>token.toLowerCase()===api
                    && (values[position-1]==='as' || values[position+1]!=='('))) {
                const names=finiteLocalFunctionObserver(values,tokens,index,scopeFor(index),namespaceAt(index));
                if (names) provenFunctionObservers.set(index,names);
            }
            const importedApi=callbackAliases.get(api);
            const callbackCandidate=CALLBACK_ARGUMENTS.has(api) || CALLBACK_MAP_APIS.has(api)
                || CLASS_RESOLUTION_APIS.has(api) || importedApi;
            const closureFromCallable=api==='fromcallable' && values[index-1]==='::'
                && values[index-2]?.toLowerCase()==='closure';
            const nativeApi=importedApi ?? (callbackCandidate && isBuiltinName(index,api)?api:null);
            if (nativeApi && CLASS_RESOLUTION_APIS.has(nativeApi)) {
                addFinding(findings,'class_alias changes repository class resolution',index);
            } else if (nativeApi && CALLBACK_MAP_APIS.has(nativeApi)) {
                const args=phpDispatchArguments(values,index+1);
                if (!args) addFinding(findings,'native callback arguments have unsupported nesting',index);
                else reportCallback(nativeApi,args,0,index);
            } else if (nativeApi && CALLBACK_ARGUMENTS.has(nativeApi)) {
                const args=phpDispatchArguments(values,index+1);
                if (!args) addFinding(findings,'native callback arguments have unsupported nesting',index);
                else reportCallback(nativeApi,args,CALLBACK_ARGUMENTS.get(nativeApi),index);
            } else if ((CALLBACK_ARGUMENTS.has(api) || CALLBACK_MAP_APIS.has(api) || CLASS_RESOLUTION_APIS.has(api))
                && !['->','?->','::','function'].includes(values[index-1]??'')
                && (isQualifiedNameAt(values,index) || repositoryBindingAt(index,api))) {
                addFinding(findings,'qualified callback-like function resolution is not proven native',index);
            } else if (closureFromCallable) {
                const args=phpDispatchArguments(values,index+1);
                if (!args) addFinding(findings,'Closure::fromCallable arguments have unsupported nesting',index);
                else reportCallback('closure_from_callable',args,0,index);
            }
        }
        if ((value===')' || value===']') && next==='(') {
            const open=value===')'?findOpenForClose(values,index,'(',')')
                :findOpenForClose(values,index,'[',']');
            const introducer=open<0?'':values[open-1]??'';
            if (value===')' && CONTROL_PARENTHESIS.has(introducer)) continue;
            if (value===')' && open>=0
                && isInlinePhpCallable(values,{start:open+1,end:index})) continue;
            if (value===')' && open>=0
                && PHP_CAST_TYPES.has(values.slice(open+1,index).join('').toLowerCase())) continue;
            if (inScope(index)) addFinding(findings,'computed callable invocation origin is unresolved',index);
        }
    }
    return {unresolved:findings,targets,evidence,provenVariableCalls,provenFunctionObservers};
}

/** Determine whether a call name carries a namespace prefix rather than a global builtin spelling.
 * @param {string[]} tokens Original PHP token values.
 * @param {number} index Function name token index.
 * @returns {boolean} True for an explicitly qualified function call.
 */
function isQualifiedNameAt(tokens,index) {
    return tokens[index-1]==='\\'
        || /^[A-Za-z_][A-Za-z0-9_]*$/.test(tokens[index-1]??'') && tokens[index-2]==='\\';
}

/** Find a matching opening delimiter for one tokenized closing delimiter.
 * @param {string[]} tokens Token values from the immutable PHP lexer.
 * @param {number} closeIndex Closing delimiter index.
 * @param {string} openToken Opening delimiter spelling.
 * @param {string} closeToken Closing delimiter spelling.
 * @returns {number} Matching open index, or -1 when no bounded match exists.
 */
function findOpenForClose(tokens,closeIndex,openToken,closeToken) {
    let depth=0;
    for (let index=closeIndex;index>=0;index--) {
        if (tokens[index]===closeToken) depth++;
        else if (tokens[index]===openToken && --depth===0) return index;
    }
    return -1;
}

/** Find a matching PHP interpolation brace without interpreting its contents.
 * @param {string} text Complete opaque PHP string token.
 * @param {number} openIndex Opening brace offset within the token.
 * @returns {number} Closing brace offset, or -1 when interpolation is not bounded.
 */
function interpolationBraceEnd(text,openIndex) {
    let depth=0,quote='';
    for (let index=openIndex;index<text.length;index++) {
        const character=text[index];
        if (quote) {
            if (character==='\\') { index++;continue; }
            if (character===quote) quote='';
            continue;
        }
        if (character==='\\') { index++;continue; }
        if (character==='\'' || character==='"') { quote=character;continue; }
        if (character==='{') depth++;
        else if (character==='}' && --depth===0) return index;
    }
    return -1;
}

/** Detect call-like syntax in an already isolated interpolated PHP expression.
 * @param {string} expression Candidate PHP interpolation expression bytes.
 * @returns {boolean} True for function, variable, method, or computed invocation syntax.
 */
function interpolationHasCall(expression) {
    for (let index=0;index<expression.length;index++) {
        const character=expression[index];
        if (character==='\\') { index++;continue; }
        if (character==='\'' || character==='"') {
            const quote=character;
            for (index++;index<expression.length;index++) {
                if (expression[index]==='\\') { index++;continue; }
                if (expression[index]===quote) break;
            }
            continue;
        }
        if (expression.startsWith('/*',index)) {
            const end=expression.indexOf('*/',index+2);
            if (end<0) return true;
            index=end+1;continue;
        }
        if (expression.startsWith('//',index) || character==='#') {
            const end=expression.indexOf('\n',index+1);
            if (end<0) break;
            index=end;continue;
        }
        if (character==='`') return true;
        if (character===')' || character===']' || character==='}') {
            let next=index+1;
            while (/\s/.test(expression[next]??'')) next++;
            if (expression[next]==='(') return true;
        }
        if (character==='$') {
            let end=index+1;
            if (expression[end]==='{') return true;
            if (expression[end]==='$') end++;
            while (/[A-Za-z0-9_]/.test(expression[end]??'')) end++;
            let next=end;
            while (/\s/.test(expression[next]??'')) next++;
            if (expression[next]==='(') return true;
        }
        if (/[A-Za-z_]/.test(character)) {
            let end=index+1;
            while (/[A-Za-z0-9_\\]/.test(expression[end]??'')) end++;
            let next=end;
            while (/\s/.test(expression[next]??'')) next++;
            if (expression[next]==='(') return true;
            index=end-1;
        }
    }
    return false;
}

/** Check only executable interpolation regions inside one opaque double-quoted or heredoc token.
 * @param {string} token Exact lexer token text.
 * @returns {boolean} True when an interpolation contains call syntax or cannot be bounded.
 */
function hasExecutableInterpolation(token) {
    let content='';
    if (token.startsWith('"') && token.endsWith('"')) content=token.slice(1,-1);
    else if (token.startsWith('<<<')) {
        const headerEnd=token.indexOf('\n');
        const header=headerEnd<0?'':token.slice(0,headerEnd);
        const opener=/^<<<\s*(?:(['"])([A-Za-z_][A-Za-z0-9_]*)\1|([A-Za-z_][A-Za-z0-9_]*))/.exec(header);
        if (!opener || opener[1]==="'") return false;
        const marker=opener[2]??opener[3];
        const closing=new RegExp(`(?:^|\\r?\\n)[\\t ]*${marker}(?=[;,)]|[\\t ]*$)`,'m')
            .exec(token.slice(headerEnd+1));
        if (!closing) return true;
        content=token.slice(headerEnd+1,headerEnd+1+closing.index);
    } else return false;

    for (let index=0;index<content.length;index++) {
        if (content[index]==='\\') { index++;continue; }
        let open=-1;
        if (content[index]==='{' && content[index+1]==='$') open=index;
        else if (content[index]==='$' && content[index+1]==='{') open=index+1;
        if (open>=0) {
            const close=interpolationBraceEnd(content,open);
            if (close<0 || interpolationHasCall(content.slice(open+1,close))) return true;
            index=close;continue;
        }
        if (content[index]==='$' && /[A-Za-z_]/.test(content[index+1]??'')) {
            let cursor=index+1;
            while (/[A-Za-z0-9_]/.test(content[cursor]??'')) cursor++;
            while (content[cursor]==='[') {
                let depth=1,quote='';
                const bracketStart=cursor;
                for (cursor++;cursor<content.length;cursor++) {
                    const character=content[cursor];
                    if (quote) {
                        if (character==='\\') { cursor++;continue; }
                        if (character===quote) quote='';
                        continue;
                    }
                    if (character==='\\') { cursor++;continue; }
                    if (character==='\'' || character==='"') { quote=character;continue; }
                    if (character==='[') depth++;
                    else if (character===']' && --depth===0) break;
                }
                if (cursor>=content.length) return true;
                if (interpolationHasCall(content.slice(bracketStart+1,cursor))) return true;
                cursor++;
            }
            index=cursor-1;
        }
    }
    return false;
}
