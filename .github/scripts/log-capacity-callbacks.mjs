/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-callbacks.mjs
 * Module Type: Protected Capacity Dependency Policy
 * Purpose: Prove finite callback origins in the selected PHP workload.
 * Responsibilities:
 *   - Verify executable accesses to the optional SQL observation hook
 *   - Prove that the schema inspection test override remains null
 *   - Preserve conservative qualification for new writes, aliases and escapes
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/** Complete ownership of immutable PHP token ranges.
 * @typedef {{tokenStart:number,tokenEnd:number,symbol:string,kind:string}} PhpScope
 */
/** One variable invocation delimited by the PHP symbol scanner.
 * @typedef {{name:string,tokenIndex:number}} PhpCallback
 */
/** Token ranges and ownership for a complete immutable PHP source file.
 * @typedef {{content:string,owned:{units:PhpScope[],supported:boolean}}} PhpEntry
 */
/** Visit the selected tokens in load effects and reachable callables.
 * @typedef {function(function(string,string[],number,?PhpScope):boolean,function(string,number,string[]):boolean):boolean} CallbackTokenVisitor
 */

/** Match one fixed token sequence without evaluating candidate PHP.
 * @param {string[]} tokens Complete PHP source token values.
 * @param {number} offset Index of the first token to compare.
 * @param {string[]} expected Exact token values in source order.
 * @returns {boolean} Whether the exact sequence is present at the offset.
 */
function matches(tokens,offset,expected) {
    return expected.every((value,index)=>tokens[offset+index]===value);
}

/** Verify every occurrence of a bound variable in its containing callable.
 * @param {string[]} tokens Complete PHP source token values.
 * @param {PhpScope} scope Bounds of the scope owning the local variable.
 * @param {string} variable Local variable name without its dollar sign.
 * @param {number} binding Index of the dollar sign of the proven assignment.
 * @param {function(number):boolean} allowed Check every other variable occurrence.
 * @returns {boolean} Whether the local binding has no other use or escape.
 */
function confinedVariable(tokens,scope,variable,binding,allowed) {
    for (let index=scope.tokenStart;index<scope.tokenEnd;index++) {
        if (['eval','extract','include','include_once','require','require_once'].includes(tokens[index])) return false;
        if (tokens[index]!=='$') continue;
        if (['{','$'].includes(tokens[index+1])) return false;
        if (tokens[index+1]===variable && index!==binding && !allowed(index)) return false;
    }
    return true;
}

/** Validate a closure literal which is the entire right-hand side of an assignment.
 * @param {string[]} tokens Complete PHP source token values.
 * @param {number} offset Index immediately after the assignment operator.
 * @returns {boolean} Whether the origin is a bounded static closure or null.
 */
function observerAssignment(tokens,offset) {
    if (matches(tokens,offset,['null',';'])) return true;
    if (!matches(tokens,offset,['static','function','('])) return false;
    let depth=0;
    for (let index=offset+3;index<tokens.length;index++) {
        if (tokens[index]==='{') depth++;
        if (tokens[index]==='}' && --depth===0) return tokens[index+1]===';';
        if (depth===0 && [';','=>','='].includes(tokens[index])) return false;
    }
    return false;
}

/** Prove both finite SQL observer origins and the local closure check.
 * @param {string} site Repository path containing the guarded observation.
 * @param {string[]} tokens Complete PHP source token values at the call site.
 * @param {PhpCallback} call Selected variable invocation.
 * @param {PhpScope} scope Callable containing the guard and invocation.
 * @param {CallbackTokenVisitor} visit Scan relevant executable tokens in the workload closure.
 * @returns {boolean} Whether the invocation can only call a lexically visible closure.
 */
