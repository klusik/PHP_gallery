/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-parameter-inputs.mjs
 * Module Type: Protected Capacity Dependency Policy
 * Purpose: Prove finite origins of callable arguments in the selected PHP graph.
 * Responsibilities:
 *   - Bind PHP callback parameters to every statically reached invocation
 *   - Follow by-value forwarding across independently resolved caller scopes
 *   - Reject unknown or escaping callable arguments
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

import {isInlinePhpCallable,phpDispatchArguments} from './log-capacity-php-dispatch.mjs';

/** Source token with its exact range in the decoded PHP text.
 * @typedef {{value:string,start:number,end:number}} PhpToken
 */
/** Selected named PHP declaration.
 * @typedef {{symbol:string,kind:string,classSymbol?:string,tokenStart:number,tokenEnd:number,bodyTokenStart:number}} CallableUnit
 */
/** Exact immutable bound of one candidate PHP call argument.
 * @typedef {{start:number,end:number}} ArgumentRange
 */
/** Runtime reference discovered from a reachable call or load effect.
 * @typedef {{from:string,fromSymbol:string|null,to:string,toSymbol:string,line:number,kind:string,tokenIndex:number}} CallableEdge
 */

/** Bound the first call or signature parenthesis following a qualified symbol.
 * @param {string[]} tokens Complete PHP source token values.
 * @param {number} start First token of the identifier or declaration.
 * @returns {number} Index of the opening parenthesis, or -1 if ambiguous.
 */
function openingParenthesis(tokens,start) {
    let cursor=start;
    while (/^(?:[A-Za-z_][A-Za-z0-9_]*|\\|::|&)$/.test(tokens[cursor] ?? '')) cursor++;
    return tokens[cursor]==='(' ? cursor : -1;
}

/** Read the declared by-value callable parameters of an exact PHP function.
 * @param {string[]} tokens Complete PHP source token values.
 * @param {CallableUnit} unit Owning PHP function or method declaration.
 * @returns {Array<{name:string,position:number,nullable:boolean,defaultNull:boolean}>} Proven positional bindings.
 */
function callbackParameters(tokens,unit) {
    if (!['function','method','closure'].includes(unit.kind)) return [];
    const opening=openingParenthesis(tokens,unit.tokenStart);
    const argumentsList=opening<0 ? null : phpDispatchArguments(tokens,opening);
    const parameters=[];
    for (const [position,range] of (argumentsList ?? []).entries()) {
        const parameter=tokens.slice(range.start,range.end);
        const nullable=parameter[0]==='?';
        const offset=nullable ? 1 : 0;
        const name=parameter[offset+2];
        if (parameter[offset]!=='callable' || parameter[offset+1]!=='$'
            || !/^[A-Za-z_]\w*$/.test(name ?? '')) continue;
        const remainder=parameter.slice(offset+3).join(' ');
        const defaultNull=nullable && remainder==='= null';
        if (defaultNull || remainder==='') parameters.push({name,position,nullable,defaultNull});
    }
    return parameters;
}

/** Locate the terminator of one complete local assignment expression.
 * @param {string[]} tokens Complete PHP source token values.
 * @param {number} start First token of the assigned value.
 * @param {number} limit Exclusive end of the containing callable.
 * @returns {number} Semicolon index, or -1 when nesting is unbounded.
 */
function assignmentEnd(tokens,start,limit) {
    const delimiters={'(':')','[':']','{':'}'};
    const stack=[];
    for (let index=start;index<limit;index++) {
        const token=tokens[index];
        if (Object.hasOwn(delimiters,token)) stack.push(delimiters[token]);
        else if ([')',']','}'].includes(token)) {
            if (stack.pop()!==token) return -1;
        } else if (token===';' && stack.length===0) return index;
    }
    return -1;
}

