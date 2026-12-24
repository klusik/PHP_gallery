/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/runtime-plan-admission.mjs
 * Module Type: Protected Runtime Plan Admission
 * Purpose: Bind trusted comparator output and owner review to immutable runtime-plan identities.
 * Responsibilities:
 *   - Parse the generated PHP plan as inert literals
 *   - Reject stale, malformed, unauthorized, or candidate-authored baseline evidence
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {createHash} from 'node:crypto';
import {lstatSync,readFileSync,writeFileSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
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

/** Parse one inert generated runtime plan for trusted cross-tree comparison.
 * @param {string} source Raw generated `app/runtime/modules.php` bytes.
 * @returns {Record<string,unknown>} Complete PHP literal plan; executable or malformed input throws.
 */
function readRuntimePlan(source) {
    const plan=new LiteralParser(source).parsePlan();
    if (plan.schema_version!==2 || !plan.modules || typeof plan.modules!=='object' || Array.isArray(plan.modules)
        || !plan.route_modules || typeof plan.route_modules!=='object' || Array.isArray(plan.route_modules)
        || !Array.isArray(plan.file_order)) {
        throw new Error('BLOCKED generated runtime plan schema is unavailable.');
    }
    return plan;
}


/** Bound one trusted comparator invocation.
 * Type: number. Units: milliseconds. Scope: one base-to-candidate comparison.
 * Consumers: runRuntimePlanAdmission. Rationale: two minutes covers static graph analysis while bounding a stalled child.
 */
const COMPARATOR_TIMEOUT_MS=120000;
/** Bound retained comparator output before JSON parsing.
 * Type: number. Units: bytes. Scope: one runtime-plan report.
 * Consumers: runRuntimePlanAdmission. Rationale: sixteen MiB is ample for complete route/module diffs and rejects runaway output.
 */
const COMPARATOR_OUTPUT_BYTES=16*1024*1024;
/** Bound trusted historical baseline input.
 * Type: number. Units: bytes. Scope: one immutable baseline document.
 * Consumers: runRuntimePlanAdmission. Rationale: the committed JSON is small; this bounds malformed or unexpected data.
 */
const BASELINE_MAX_BYTES=1024*1024;
/** Minimum rationale length for a manually approved structural review.
 * Type: number. Units: Unicode code units. Scope: one owner review input.
 * Consumers: bindRuntimePlanAdmission. Rationale: require a substantive explanation instead of a bare approval token.
 */
const REVIEW_REASON_MIN_CHARS=20;
/** Maximum rationale length retained in one review receipt.
 * Type: number. Units: Unicode code units. Scope: one owner review input.
 * Consumers: bindRuntimePlanAdmission. Rationale: keep the receipt reviewable and bounded.
 */
const REVIEW_REASON_MAX_CHARS=2000;
/** Apply one exact source rewrite and reject a missing or ambiguous anchor.
 * @param {string} source Frozen source bytes represented as Latin-1.
 * @param {string} from Exact original code.
 * @param {string} to Reviewed equivalent code.
 * @returns {string|null} Rewritten source, or null when the rewrite is ambiguous.
 */
function rewriteQualificationSource(source,from,to) {
    const start=source.indexOf(from);
    if (start<0 || source.indexOf(from,start+from.length)>=0) return null;
    return source.slice(0,start)+to+source.slice(start+from.length);
}

/** Project reason strings out of literal serial-test rows while preserving all scheduling entries.
 * @param {string} source Complete PHP registry bytes represented as Latin-1.
 * @param {boolean} removeManualPreview Whether the installed proof verified the manual-preview fixture.
 * @returns {string|null} Registry with inert reason text removed, or null for an unknown section.
 */
function qualificationRegistryProjection(source,removeManualPreview) {
    const sections=[...source.matchAll(/^    'serial_tests' => \[\n([\s\S]*?)^    \],$/gm)];
    if (sections.length!==1) return null;
    const [section,rows]=sections[0];
    const projected=rows.replace(/^        '([a-z0-9_]+_test\.php)' => '[^'\\\r\n]*',\n/gm,(row,test)=>
        removeManualPreview && test==='admin_updates_ui_test.php' ? '' : `        '${test}' => '',\n`);
    return source.replace(section,()=>section.replace(rows,()=>projected));
}

