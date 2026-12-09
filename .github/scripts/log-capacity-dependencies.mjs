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
 * @returns {{archive:Set<string>,adminLogs:Set<string>,registered:Set<string>}} Protected closures and graph membership.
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
    const closure=root=>{
        if (!Object.hasOwn(modules,root)) throw new Error('BLOCKED required runtime module is missing: '+root+'.');
        const active=new Set(),visited=new Set(),files=new Set();
        const visit=name=>{
            if (active.has(name)) throw new Error('BLOCKED cyclic runtime module dependency: '+name+'.');
            if (visited.has(name)) return;
            active.add(name);visited.add(name);
            const module=modules[name];
            for (const path of module.files) files.add(path);
            for (const dependency of module.depends) visit(dependency);
            active.delete(name);
        };
        visit(root);return files;
    };
    const archive=new Set();
    for (const root of ['archive-maintenance-work','archive-request-trigger','site-maintenance-work','request-maintenance']) {
        for (const path of closure(root)) archive.add(path);
    }
    return {archive,adminLogs:closure('domain-admin-logs'),registered};
}

/** Validate a canonical repository-relative path without filesystem access. @param {string} path Candidate path. @returns {boolean} Canonical path flag. */
function isCanonicalRepoPath(path) {
    return path.length>0 && !path.startsWith('/') && !path.includes('\\')
        && !path.split('/').some(part=>part==='' || part==='.' || part==='..');
}

/** Resolve graph-owned paths against both generated runtime plans.
 * A modified PHP view may be disjoint when both plans register it outside the protected
 * closures. Paths with insufficient graph evidence remain unresolved for the fail-closed policy.
 *
 * @param {string} beforePlan Immutable prior generated PHP literal plan bytes.
 * @param {string} afterPlan Immutable candidate generated PHP literal plan bytes.
 * @param {string[]} paths Changed canonical repository paths, including both names for renames.
 * @param {Set<string>} modifiedPaths Paths with an ordinary Git modification on both sides.
 * @returns {Map<string,string[]>} Resolved paths and their required owners.
 */
export function deriveRuntimeCapacityImpact(beforePlan,afterPlan,paths,modifiedPaths) {
    const before=parseClosures(beforePlan),after=parseClosures(afterPlan);
    if (!Array.isArray(paths) || !paths.every(path=>typeof path==='string' && isCanonicalRepoPath(path))) {
        throw new Error('BLOCKED capacity dependency paths are missing or malformed.');
    }
    const archiveClosure=new Set([...before.archive,...after.archive]);
    const adminLogClosure=new Set([...before.adminLogs,...after.adminLogs]);
    const impact=new Map();
    for (const path of new Set(paths)) {
        if (adminLogClosure.has(path)) {
            impact.set(path,['archive','export']);
        } else if (archiveClosure.has(path)) {
            impact.set(path,['archive']);
        } else if (/^app\/views\/[A-Za-z0-9_/-]+\.php$/.test(path) && modifiedPaths.has(path)
            && before.registered.has(path) && after.registered.has(path)) {
            impact.set(path,[]);
        }
    }
    return impact;
}