/** Verify that a callable parameter remains local to its proved uses.
 * @param {string[]} values Complete immutable PHP token values.
 * @param {CallableUnit} unit PHP function or method owning the parameter.
 * @param {string} name Callback parameter variable name without its dollar sign.
 * @param {Set<number>} forwarded Exact by-value forwarding occurrences.
 * @param {number} [binding=-1] Exact local alias binding, or -1 for a parameter.
 * @returns {boolean} Whether all uses are observable guards, invocations or proven forwarding.
 */
function callbackUses(values,unit,name,forwarded,binding=-1) {
    let includeSeen=false;
    let deferredOrRepeated=false;
    for (let index=unit.bodyTokenStart+1;index<unit.tokenEnd;index++) {
        const value=values[index];
        const keyword=value.toLowerCase();
        if (['eval','extract','goto'].includes(keyword)) return false;
        if (['for','foreach','while','do','function','fn'].includes(keyword)) deferredOrRepeated=true;
        // An include shares the function's local variables. It can only be
        // after every observed use, outside repeatable or deferred execution.
        if (['require','require_once','include','include_once'].includes(keyword)) {
            if (deferredOrRepeated) return false;
            includeSeen=true;
        }
        if (value.includes('$'+name)) return false;
        if (value!=='$') continue;
        if (['$','{'].includes(values[index+1])) return false;
        if (values[index+1]!==name) continue;
        if (includeSeen) return false;
        if (index===binding) continue;
        if (index<binding) return false;
        if (forwarded.has(index)) continue;
        if (values[index+2]==='(') continue;
        if (values[index+2]==='=') {
            const start=index+3,end=assignmentEnd(values,start,unit.tokenEnd);
            if (end>start && isInlinePhpCallable(values,{start,end})) continue;
        }
        if (['!==','==='].includes(values[index+2]) && values[index+3]==='null') continue;
        if (['!==','==='].includes(values[index-1]) && values[index-2]==='null') continue;
        return false;
    }
    return true;
}

/** Find the one local alias which copies a candidate declared callback parameter.
 * @param {string[]} tokens Complete PHP source token values.
 * @param {CallableUnit} unit Exact owning PHP function declaration.
 * @param {string} name Variable used by the selected dynamic call.
 * @returns {{binding:number,source:string}|null} One direct by-value alias or an unresolved origin.
 */
function localParameterAlias(tokens,unit,name) {
    for (let index=unit.bodyTokenStart+1;index<unit.tokenEnd;index++) {
        if (tokens[index]!=='$' || tokens[index+1]!==name) continue;
        const source=tokens[index+4];
        return tokens[index+2]==='=' && tokens[index+3]==='$'
            && /^[A-Za-z_]\w*$/.test(source ?? '') && tokens[index+5]===';'
            ? {binding:index,source} : null;
    }
    return null;
}

/** Read ordinary positional call arguments without invoking PHP.
 * @param {string[]} tokens Complete PHP source token values of the caller.
 * @param {CallableEdge} edge Immutable direct symbol reference.
 * @returns {ArgumentRange[]|null} Ordered arguments, or null for unsupported names or unpacking.
 */
function positionalArguments(tokens,edge) {
    const opening=openingParenthesis(tokens,edge.tokenIndex);
    const args=opening<0 ? null : phpDispatchArguments(tokens,opening);
    return args && !args.some(({start})=>tokens[start]==='...' || tokens[start+1]===':') ? args : null;
}

/** Verify one incoming positional callback argument without invoking PHP.
 * @param {string[]} tokens Complete PHP source token values of the caller.
 * @param {CallableEdge} edge Immutable direct symbol reference.
 * @param {{position:number,nullable:boolean,defaultNull:boolean}} parameter Callback binding required by the callee.
 * @returns {ArgumentRange|null|false} Range, a proven absent null default, or an unresolved argument.
 */
function callbackArgument(tokens,edge,parameter) {
    const args=positionalArguments(tokens,edge);
    if (!args) return false;
    return args[parameter.position] ?? (parameter.defaultNull ? null : false);
}