function protectedSqlObserver(site,tokens,call,scope,visit) {
    const key='app_linking_passive_sql_observer';
    const literal=value=>value==="'"+key+"'" || value==='"'+key+'"';
    const start=call.tokenIndex-20;
    const assignment=['$','passiveSqlObserver','=','$','GLOBALS','[',tokens[start+6],']','??','null',';',
        'if','(','$','passiveSqlObserver','instanceof','\\','Closure',')','{'];
    if (scope.symbol!=='gallery\\core\\database_dispatch_telemetry_query_observation'
        || start<scope.tokenStart || !literal(tokens[start+6]) || !matches(tokens,start,assignment)
        || !confinedVariable(tokens,scope,'passiveSqlObserver',start,index=>
            index===start+13 || index===call.tokenIndex)) return false;
    return visit((path,values,index,unit)=>{
        const token=values[index];
        if (token==='$' && ['{','$'].includes(values[index+1])) return false;
        if (token.includes('$GLOBALS') || token.includes(key) && !literal(token) && token!==key) return false;
        if (token===key && values[index-1]==='$') return false;
        if (token==='extract' && !unit) return false;
        if (token==='GLOBALS' && values[index-1]==='$') {
            if (values[index+1]!=='[' || !/^(['"])[A-Za-z0-9_]+\1$/.test(values[index+2] ?? '')
                || values[index+3]!==']') return false;
            if (literal(values[index+2])) {
                if (path===site && index===start+4) return true;
                return values[index+4]==='=' && observerAssignment(values,index+5);
            }
        }
        return !literal(token) || matches(values,index-3,['$','GLOBALS','[']);
    },(token,index,values)=>['GLOBALS','extract'].includes(token)
        || token==='$' && ['{','$'].includes(values[index+1])
        || token.includes(key) || token.includes('$GLOBALS'));
}

/** Prove that the schema query holder starts null and has no executable writer.
 * @param {string} site Repository path containing the guarded query.
 * @param {string[]} tokens Complete PHP source token values at the call site.
 * @param {PhpCallback} call Selected variable invocation.
 * @param {PhpScope} scope Callable containing the query override guard.
 * @param {CallbackTokenVisitor} visit Scan relevant executable tokens in the workload closure.
 * @returns {boolean} Whether executable references preserve the null schema override.
 */
function absentSchemaOverride(site,tokens,call,scope,visit) {
    const holder='schema_inspection_query_executor_override';
    const body=['function','&',holder,'(',')',':','mixed','{','static','$','executor','=','null',';',
        'return','$','executor',';','}'];
    if (!scope.symbol.startsWith('gallery\\services\\schema_inspection_') || tokens[call.tokenIndex+1]!=='override') return false;
    let declarations=0;
    let observedCallSite=false;
    const valid=visit((path,values,index,unit)=>{
        const token=values[index].toLowerCase();
        if (token==='is_callable') {
            return !['function','as','&'].includes(values[index-1]) && values[index+1]==='(';
        }
        if (unit?.symbol==='gallery\\services\\'+holder && matches(values,index-2,body)) {
            declarations++;
            return true;
        }
        if (token!==holder || !unit || !matches(values,index-4,['$','override','=','&'])
            || !matches(values,index+1,['(',')',';'])) return false;
        if (path===site && index<call.tokenIndex && unit.symbol===scope.symbol) observedCallSite=true;
        return confinedVariable(values,unit,'override',index-4,position=>position>index
            && (matches(values,position-2,['is_callable','(','$','override',')']) || values[position+2]==='('));
    },token=>token.toLowerCase().includes(holder) || token.toLowerCase()==='is_callable');
    return valid && declarations===1 && observedCallSite;
}

/** Prove the optional test localization loader stays uninstalled.
 * @param {string} site Repository path containing the guarded lookup.
 * @param {PhpCallback} call Selected variable invocation.
 * @param {PhpScope} scope Callable containing the test-only lookup guard.
 * @param {CallbackTokenVisitor} visit Open only relevant executable tokens.
 * @returns {boolean} Whether the global alias has only its null initializer.
 */
function absentLocalizationOverride(site,call,scope,visit) {
    const name='contentLocalizationLoaderForTests';
    const literal=value=>value==="'"+name+"'" || value==='"'+name+'"';
    if (scope.symbol!=='gallery\\services\\content_translation_rows') return false;
    let initializers=0,bindings=0,guarded=false;
    const valid=visit((path,tokens,index,unit)=>{
        const token=tokens[index];
        if (token==='is_callable') {
            return !['function','as','&'].includes(tokens[index-1]) && tokens[index+1]==='(';
        }
        if (token==='$' && ['{','$'].includes(tokens[index+1])) return false;
        if (token==='extract' && !unit) return false;
        if (token==='GLOBALS' && tokens[index-1]==='$') {
            return matches(tokens,index+1,['[',tokens[index+2],']'])
                && /^(['"])[A-Za-z0-9_]+\1$/.test(tokens[index+2] ?? '') && !literal(tokens[index+2]);
        }
        if (token!==name) return !token.includes(name) && !token.includes('$GLOBALS');
        if (tokens[index-1]!=='$' || path!==site) return false;
        if (!unit && matches(tokens,index+1,['=','null',';'])) { initializers++;return true; }
        if (unit?.symbol!==scope.symbol) return false;
        if (matches(tokens,index-2,['global','$',name,';'])) { bindings++;return true; }
        if (matches(tokens,index-3,['is_callable','(','$',name,')'])) { guarded=true;return true; }
        return index-1===call.tokenIndex && tokens[index+1]==='(';
    },(token,index,values)=>['GLOBALS','extract','is_callable'].includes(token)
        || token==='$' && ['{','$'].includes(values[index+1])
        || token.includes(name) || token.includes('$GLOBALS'));
    return valid && initializers===1 && bindings===1 && guarded;
}

/** Build a lazy check of proven local callback origins for one owner and tree.
 * @param {Map<string,PhpEntry>} entries Complete source files in the callable and load closure.
 * @param {Map<string,Set<string>>} reachableByPath Qualified callable names reached per path.
 * @param {function(string):(?string[])} tokensFor Immutable PHP token reader.
 * @returns {function(string,PhpCallback,?PhpScope):(false|{evidence:string[]})} Proof for one call in the same workload closure.
 */
export function createCapacityCallbackProof(entries,reachableByPath,tokensFor) {
    const noSymbols=new Set();
    const cache=new Map();
    const tokenCache=new Map();
    const valuesFor=content=>{
        if (!tokenCache.has(content)) tokenCache.set(content,tokensFor(content));
        return tokenCache.get(content);
    };
    const visit=(check,select)=>{
        for (const [path,{content,owned}] of entries) {
            const tokens=valuesFor(content);
            if (!owned.supported || !tokens) return false;
            const reachable=reachableByPath.get(path) ?? noSymbols;
            for (let index=0;index<tokens.length;index++) {
                if (!select(tokens[index],index,tokens)) continue;
                const unit=owned.units.findLast(scope=>index>=scope.tokenStart && index<=scope.tokenEnd);
                if (unit && unit.kind!=='class' && !reachable.has(unit.symbol)) continue;
                if (!check(path,tokens,index,unit ?? null)) return false;
            }
        }
        return true;
    };
    return (path,call,scope)=>{
        if (!scope || !['passiveSqlObserver','override','contentLocalizationLoaderForTests'].includes(call.name)) return false;
        const key=path+'\0'+call.tokenIndex;
        if (cache.has(key)) return cache.get(key);
        const tokens=valuesFor(entries.get(path)?.content);
        if (!tokens) return false;
        const proof=call.name==='passiveSqlObserver'
            ? protectedSqlObserver(path,tokens,call,scope,visit) && {evidence:[
                'SQL observation hook receives null or statically visible closure literals in the executable closure',
            ]}
            : call.name==='override'
                ? absentSchemaOverride(path,tokens,call,scope,visit) && {evidence:[
                    'schema inspection override holder starts at null and executable references cannot write or escape',
                ]}
                : absentLocalizationOverride(path,call,scope,visit) && {evidence:[
                    'content localization test loader is initialized to null and lacks a reachable writer',
                ]};
        cache.set(key,proof);
        return proof;
    };
}