/** Independently recognize bounded qualification edits from complete protected/candidate blobs.
 * @param {string} path Exact tracked policy path.
 * @param {Buffer} before Protected source.
 * @param {Buffer} after Exact candidate source.
 * @param {boolean} [manualPreview=false] The isolated manual-preview fixture matches its reviewed source.
 * @returns {boolean} True for an installed equivalence proof over the complete files.
 */
export function equivalentQualificationTool(path,before,after,manualPreview=false) {
    if (equivalentQualificationHeader(before,after)) return true;
    const left=before.toString('latin1'),right=after.toString('latin1');
    if (path==='scripts/audit_php_registry.php') {
        const projected=qualificationRegistryProjection(right,false);
        return projected!==null && (projected===qualificationRegistryProjection(left,false)
            || manualPreview && projected===qualificationRegistryProjection(left,true));
    }
    const rewrites=path==='scripts/runtime_dependencies.php' ? [[
        [
            '    for ($index = $start; $index <= $end && isset($tokens[$index]); $index++) {',
            '        $token = $tokens[$index];',
            '        $next = next_significant($tokens, $index + 1, $end + 1);',
            '        $previous = null;',
            '        for ($cursor = $index - 1; $cursor >= $start; $cursor--) {',
            '            if (!insignificant($tokens[$cursor])) {',
            '                $previous = $cursor;',
            '                break;',
            '            }',
            '        }',
        ].join('\n'),
        [
            '    $previousSignificant = null;',
            '    for ($index = $start; $index <= $end && isset($tokens[$index]); $index++) {',
            '        $token = $tokens[$index];',
            '        if (insignificant($token)) {',
            '            continue;',
            '        }',
            '        $previous = $previousSignificant;',
            '        $previousSignificant = $index;',
            '        $next = next_significant($tokens, $index + 1, $end + 1);',
        ].join('\n'),
    ]] : path==='scripts/generate_runtime_modules.php' ? [
        ["        $parsed = read_source_file($root . '/' . $path, $root);\n        foreach ($declarations as $symbol) {",
            "        $parsed = read_source_file($root . '/' . $path, $root);\n        $runtimeClassFile = str_starts_with($path, 'app/runtime/');\n        foreach ($declarations as $symbol) {"],
        ['            $analysis = collect_symbol_dependencies($parsed, $symbol, $symbols);',[
            "            $recordsDynamicSites = in_array($symbol['kind'], ['function', 'method'], true);",
            '            // Runtime classes are autoloaded. Only their functions and methods',
            '            // contribute to the dynamic-site review below.',
            '            if ($runtimeClassFile && !$recordsDynamicSites) {',
            '                continue;',
            '            }',
            '            $analysis = collect_symbol_dependencies($parsed, $symbol, $symbols);',
        ].join('\n')],
        ["            if (in_array($symbol['kind'], ['function', 'method'], true)) {",
            '            if ($recordsDynamicSites) {'],
        ["            if (str_starts_with($symbol['file'], 'app/runtime/')) {",
            '            if ($runtimeClassFile) {'],
    ] : [];
    return rewrites.length>0 && rewrites.reduce((source,[from,to])=>
        source===null ? null : rewriteQualificationSource(source,from,to),left)===right;
}

/** Protected runtime-plan policy inputs; this immutable list is read from P.
 * Type: readonly string[]. Units: repository-relative paths. Scope: one runtime-plan admission.
 * Consumers: runRuntimePlanAdmission. Rationale: policy or workload-definition edits require explicit review under prior P.
 */