/** Prove forwarding from an inline, locally invoked closure with a by-value parameter.
 * @param {string[]} values Complete PHP token values in the direct caller.
 * @param {CallableUnit} owner Named declaration containing the closure declaration and invocations.
 * @param {string} argumentName Parameter passed from the closure to the next function.
 * @param {number} forwarded Exact argument token index of that direct by-value call.
 * @returns {boolean} True if the local closure only receives literal callback arguments.
 */
function invokedClosureParameter(values,owner,argumentName,forwarded) {
    for (let binding=owner.bodyTokenStart+1;binding<forwarded;binding++) {
        const name=values[binding+1];
        if (values[binding]!=='$' || !/^[A-Za-z_]\w*$/.test(name ?? '')
            || values.slice(binding+2,binding+6).join(' ')!=='= static function (') continue;
        const start=binding+3;
        const end=assignmentEnd(values,start,owner.tokenEnd);
        if (end<=forwarded || !isInlinePhpCallable(values,{start,end})) continue;
        const body=values.indexOf('{',start);
        if (body<0 || body>=forwarded) continue;
        const closure={kind:'closure',tokenStart:start,bodyTokenStart:body,tokenEnd:end-1};
        const parameter=callbackParameters(values,closure).find(item=>item.name===argumentName);
        if (!parameter || !callbackUses(values,closure,argumentName,new Set([forwarded]))) continue;
        if (everyLocalClosureCall(values,owner,binding,end,name,parameter)) return true;
    }
    return false;
}

/** Verify the bound closure variable cannot be passed to another call or replaced.
 * @param {string[]} values Complete PHP token values in the closure's containing declaration.
 * @param {CallableUnit} owner Named declaration containing the closure binding and invocations.
 * @param {number} binding Dollar-sign index of the sole local closure assignment.
 * @param {number} end Semicolon index at the end of the assignment.
 * @param {string} name Name of the local closure variable.
 * @param {{position:number,nullable:boolean,defaultNull:boolean}} parameter Callback parameter in that closure.
 * @returns {boolean} True if every direct invocation supplies a literal callback or proven null default.
 */
function everyLocalClosureCall(values,owner,binding,end,name,parameter) {
    let invocations=0;
    for (let index=owner.bodyTokenStart+1;index<owner.tokenEnd;index++) {
        const value=values[index];
        if (['eval','extract','require','require_once','include','include_once','goto']
            .includes(value.toLowerCase()) || value.includes('$'+name)) return false;
        if (value!=='$') continue;
        if (['$','{'].includes(values[index+1])) return false;
        if (values[index+1]!==name || index===binding) continue;
        if (index<=end || values[index+2]!=='(') return false;
        const args=phpDispatchArguments(values,index+2);
        if (!args || args.some(({start})=>values[start]==='...' || values[start+1]===':')) return false;
        const argument=args[parameter.position];
        if (argument ? !isInlinePhpCallable(values,argument)
            && !(parameter.nullable && argument.end===argument.start+1 && values[argument.start]==='null')
            : !parameter.defaultNull) return false;
        invocations++;
    }
    return invocations>0;
}

/** Build the per-owner proof of every direct argument flowing into a callback.
 * @param {Map<string,{content:string,owned:{units:CallableUnit[]}}>} entries Reached immutable PHP sources and scope ownership.
 * @param {CallableEdge[]} edges Complete resolved runtime call references.
 * @param {function(string):(?PhpToken[])} tokenize Bounded PHP tokenizer with source offsets.
 * @returns {function(string,{name:string,tokenIndex:number},?CallableUnit):(false|{evidence:string[]})} Proof for one callback argument origin.
 */
