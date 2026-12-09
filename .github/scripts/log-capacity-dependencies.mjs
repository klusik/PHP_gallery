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

/** Read the capacity closures and registered files from the reviewed module graph.
 * @param {string} source Raw generated `app/runtime/modules.php` bytes.
 * @returns {{archive:Set<string>,adminLogs:Set<string>,sharedRuntime:Set<string>,exportOwners:Set<string>,registered:Set<string>}} Protected owner roots and graph membership.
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
    for (const moduleName of ['domain-admin-logs','archive-maintenance-work']) {
        for (const path of modules[moduleName].files) if (isExportWorkerPath(path)) exportOwners.add(path);
    }
    return {archive,adminLogs,sharedRuntime,exportOwners,registered};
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
        || !source.startsWith('<?php') || source.indexOf('<?',5)>=0 || source.includes('?>')) return null;
    const tokens=[];
    for (let offset=5;offset<source.length;) {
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
        if (source.startsWith('<<<',offset) || source[offset]==='`') return null;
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
 * @returns {Map<string,string[]>} Resolved paths and their required owners.
 */
export function deriveRuntimeCapacityImpact(beforePlan,afterPlan,paths,modifiedPaths,readBlob,evidence) {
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