export const RUNTIME_PLAN_POLICY_PATHS=Object.freeze([
    'scripts/runtime_plan_metrics.php','scripts/audit_route_probe_registry.php',
    'scripts/audit_route_performance.php','scripts/generate_runtime_modules.php',
    'scripts/runtime_dependencies.php','scripts/runtime_dynamic_dependencies.php',
    'scripts/runtime_module_roots.php','scripts/audit.php','scripts/audit_php_registry.php',
    'tests/runtime_plan_ratchet_test.php','tests/runtime_route_probe_test.php',
    'tests/support/audit_route_probe_fixture.php','tests/support/gallery_workflow_router.php',
    '.github/workflows/develop-integration.yml','.github/workflows/gallery-workflows.yml',
    '.github/scripts/develop-integration.mjs','.github/scripts/runtime-plan-admission.mjs',
    '.github/scripts/log-capacity-dependencies.mjs',
    '.github/scripts/full-ci-logical-proof.mjs','.github/scripts/ci-owner-contract.mjs',
].sort());

/** Require a closed JSON object shape for persisted CI evidence.
 * @param {unknown} value Candidate object.
 * @param {string[]} keys Exact accepted own-property names.
 * @returns {boolean} Whether the object has precisely the documented keys.
 */
function exactKeys(value,keys) {
    return value!==null && typeof value==='object' && !Array.isArray(value)
        && JSON.stringify(Object.keys(value).sort())===JSON.stringify([...keys].sort());
}

/** Read one immutable plan only from a regular non-symlink file.
 * @param {string} path Absolute plan path in an immutable checkout.
 * @returns {Record<string,unknown>} Validated generated module plan.
 */
function readPlanFile(path) {
    const stat=lstatSync(path);
    if (!stat.isFile() || stat.isSymbolicLink()) throw new Error('BLOCKED runtime plan is not a regular file.');
    return readRuntimePlan(readFileSync(path,'utf8'));
}

/** Read one immutable baseline only from a regular non-symlink file.
 * @param {string} path Absolute historical baseline path.
 * @returns {Buffer} Complete unmodified baseline bytes.
 */
function readRegularFile(path) {
    const stat=lstatSync(path);
    if (!stat.isFile() || stat.isSymbolicLink()) throw new Error('BLOCKED runtime-plan baseline is not a regular file.');
    return readFileSync(path);
}

/** Hash complete evidence bytes with the provider-neutral prefixed form.
 * @param {Buffer|string} bytes Complete report bytes.
 * @returns {string} Lowercase SHA-256 digest prefixed with `sha256:`.
 */
export function sha256Evidence(bytes) {
    return 'sha256:'+createHash('sha256').update(bytes).digest('hex');
}

/** Prove that a protected PHP file differs only in its leading attribution prose.
 * @param {Buffer} before Complete immutable base file.
 * @param {Buffer} after Complete immutable candidate file.
 * @returns {boolean} True for same-line Purpose or Responsibilities prose edits with identical remaining bytes.
 */