export function createCapacityParameterProof(entries,edges,tokenize) {
    const incoming=new Map(),outgoing=new Map();
    for (const edge of edges) {
        const key=edge.to+'\0'+edge.toSymbol;
        if (!incoming.has(key)) incoming.set(key,[]);
        incoming.get(key).push(edge);
        if (edge.fromSymbol) {
            const origin=edge.from+'\0'+edge.fromSymbol;
            if (!outgoing.has(origin)) outgoing.set(origin,[]);
            outgoing.get(origin).push(edge);
        }
    }
    const memo=new Map();
    const active=new Set();
    const valuesByPath=new Map();
    const valuesFor=path=>{
        if (!valuesByPath.has(path)) {
            const entry=entries.get(path);
            valuesByPath.set(path,entry ? tokenize(entry.content)?.map(token=>token.value) ?? null : null);
        }
        return valuesByPath.get(path);
    };
    const parametersByScope=new Map();
    const parametersFor=(path,symbol)=>{
        const key=path+'\0'+symbol;
        if (!parametersByScope.has(key)) {
            const unit=entries.get(path)?.owned.units.find(item=>item.symbol===symbol);
            const tokens=valuesFor(path);
            parametersByScope.set(key,unit && tokens ? callbackParameters(tokens,unit) : []);
        }
        return parametersByScope.get(key);
    };
    const hasUniqueFunctionTarget=edge=>edge.kind==='function' && !(outgoing
        .get(edge.from+'\0'+edge.fromSymbol) ?? []).some(other=>other.tokenIndex===edge.tokenIndex
            && (other.to!==edge.to || other.toSymbol!==edge.toSymbol));
    const byValueUses=(identity,tokens,name)=>{
        const uses=new Set();
        for (const edge of outgoing.get(identity) ?? []) {
            if (!hasUniqueFunctionTarget(edge)) continue;
            const parameters=parametersFor(edge.to,edge.toSymbol);
            if (!parameters.length) continue;
            const args=positionalArguments(tokens,edge);
            if (!args) continue;
            for (const {position} of parameters) {
                const arg=args[position];
                if (arg && arg.end===arg.start+2 && tokens[arg.start]==='$' && tokens[arg.start+1]===name) {
                    uses.add(arg.start);
                }
            }
        }
        return uses;
    };
    const prove=(path,unit,name,forwarded=-1)=>{
        const identity=path+'\0'+unit.symbol;
        const variable=identity+'\0'+name;
        const key=variable+'\0'+forwarded;
        if (memo.has(key)) return memo.get(key);
        if (active.has(variable)) return false;
        active.add(variable);
        let proven=false;
        try {
            const callers=incoming.get(identity),tokens=valuesFor(path);
            const parameters=parametersFor(path,unit.symbol);
            const parameter=parameters.find(item=>item.name===name);
            if (!tokens || !callers?.length) return false;
            const forwards=byValueUses(identity,tokens,name);
            if (forwarded>=0) forwards.add(forwarded);
            if (!parameter) {
                const alias=localParameterAlias(tokens,unit,name);
                proven=Boolean(alias && parameters.some(item=>item.name===alias.source)
                    && callbackUses(tokens,unit,name,forwards,alias.binding)
                    && prove(path,unit,alias.source,alias.binding+3));
                return proven;
            }
            if (!callbackUses(tokens,unit,name,forwards)) return false;
            proven=callers.every(edge=>{
                const caller=entries.get(edge.from),callerTokens=valuesFor(edge.from);
                if (!callerTokens) return false;
                const arg=callbackArgument(callerTokens,edge,parameter);
                if (arg===false) return false;
                if (arg===null || isInlinePhpCallable(callerTokens,arg)) return true;
                if (arg.end===arg.start+1) return parameter.nullable && callerTokens[arg.start]==='null';
                if (arg.end!==arg.start+2 || callerTokens[arg.start]!=='$' || !hasUniqueFunctionTarget(edge)) return false;
                const parent=caller.owned.units.find(item=>item.symbol===edge.fromSymbol);
                const name=callerTokens[arg.start+1];
                return Boolean(parent && (prove(edge.from,parent,name,arg.start)
                    || invokedClosureParameter(callerTokens,parent,name,arg.start)));
            });
            return proven;
        } finally {
            active.delete(variable);
            memo.set(key,proven);
        }
    };
    return (path,call,unit)=>Boolean(unit && prove(path,unit,call.name)) && {evidence:[
        'every reached callable argument is a literal closure, a proven null, or a confined by-value parameter',
    ]};
}