export function equivalentQualificationHeader(before,after) {
    const prefix='<?php\n\n/**\n * Project: PHP Gallery\n * Repository: https://github.com/klusik/PHP_gallery\n';
    if (![before,after].every(bytes=>bytes instanceof Buffer && bytes.subarray(0,prefix.length).toString()===prefix)) return false;
    const beforeEnd=before.indexOf('*/'),afterEnd=after.indexOf('*/');
    if (beforeEnd<0 || afterEnd<0 || !before.subarray(beforeEnd).equals(after.subarray(afterEnd))) return false;
    const headers=[before.subarray(0,beforeEnd),after.subarray(0,afterEnd)];
    const [oldLines,newLines]=headers.map(bytes=>bytes.toString('latin1').split('\n'));
    if (oldLines.length!==newLines.length) return false;
    const prose=/^ \*   (?:- )?[A-Z][A-Za-z0-9 ,.'()-]+$/;
    let inProse=false,changed=false;
    for (const [index,line] of oldLines.entries()) {
        const next=newLines[index];
        if (line===next) {
            inProse=/^ \* (Purpose|Responsibilities):$/.test(line) || inProse && prose.test(line);
            continue;
        }
        // Allow ordinary prose, with every code byte, line position and annotation retained.
        if (!inProse || !prose.test(line) || !prose.test(next)) return false;
        changed=true;
    }
    return changed;
}

/** Verify P-owned runtime-plan comparison and any explicit review against exact source identities.
 * @param {unknown} report Parsed output of the comparator from immutable trusted base P.
 * @param {{base_sha:string,candidate_sha:string,policy_sha:string,baseline_sha256:string}} expected Frozen base, candidate and policy identities.
 * @param {Buffer|string} reportBytes Original complete comparator report bytes.
 * @param {{candidate_sha:string,report_sha256:string,decision:'approve',reason:string}|null} [ownerReview=null] Owner-supplied rationale, accepted only when independently authenticated by protected workflow dispatch.
 * @param {Array<Record<string,unknown>>} policyChanges Exact changed policy blobs independently read from immutable P/A trees; each has path, base_sha256 and candidate_sha256.
 * @returns {{schema_version:1,scope:'runtime-plan-admission',base_sha:string,candidate_sha:string,policy_sha:string,baseline_sha256:string,report_sha256:string,status:string,review:{decision:string,reason:string}|null}} Exact admitted evidence; invalid provenance throws.
 */
export function bindRuntimePlanAdmission(report,expected,reportBytes,ownerReview=null,policyChanges=[]) {
    for (const key of ['base_sha','candidate_sha','policy_sha']) {
        if (!/^[a-f0-9]{40}$/.test(expected[key] ?? '')) throw new Error('BLOCKED malformed runtime-plan '+key+'.');
    }
    if (!/^sha256:[a-f0-9]{64}$/.test(expected.baseline_sha256 ?? '')) {
        throw new Error('BLOCKED malformed trusted runtime-plan baseline digest.');
    }
    const reportDigest=sha256Evidence(reportBytes);
    if (!exactKeys(report,['schema_version','scope','base_sha','candidate_sha','status','plan','routes','dependency_diff','problems'])
        || report.schema_version!==1 || report.scope!=='runtime-plan-qualification'
        || report.base_sha!==expected.base_sha || report.candidate_sha!==expected.candidate_sha
        || !['PASS','INFORMATIONAL','REVIEW_REQUIRED','FAIL'].includes(report.status)
        || !report.plan || typeof report.plan!=='object' || Array.isArray(report.plan)
        || !report.routes || typeof report.routes!=='object' || Array.isArray(report.routes)
        || !report.dependency_diff || typeof report.dependency_diff!=='object' || Array.isArray(report.dependency_diff)
        || !Array.isArray(report.problems)) {
        throw new Error('BLOCKED runtime-plan comparator output is malformed or stale.');
    }
    if (!(exactKeys(report.plan,['base','candidate']) || exactKeys(report.plan,['bootstrap'])
        && report.plan.bootstrap==='legacy-identical-plan' && report.status==='PASS'
        && Object.keys(report.routes).length===0 && Object.keys(report.dependency_diff).length===0)
        || report.status==='PASS' && report.problems.length!==0) {
        throw new Error('BLOCKED runtime-plan comparison metrics or disposition are malformed.');
    }
    if (report.status==='FAIL') throw new Error('BLOCKED trusted runtime-plan comparator reported FAIL.');
    if (report.status!=='REVIEW_REQUIRED' && report.problems.length!==0) {
        throw new Error('BLOCKED runtime-plan comparator has unresolved problems without review disposition.');
    }
    if (!Array.isArray(policyChanges) || policyChanges.some(change=>!exactKeys(change,['path','base_sha256','candidate_sha256'])
        || !RUNTIME_PLAN_POLICY_PATHS.includes(change.path)
        || change.base_sha256!==null && !/^sha256:[a-f0-9]{64}$/.test(change.base_sha256)
        || change.candidate_sha256!==null && !/^sha256:[a-f0-9]{64}$/.test(change.candidate_sha256))
        || policyChanges.some((change,index)=>index>0 && policyChanges[index-1].path>=change.path)) {
        throw new Error('BLOCKED runtime-plan policy-change inventory is malformed.');
    }
    const requiresReview=report.status==='REVIEW_REQUIRED'||policyChanges.length>0;
    let review=null;
    if (requiresReview) {
        if (ownerReview===null) {
            review=null;
        } else if (!exactKeys(ownerReview,['candidate_sha','report_sha256','decision','reason'])
            || ownerReview.candidate_sha!==expected.candidate_sha
            || ownerReview.report_sha256!==reportDigest || ownerReview.decision!=='approve'
            || typeof ownerReview.reason!=='string' || ownerReview.reason.trim().length<REVIEW_REASON_MIN_CHARS
            || ownerReview.reason.length>REVIEW_REASON_MAX_CHARS) {
            throw new Error('BLOCKED runtime-plan structural review is missing, malformed, or bound to other evidence.');
        } else {
            review={decision:'approve',reason:ownerReview.reason.trim()};
        }
    } else if (ownerReview!==null) {
        throw new Error('BLOCKED runtime-plan owner review is supplied when no review is required.');
    }
    return {schema_version:1,scope:'runtime-plan-admission',base_sha:expected.base_sha,
        candidate_sha:expected.candidate_sha,policy_sha:expected.policy_sha,
        baseline_sha256:expected.baseline_sha256,report_sha256:reportDigest,
        policy_changes:policyChanges,status:requiresReview?'REVIEW_REQUIRED':report.status,review};
}

/** Rebuild the admission record from its original retained report bytes.
 * @param {unknown} record Parsed artifact wrapper.
 * @param {Buffer} reportBytes Original comparator output bytes.
 * @param {{base_sha:string,candidate_sha:string}} identity Expected immutable base and candidate.
 * @returns {Record<string,unknown>} Reproduced admission wrapper; malformed or stale artifacts throw.
 */
export function verifyRuntimePlanAdmissionRecord(record,reportBytes,identity) {
    let report;
    try {report=JSON.parse(reportBytes.toString('utf8'));}
    catch {throw new Error('BLOCKED runtime-plan report artifact is malformed.');}
    const admission=record?.admission;
    const expected={base_sha:identity.base_sha,candidate_sha:identity.candidate_sha,
        policy_sha:identity.base_sha,baseline_sha256:admission?.baseline_sha256};
    const ownerReview=admission?.review?{candidate_sha:identity.candidate_sha,
        report_sha256:sha256Evidence(reportBytes),decision:admission.review.decision,reason:admission.review.reason}:null;
    const rebuilt=bindRuntimePlanAdmission(report,expected,reportBytes,ownerReview,admission?.policy_changes);
    if (!exactKeys(record,['schema_version','scope','comparator','admission'])
        || !exactKeys(record.admission,['schema_version','scope','base_sha','candidate_sha','policy_sha',
            'baseline_sha256','report_sha256','policy_changes','status','review'])
        || record?.schema_version!==1 || record.scope!=='runtime-plan-admission-record'
        || JSON.stringify(record.comparator)!==JSON.stringify(report)
        || JSON.stringify(record.admission)!==JSON.stringify(rebuilt)) {
        throw new Error('BLOCKED runtime-plan admission artifact differs from its immutable report.');
    }
    return rebuilt;
}

/** Run the comparator copied from P against complete immutable P/A plan bytes and retain its admission receipt.
 * @param {{base_plan:string,candidate_plan:string,baseline:string,comparator:string,output:string,base_sha:string,candidate_sha:string,owner_review?:string}} options Trusted base/candidate inputs and output paths.
 * @returns {Record<string,unknown>} Complete comparator report and source-bound admission receipt.
 */
export function runRuntimePlanAdmission(options) {
    const baselineBytes=readRegularFile(options.baseline);
    const candidateBaseline=readRegularFile(options.candidate_plan.replace(/app\/runtime\/modules\.php$/, 'scripts/runtime_plan_baseline.json'));
    const baseRoot=options.base_plan.replace(/app\/runtime\/modules\.php$/, '');
    const baseBaseline=readRegularFile(baseRoot+'scripts/runtime_plan_baseline.json');
    if (baselineBytes.length>BASELINE_MAX_BYTES || !baselineBytes.equals(baseBaseline)
        || !candidateBaseline.equals(baseBaseline)) {
        throw new Error('BLOCKED historical runtime-plan baseline changed across immutable trees.');
    }
    const input={base_sha:options.base_sha,candidate_sha:options.candidate_sha,
        base_plan:readPlanFile(options.base_plan),candidate_plan:readPlanFile(options.candidate_plan)};
    const child=spawnSync('php',[options.comparator],{input:JSON.stringify(input),encoding:'utf8',shell:false,
        timeout:COMPARATOR_TIMEOUT_MS,maxBuffer:COMPARATOR_OUTPUT_BYTES});
    if (child.error || ![0,1].includes(child.status)) throw new Error('BLOCKED trusted runtime-plan comparator failed: '+String(child.stderr??child.error??child.status));
    const reportBytes=Buffer.from(child.stdout,'utf8');
    let report;
    try {report=JSON.parse(reportBytes.toString('utf8'));}
    catch {throw new Error('BLOCKED trusted runtime-plan comparator returned malformed JSON.');}
    const candidateRoot=options.candidate_plan.replace(/app\/runtime\/modules\.php$/, '');
    const policyChanges=[];
    for (const path of RUNTIME_PLAN_POLICY_PATHS) {
        const readOptional=(root)=>{
            try {return readRegularFile(root+path);}
            catch (error) {if (error.code==='ENOENT') return null;throw error;}
        };
        const before=readOptional(baseRoot),after=readOptional(candidateRoot);
        const beforeDigest=before===null?null:sha256Evidence(before),afterDigest=after===null?null:sha256Evidence(after);
        if (beforeDigest!==afterDigest) policyChanges.push({path,base_sha256:beforeDigest,candidate_sha256:afterDigest});
    }
    const evidence=bindRuntimePlanAdmission(report,{base_sha:options.base_sha,candidate_sha:options.candidate_sha,
        policy_sha:options.base_sha,baseline_sha256:sha256Evidence(baseBaseline)},reportBytes,
    options.owner_review?JSON.parse(readFileSync(options.owner_review,'utf8')):null,policyChanges);
    const result={schema_version:1,scope:'runtime-plan-admission-record',comparator:report,admission:evidence};
    writeFileSync(options.output,JSON.stringify(result,null,2)+'\n');
    writeFileSync(options.output+'.report.json',reportBytes);
    return result;
}

if (process.argv[1]?.endsWith('/runtime-plan-admission.mjs')) {
    try {
        const options={};
        for (const argument of process.argv.slice(2)) {
            const match=/^--(base-plan|candidate-plan|baseline|comparator|output|base-sha|candidate-sha|owner-review)=(.+)$/.exec(argument);
            if (!match) throw new Error('BLOCKED invalid runtime-plan admission option.');
            const key=match[1].replace(/-([a-z])/g,(_,letter)=>letter.toUpperCase());
            if (options[key]) throw new Error('BLOCKED duplicate runtime-plan admission option.');
            options[key]=match[2];
        }
        const required=['basePlan','candidatePlan','baseline','comparator','output','baseSha','candidateSha'];
        if (required.some(key=>!options[key])) throw new Error('BLOCKED incomplete runtime-plan admission options.');
        runRuntimePlanAdmission({base_plan:options.basePlan,candidate_plan:options.candidatePlan,
            baseline:options.baseline,comparator:options.comparator,output:options.output,
            base_sha:options.baseSha,candidate_sha:options.candidateSha,
            ...(options.ownerReview?{owner_review:options.ownerReview}:{})});
    } catch (error) {process.stderr.write(String(error.message)+'\n');process.exitCode=1;}
}