/** Match one callback property bound at a final class's only initialization point.
 * @param {string[]} tokens Complete PHP source token values.
 * @param {CallableUnit} constructor Exact constructor declaration in that class.
 * @param {string} property Private readonly callback property name.
 * @param {Map<string,string>} aliases PHP imports of the declaring source.
 * @returns {number} Zero-based constructor argument index, or -1 without proof.
 */
function promotedClosureIndex(tokens,constructor,property,aliases) {
    const opening=openingParenthesis(tokens,constructor.tokenStart);
    const args=opening<0 ? null : phpDispatchArguments(tokens,opening);
    const positions=(args ?? []).flatMap(({start,end},index)=>{
        const parameter=tokens.slice(start,end);
        if (parameter[0]!=='private' || parameter[1]!=='readonly') return [];
        const literal=parameter.slice(2,-2).join('');
        const globalClosure=literal==='\\Closure' || literal==='Closure' && aliases?.get('closure')==='closure';
        return globalClosure && parameter.at(-2)==='$' && parameter.at(-1)===property ? [index] : [];
    });
    return positions.length===1 ? positions[0] : -1;
}

/** Prove an exact call through an initialized final class's readonly Closure property.
 * @param {Map<string,{content:string,owned:{units:CallableUnit[]},parsed:{aliases:Map<string,string>}}>} entries Reached immutable PHP sources and scope ownership.
 * @param {CallableEdge[]} edges Complete resolved runtime call references.
 * @param {function(string):(?PhpToken[])} tokenize Bounded PHP tokenizer with source offsets.
 * @returns {function(string,number):(false|{evidence:string[]})} Proof for the closing token of a computed PHP invocation.
 */
export function createCapacityPropertyProof(entries,edges,tokenize) {
    const valuesByPath=new Map();
    const valuesFor=path=>{
        if (!valuesByPath.has(path)) {
            const entry=entries.get(path);
            valuesByPath.set(path,entry ? tokenize(entry.content)?.map(token=>token.value) ?? null : null);
        }
        return valuesByPath.get(path);
    };
    return (path,index)=>{
        const entry=entries.get(path),tokens=valuesFor(path);
        const receiver=tokens?.slice(index-5,index+1);
        const property=receiver?.[4];
        if (!receiver || receiver[0]!=='(' || receiver[1]!=='$' || receiver[2]!=='this'
            || receiver[3]!=='->' || receiver[5]!==')' || tokens[index+1]!=='('
            || !/^[A-Za-z_][A-Za-z0-9_]*$/.test(property ?? '')) return false;
        const method=entry.owned.units.findLast(unit=>unit.kind==='method'
            && index>unit.bodyTokenStart && index<unit.tokenEnd);
        const className=method?.classSymbol;
        const owner=entry.owned.units.find(unit=>unit.kind==='class' && unit.symbol===className);
        const constructor=entry.owned.units.find(unit=>unit.symbol===className+'::__construct');
        if (!owner || tokens[owner.tokenStart-1]!=='final' || !constructor
            || entry.owned.units.some(unit=>unit.classSymbol===className
                && /::__(?:clone|unserialize|wakeup|set)$/.test(unit.symbol))) return false;
        const position=promotedClosureIndex(tokens,constructor,property,entry.parsed?.aliases);
        if (position<0) return false;
        const constructorCalls=edges.filter(edge=>edge.to===path && edge.toSymbol===className
            && valuesFor(edge.from)?.[edge.tokenIndex]==='new');
        if (!constructorCalls.length || !constructorCalls.every(edge=>{
            const caller=valuesFor(edge.from);
            const arg=callbackArgument(caller,edge,{position,nullable:false,defaultNull:false});
            return arg && isInlinePhpCallable(caller,arg);
        })) return false;
        return {evidence:['the final class initializes its private readonly callback only from reached literal closures']};
    };
}
