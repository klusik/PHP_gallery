/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-workflow-inputs.mjs
 * Module Type: Capacity Workflow Contract
 * Purpose: Project trusted structural capacity-admission and authority inputs from workflow YAML.
 * Responsibilities:
 *   - Bind capacity triggers, admission, matrix, runtime and evidence publication semantics
 *   - Ignore ordinary edits outside capacity-owning job structures
 *   - Refuse malformed or ambiguous workflow structure conservatively
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {createHash} from 'node:crypto';
import {posix} from 'node:path';

/** Capacity-specific job roots whose contents define the workload boundary.
 * Type: readonly string[]. Units: GitHub job identifiers. Scope: gallery producer workflow.
 * Consumers: producerProjection and its job admission checks.
 * Rationale: unrelated workflow jobs do not alter this owner's admission or execution.
 */
const PRODUCER_JOBS=Object.freeze(['capacity-input-check','log-capacity']);
/** Integration job identifiers governing capacity authority and publication.
 * Type: readonly string[]. Units: GitHub job identifiers. Scope: develop integration workflow.
 * Consumers: integrationProjection.
 * Rationale: qualification must remain bound to its trusted issuer and final evidence consumers.
 */
const INTEGRATION_REQUIRED_JOBS=Object.freeze(['select','prepare','publish-candidate','inherited-basic','full','log-capacity','retain-execution','publish-develop']);
/** Additional integration jobs retained when present in the immutable workflow.
 * Type: readonly string[]. Units: GitHub job identifiers. Scope: develop integration workflow.
 * Consumers: integrationProjection.
 * Rationale: bind planning and diagnostic admission while reading earlier workflow revisions.
 */
const INTEGRATION_OPTIONAL_JOBS=Object.freeze(['log-capacity-plan','integration-diagnostics']);
/** Recognized top-level keys in workflow YAML used by capacity analysis.
 * Type: readonly string[]. Units: YAML keys. Scope: structurally reviewed workflow sources.
 * Consumers: topLevelBlocks, independentWorkflowChange, producerProjection and integrationProjection.
 * Rationale: preserve global execution settings and reject unrecognized workflow roots.
 */
const GLOBAL_ROOTS=Object.freeze(['name','run-name','on','permissions','env','defaults','concurrency','jobs']);

/** Parse reviewed top-level YAML blocks and reject aliases, duplicate or quoted keys.
 * @param {string} source Complete workflow text.
 * @returns {Map<string,string>} Exact source blocks keyed by top-level identifier.
 */
function topLevelBlocks(source) {
    const normalized=source.replace(/\r\n/g,'\n');
    if (/(^|\s)(?:&[A-Za-z0-9_-]+|\*[A-Za-z0-9_-]+|<<\s*:)/m.test(normalized)) {
        throw new Error('BLOCKED workflow YAML aliases, anchors and merge keys are unsupported.');
    }
    const lines=normalized.split('\n');
    const starts=[];
    for (let index=0;index<lines.length;index++) {
        if (/^\s/.test(lines[index]) || !lines[index].trim() || /^#/.test(lines[index])) continue;
        const match=/^([A-Za-z_][A-Za-z0-9_-]*):(?:\s+.*|\s*(?:#.*)?)$/.exec(lines[index]);
        if (!match) throw new Error('BLOCKED unrecognized top-level workflow YAML form at line '+(index+1)+'.');
        starts.push({index,name:match[1]});
    }
    const blocks=new Map();
    for (const [position,row] of starts.entries()) {
        if (blocks.has(row.name)) throw new Error('BLOCKED duplicate top-level workflow root '+row.name+'.');
        if (!GLOBAL_ROOTS.includes(row.name)) throw new Error('BLOCKED unrecognized top-level workflow root '+row.name+'.');
        const next=starts[position+1]?.index ?? lines.length;
        blocks.set(row.name,lines.slice(row.index,next).join('\n'));
    }
    for (const line of lines) {
        if (/^['"][A-Za-z_][A-Za-z0-9_-]*['"]\s*:/.test(line)) {
            throw new Error('BLOCKED quoted workflow YAML keys are unsupported.');
        }
    }
    return blocks;
}

/** Parse all complete YAML job blocks and reject ambiguous duplicate identifiers.
 * @param {string} jobsBlock Complete jobs root block.
 * @returns {Map<string,string>} Complete job blocks keyed by job identifier.
 */
function parseJobs(jobsBlock) {
    const lines=jobsBlock.split('\n');
    const starts=[];
    for (let index=1;index<lines.length;index++) {
        if (/^  ['"]/.test(lines[index])) throw new Error('BLOCKED quoted workflow job keys are unsupported.');
        const match=/^  ([A-Za-z0-9_-]+):\s*(?:#.*)?$/.exec(lines[index]);
        if (match) starts.push({index,name:match[1]});
        else if (/^  \S/.test(lines[index]) && !/^  #/.test(lines[index])) {
            throw new Error('BLOCKED unrecognized workflow job key form at line '+(index+1)+'.');
        }
    }
    const allNames=starts.map(row=>row.name);
    if (new Set(allNames).size!==allNames.length) throw new Error('BLOCKED duplicate workflow job identifiers.');
    const jobs=new Map();
    for (const [position,row] of starts.entries()) {
        const next=starts[position+1]?.index ?? lines.length;
        jobs.set(row.name,lines.slice(row.index,next).join('\n'));
    }
    return jobs;
}

/** Select complete YAML blocks for named jobs and reject ambiguous duplicates.
 * @param {string} jobsBlock Complete jobs root block.
 * @param {string[]} names Required job IDs.
 * @param {string[]} optional Job IDs absent from historical workflow revisions.
 * @returns {string[]} Canonical job blocks in the declared name order.
 */
function namedJobs(jobsBlock,names,optional=[]) {
    const jobs=parseJobs(jobsBlock);
    return names.flatMap(name=>{
        const block=jobs.get(name);
        if (!block && optional.includes(name)) return [];
        if (!block) throw new Error('BLOCKED workflow capacity job structure is missing or duplicated: '+name);
        return [block];
    });
}

/** Extract exact job-level workflow authority and admission properties.
 * @param {string} block Complete job block.
 * @returns {Map<string,string>} `if`, `needs`, permissions and output property blocks.
 */
function jobProperties(block) {
    const lines=block.split('\n');
    const wanted=new Set(['if','needs','permissions','outputs','continue-on-error','environment','concurrency']);
    const rows=[],all=[];
    for (let index=1;index<lines.length;index++) {
        const match=/^    ([A-Za-z][A-Za-z0-9_-]*):(?:\s*(.*))?$/.exec(lines[index]);
        if (match) {
            all.push({index,key:match[1]});
            if (wanted.has(match[1])) rows.push({index,key:match[1]});
        }
    }
    const keys=all.map(row=>row.key);
    if (new Set(keys).size!==keys.length) throw new Error('BLOCKED duplicate workflow job property keys.');
    return new Map(rows.map((row,position)=>{
        const next=all.find(nextRow=>nextRow.index>row.index)?.index ?? lines.length;
        const value=lines.slice(row.index,next).filter(line=>line.trim() && !/^\s*#/.test(line));
        return [row.key,value.join('\n')];
    }));
}

/** Read literal GitHub job dependencies from the exact selected `needs` property.
 * @param {string|undefined} property Complete needs property block.
 * @returns {string[]} Literal dependency IDs; unresolved expressions throw.
 */
function parseNeeds(property) {
    if (!property) return [];
    const values=[];
    const first=property.split('\n')[0].replace(/^\s*needs:\s*/,'').trim();
    if (first) {
        const scalar=first.replace(/^\[/,'').replace(/\]$/,'');
        for (const value of scalar.split(',')) {
            const name=value.trim().replace(/^['"]|['"]$/g,'');
            if (!/^[A-Za-z0-9_-]+$/.test(name)) throw new Error('BLOCKED dynamic or malformed workflow needs expression.');
            values.push(name);
        }
    }
    for (const line of property.split('\n').slice(1)) {
        const match=/^\s+-\s*([A-Za-z0-9_-]+)\s*$/.exec(line);
        if (match) values.push(match[1]);
        else if (line.trim() && !/^\s*#/.test(line)) throw new Error('BLOCKED malformed workflow needs list.');
    }
    return [...new Set(values)];
}

/** Prove whether a producer job is excluded when log capacity input selects the independent capacity path.
 * @param {string} name Job identifier under review.
 * @param {Map<string,string>} jobs Complete producer job blocks.
 * @param {Set<string>} visiting Dependency recursion stack.
 * @returns {boolean} True only for explicit capacity exclusion or default-success inheritance from an excluded job.
 */
function excludedDuringCapacity(name,jobs,visiting=new Set()) {
    if (visiting.has(name)) throw new Error('BLOCKED cyclic workflow job dependency.');
    const block=jobs.get(name);
    if (!block) throw new Error('BLOCKED workflow dependency is missing: '+name);
    const properties=jobProperties(block);
    const condition=properties.get('if') ?? '';
    if (hasConjunctiveAtom(condition,/^inputs\.log_capacity\s*==\s*['"]{2}$/)) return true;
    // Implicit success gates a skipped dependency only for expressions with no
    // status functions. Admit simple input conditions and retain all others.
    const atoms=condition ? conjunctionAtoms(condition) : [];
    if (!atoms || !atoms.every(atom=>/^(?:!?inputs\.[A-Za-z_][A-Za-z0-9_]*|(?:inputs|github)\.[A-Za-z_][A-Za-z0-9_]*\s*(?:==|!=)\s*'[^']*')$/.test(atom))) {
        return false;
    }
    const dependencies=parseNeeds(properties.get('needs'));
    if (!dependencies.length) return false;
    const next=new Set(visiting);next.add(name);
    return dependencies.some(dependency=>excludedDuringCapacity(dependency,jobs,next));
}

/** Collect literal repository files executed by selected workflow shell lines.
 * @param {string} sourceText Concatenated complete selected job blocks.
 * @returns {Set<string>} Paths executed directly, or throws for computed repository paths.
 */
function executedWorkflowFiles(sourceText) {
    const files=new Set();
    const literalEntry=/^(?:(?:\.\/)|(?:\$\{(?:authority|trusted_root)\}\/))?((?:\.github\/scripts|scripts|tests)\/[A-Za-z0-9_./-]+\.(?:mjs|js|php))$/;
    const direct=/^\s*(?:-\s+)?(?:run:\s*)?(?:(?:if|then|else|elif|do)\s+)?(?:(?:command|exec|env|time)\s+)*(?:[A-Za-z_][A-Za-z0-9_]*=(?:\S+|"[^"]*"|'[^']*')\s+)*(node|php(?:[0-9]+(?:\.[0-9]+)*)?|python(?:[0-9]+(?:\.[0-9]+)*)?|bash|sh|source|\.)\s+(.+)$/;
    const substitution=/\$\(\s*(node|php(?:[0-9]+(?:\.[0-9]+)*)?|python(?:[0-9]+(?:\.[0-9]+)*)?|bash|sh|source|\.)\s+([^)]*)\)/g;
    const inspect=(head,args,line)=>{
        const normalizedHead=head.toLowerCase();
        const inline=normalizedHead.startsWith('php') && /^\s*-r\s+(['"])echo PHP_VERSION;\1\s*$/.test(args)
            || normalizedHead.startsWith('python') && /^\s*-m\s+pip(?:\s|$)/.test(args)
            || normalizedHead.startsWith('python') && /^\s*-\s+<<'PY'\s*$/.test(args)
            || normalizedHead==='node' && /^\s*--input-type=module\s+(?:<<'NODE'\s*$|-(?:\s|$))/.test(args);
        if (inline) return;
        if (normalizedHead==='source' && /^\s*=/.test(args)) return;
        const operand=/^\s*(?:"([^"]+)"|'([^']+)'|([^\s]+))/.exec(args);
        const matched=literalEntry.exec(operand?.[1] ?? operand?.[2] ?? operand?.[3] ?? '');
        if (!matched) throw new Error('BLOCKED computed repository executable path in workflow command at '+line+'.');
        const path=posix.normalize(matched[1]);
        if (path!==matched[1]) throw new Error('BLOCKED noncanonical workflow executable path at '+line+'.');
        files.add(path);
    };
    const lines=sourceText.split('\n');
    for (let index=0;index<lines.length;index++) {
        const match=direct.exec(lines[index]);
        if (match) inspect(match[1],match[2],index+1);
        for (const nested of lines[index].matchAll(substitution)) inspect(nested[1],nested[2],index+1);
    }
    for (const match of sourceText.matchAll(/(?<![?.\w$])(spawnSync|spawn|execSync|execFileSync|execFile|exec|fork)\s*\(/g)) {
        const head=/^\s*(['"])([^'"]+)\1\s*,/.exec(sourceText.slice(match.index+match[0].length));
        if (match[1]==='spawnSync' && head && ['gh','git'].includes(head[2])) continue;
        throw new Error('BLOCKED workflow inline process launch is not a fixed trusted transport.');
    }
    for (const match of sourceText.matchAll(/\b(?:include|include_once|require|require_once)\b\s*(?:\(\s*)?/g)) {
        const operand=sourceText.slice(match.index+match[0].length);
        if (/^(['"])(?:\.\.?\/)?(?:\.github\/scripts|scripts|tests)\//.test(operand)) continue;
        if (/^\$|^\{|^\(/.test(operand)) {
            throw new Error('BLOCKED computed PHP include in a trusted workflow job body.');
        }
    }
    if (/\bnew\s+Function\s*\(|\beval\s*\(/.test(sourceText)) {
        throw new Error('BLOCKED dynamic code evaluation in a trusted workflow job body.');
    }
    return files;
}

/** Prove that the frozen plan comparator selects the installed authority instead of its bootstrap test.
 * @param {string} sourceText Complete selected workflow blocks.
 * @param {function(string):boolean} authorityHas Whether a regular file exists in the immutable authority tree.
 * @returns {string} Text for import discovery with the proved unreachable invocation omitted.
 */
function installedPlanAuthority(sourceText,authorityHas) {
    const admission='.github/scripts/runtime-plan-admission.mjs';
    const legacy='tests/runtime_plan_ratchet_test.php';
    if (!authorityHas(admission)) return sourceText;
    const lines=sourceText.split('\n');
    const guard=lines.findIndex((line,index)=>line.trim()==='if [[ -f "${authority}/'+admission+'" ]]; then'
        && lines[index-1]?.trim()==='git archive "${DEVELOP_SHA}" | tar -x -C "${authority}"');
    if (guard<0) return sourceText;
    const indent=lines[guard].match(/^\s*/)[0];
    const binding=lines.findLastIndex((line,index)=>index<guard && line.trim().startsWith('authority='));
    const prelude=[
        'set -euo pipefail',
        'authority="${RUNNER_TEMP}/runtime-plan-authority"',
        'mkdir -p "${authority}"',
        "review_path=''",
        'if [[ -n "${RUNTIME_PLAN_REVIEW}" ]]; then',
        'review_path="${RUNNER_TEMP}/runtime-plan-review.json"',
        'printf \'%s\' "${RUNTIME_PLAN_REVIEW}" > "${review_path}"',
        'fi',
        'git archive "${DEVELOP_SHA}" | tar -x -C "${authority}"',
    ];
    if (binding<1 || lines.slice(binding-1,guard).map(line=>line.trim()).join('\n')!==prelude.join('\n')) return sourceText;
    const alternative=lines.indexOf(indent+'else',guard+1);
    const conditionalEnd=lines.indexOf(indent+'fi',guard+1);
    if (alternative<0 || conditionalEnd<=alternative || lines[alternative-1]?.trim()!=='NODE'
        || lines[conditionalEnd-1]?.trim()!=='NODE') return sourceText;
    const calls=lines.flatMap((line,index)=>line.includes(legacy) ? [index] : []);
    const invocation=calls[0];
    if (calls.length!==1 || invocation<=alternative || invocation>=conditionalEnd
        || lines[invocation].trim()!=='php "${authority}/'+legacy+'"') return sourceText;
    lines[invocation]='';
    return lines.join('\n');
}

/** Parse a conservative AND-only expression into literal top-level conjuncts.
 * @param {string} expression Exact workflow `if` property.
 * @returns {string[]|null} Conjuncts, or null when grouping, disjunction or multiline syntax is present.
 */
function conjunctionAtoms(expression) {
    if (!expression || expression.includes('\n') || expression.includes('||')) return null;
    const normalized=expression.replace(/^\s*if:\s*/,'').replace(/^\$\{\{\s*/,'').replace(/\s*\}\}\s*$/,'')
        .replace(/\b(always|success|failure|cancelled)\s*\(\s*\)/g,'$1').trim();
    if (!normalized || /[()]/.test(normalized)) return null;
    return normalized.split(/\s+&&\s+/).map(atom=>atom.trim());
}

/** Require one unnegated exact atom in an AND-only workflow expression.
 * @param {string} expression Workflow if property.
 * @param {RegExp} atomPattern Exact permitted atom pattern.
 * @returns {boolean} True only when the atom independently constrains the expression.
 */
function hasConjunctiveAtom(expression,atomPattern) {
    const atoms=conjunctionAtoms(expression);
    return Boolean(atoms?.some(atom=>atomPattern.test(atom)));
}

/** Find references that could expose provider credentials or privileged contexts.
 * @param {string} block Complete changed job block.
 * @returns {string[]} Sorted sensitive references.
 */
function sensitiveContextReferences(block) {
    const references=[];
    for (const match of block.matchAll(/\$\{\{\s*([^}]+?)\s*\}\}/g)) {
        const expression=match[1];
        for (const ref of expression.matchAll(/\b(?:secrets\.[A-Za-z_][A-Za-z0-9_]*|github\.token)\b/g)) {
            references.push(ref[0]);
        }
    }
    return references.sort();
}

/** Require the effective workflow/job permissions to be explicit and read-only.
 * @param {string|undefined} permissions Job permissions or inherited workflow permissions.
 * @returns {boolean} True only when explicit permissions contain no write grant.
 */
function readOnlyPermissions(permissions) {
    return Boolean(permissions) && !/\b(?:write|write-all)\b/.test(permissions);
}

/** Bind admission/authority on every producer job, including jobs omitted from the workload projection.
 * @param {Map<string,string>} jobs Complete producer job map.
 * @returns {{excluded:Array<[string,unknown]>,active:Array<[string,string]>}} Admission proof and complete potentially active jobs.
 */
function producerJobAdmission(jobs) {
    const excluded=[],active=[];
    for (const [name,block] of jobs) {
        if (PRODUCER_JOBS.includes(name)) continue;
        if (excludedDuringCapacity(name,jobs)) {
            const properties=jobProperties(block);
            excluded.push([name,Object.fromEntries(['if','needs','permissions','outputs','continue-on-error','environment','concurrency']
                .map(key=>[key,properties.get(key) ?? null]))]);
        } else {
            active.push([name,block]);
        }
    }
    return {excluded,active};
}

/** Prove changed workflow deltas stay independent of qualification authorities.
 * @param {string} path Exact reviewed standalone workflow path.
 * @param {string} before Immutable prior workflow bytes.
 * @param {string} after Immutable target workflow bytes.
 * @returns {boolean} True only for unchanged workflow authority with changed read-only or exact dispatch/Pages job bodies.
 */
export function independentWorkflowChange(path,before,after) {
    if (!['.github/workflows/project-website.yml','.github/workflows/release-retirement.yml'].includes(path)) return false;
    const oldRoots=topLevelBlocks(before),newRoots=topLevelBlocks(after);
    for (const root of ['name','on','jobs']) {
        if (!oldRoots.has(root) || !newRoots.has(root)) return false;
    }
    for (const root of GLOBAL_ROOTS.filter(root=>root!=='jobs')) {
        if ((oldRoots.get(root) ?? null)!==(newRoots.get(root) ?? null)) return false;
    }
    const triggers=oldRoots.get('on');
    if (/^\s+(?:workflow_call|workflow_run):/m.test(triggers)) return false;
    const oldJobs=parseJobs(oldRoots.get('jobs')),newJobs=parseJobs(newRoots.get('jobs'));
    if (oldJobs.size!==newJobs.size || [...oldJobs.keys()].some(name=>!newJobs.has(name))) return false;
    for (const [name,oldBlock] of oldJobs) {
        const newBlock=newJobs.get(name);
        if (oldBlock===newBlock) continue;
        const oldProperties=jobProperties(oldBlock),newProperties=jobProperties(newBlock);
        const authorityKeys=['if','needs','permissions','outputs','continue-on-error','environment','concurrency'];
        if (authorityKeys.some(key=>(oldProperties.get(key) ?? null)!==(newProperties.get(key) ?? null))) return false;
        const oldPermission=oldProperties.get('permissions') ?? oldRoots.get('permissions');
        const newPermission=newProperties.get('permissions') ?? newRoots.get('permissions');
        if (JSON.stringify(sensitiveContextReferences(oldBlock))
            !==JSON.stringify(sensitiveContextReferences(newBlock))) return false;
        const oldWrites=/\bwrite\b/.test(oldPermission ?? ''),newWrites=/\bwrite\b/.test(newPermission ?? '');
        if (!oldWrites && !newWrites) {
            if (!readOnlyPermissions(oldPermission) || !readOnlyPermissions(newPermission)) return false;
            continue;
        }
        if (path==='.github/workflows/project-website.yml' && name==='deploy'
            && pagesOnlyJob(oldBlock,oldProperties) && pagesOnlyJob(newBlock,newProperties)) continue;
        if (path==='.github/workflows/project-website.yml' && name==='refresh-main'
            && dispatchOnlyWebsiteJob(oldBlock,oldProperties) && dispatchOnlyWebsiteJob(newBlock,newProperties)) continue;
        return false;
    }
    return true;
}

/** Prove a website dispatch job can only request a fresh main-owned website workflow run.
 * @param {string} block Complete job block.
 * @param {Map<string,string>} properties Exact job authority properties.
 * @returns {boolean} True only for the fixed release event, scoped action write and allowlisted steps.
 */
function dispatchOnlyWebsiteJob(block,properties) {
    const condition=properties.get('if') ?? '';
    const permissions=properties.get('permissions') ?? '';
    const runs=[...block.matchAll(/^\s+run:\s*(.*?)\s*$/gm)].map(match=>match[1]);
    const uses=[...block.matchAll(/^\s+uses:\s*([^\s]+)\s*$/gm)].map(match=>match[1]);
    const writes=[...permissions.matchAll(/^\s*([A-Za-z0-9_-]+):\s*write\s*$/gm)].map(match=>match[1]);
    return hasConjunctiveAtom(condition,/^github\.event_name\s*==\s*['"]release['"]$/)
        && writes.length===1 && writes[0]==='actions'
        && runs.length===1 && runs[0]==='node .github/scripts/project-website-dispatch.mjs'
        && uses.every(use=>/^actions\/(?:checkout|setup-node)@/.test(use));
}

/** Prove an explicitly main-only Pages deployment job retains only Pages publication authority.
 * @param {string} block Complete job block.
 * @param {Map<string,string>} properties Exact job authority properties.
 * @returns {boolean} True only for the named Pages environment and main ref guard.
 */
function pagesOnlyJob(block,properties) {
    const condition=properties.get('if') ?? '';
    const permissions=properties.get('permissions') ?? '';
    const environment=properties.get('environment') ?? '';
    const writes=[...permissions.matchAll(/^\s*([A-Za-z0-9_-]+):\s*write\s*$/gm)].map(match=>match[1]).sort();
    return hasConjunctiveAtom(condition,/^github\.ref\s*==\s*['"]refs\/heads\/main['"]$/)
        && JSON.stringify(writes)===JSON.stringify(['id-token','pages'])
        && /name:\s*github-pages/.test(environment)
        && /actions\/deploy-pages@/.test(block);
}

/** Produce a conservative structural projection for a capacity producer workflow.
 * @param {string} source Immutable workflow bytes.
 * @returns {unknown} Canonical capacity trigger and job effects.
 */
function producerProjection(source) {
    const blocks=topLevelBlocks(source);
    for (const root of ['name','on','jobs']) if (!blocks.has(root)) throw new Error('BLOCKED missing top-level workflow root '+root+'.');
    const jobs=blocks.get('jobs');
    const allJobs=parseJobs(jobs);
    const selected=namedJobs(jobs,PRODUCER_JOBS);
    const admission=producerJobAdmission(allJobs);
    return {global:GLOBAL_ROOTS.filter(root=>root!=='jobs').map(root=>blocks.get(root) ?? null),
        capacityJobs:selected,admission};
}

/** Produce a conservative structural projection for the integration authority path.
 * @param {string} source Immutable workflow bytes.
 * @returns {unknown} Capacity issuer, staging, receipt and publication effects.
 */
function integrationProjection(source) {
    const blocks=topLevelBlocks(source);
    for (const root of ['name','on','jobs']) if (!blocks.has(root)) throw new Error('BLOCKED missing top-level workflow root '+root+'.');
    const jobs=blocks.get('jobs');
    const allJobs=parseJobs(jobs);
    const selected=namedJobs(jobs,[...INTEGRATION_REQUIRED_JOBS,...INTEGRATION_OPTIONAL_JOBS],INTEGRATION_OPTIONAL_JOBS);
    const selectedIds=new Set([...INTEGRATION_REQUIRED_JOBS,...INTEGRATION_OPTIONAL_JOBS]);
    const omitted=[...allJobs].filter(([name])=>!selectedIds.has(name)).map(([name,block])=>{
        if (['issue-445-winapp','integration-diagnostics'].includes(name)) return [name,{active:block}];
        const properties=jobProperties(block);
        return [name,{admission:Object.fromEntries(['if','needs','permissions','outputs','continue-on-error',
            'environment','concurrency'].map(key=>[key,properties.get(key) ?? null]))}];
    });
    return {global:GLOBAL_ROOTS.filter(root=>root!=='jobs').map(root=>blocks.get(root) ?? null),jobs:selected,omitted};
}

/** Hash canonical per-workflow owner projections while leaving disjoint job edits independent.
 * @param {string} path Capacity workflow path.
 * @param {string} source Immutable workflow bytes.
 * @returns {string} Algorithm-qualified SHA-256 projection digest.
 */
export function capacityWorkflowProjection(path,source) {
    const projection=path==='.github/workflows/gallery-workflows.yml'
        ? producerProjection(source)
        : path==='.github/workflows/develop-integration.yml'
            ? integrationProjection(source)
            : null;
    if (!projection) throw new Error('BLOCKED unregistered capacity workflow path '+path+'.');
    const canonical=JSON.stringify(projection);
    return 'sha256:'+createHash('sha256').update(canonical).digest('hex');
}

/** Resolve literal repository script files launched or imported by trusted capacity workflow job bodies.
 * @param {string} path Capacity workflow path.
 * @param {string} source Immutable workflow bytes.
 * @param {function(string):boolean} [authorityHas=()=>false] Whether the immutable authority contains a regular source path.
 * @returns {string[]} Sorted repository-relative module/script paths reached directly from admitted job bodies.
 */
export function capacityWorkflowImports(path,source,authorityHas=()=>false) {
    const projection=path==='.github/workflows/gallery-workflows.yml'
        ? producerProjection(source)
        : path==='.github/workflows/develop-integration.yml'
            ? integrationProjection(source)
            : null;
    if (!projection) throw new Error('BLOCKED unregistered capacity workflow path '+path+'.');
    const texts=[];
    const collect=value=>{
        if (typeof value==='string') texts.push(value);
        else if (Array.isArray(value)) value.forEach(collect);
        else if (value && typeof value==='object') Object.values(value).forEach(collect);
    };
    collect(projection);
    const sourceText=installedPlanAuthority(texts.join('\n'),authorityHas);
    const executed=executedWorkflowFiles(sourceText);
    for (const match of sourceText.matchAll(/\b(?:import|require)\s*\(\s*/g)) {
        const operand=/^(['"])([^'"\n]+)\1\s*\)/.exec(sourceText.slice(match.index+match[0].length));
        if (!operand) {
            const trustedJoin=/^import\s*\(\s*pathToFileURL\(\s*join\(\s*[A-Za-z_$][A-Za-z0-9_$]*\s*,\s*(['"])((?:\.\/)?(?:\.github\/scripts|scripts)\/[A-Za-z0-9_./-]+\.(?:mjs|js|php))\1\s*\)\s*\)\.href\s*\)/
                .test(sourceText.slice(match.index));
            if (trustedJoin) continue;
            throw new Error('BLOCKED computed module import in a trusted workflow job body.');
        }
        if (!/^\.?\/?(?:\.\.\/|\.\/|\.github\/scripts\/|scripts\/)/.test(operand[2])) continue;
    }
    const inputs=new Set(executed);
    const relativeModule=/\b(?:from\s*|import\s*\(\s*|require\s*\(\s*|import\s+)['"](\.{1,2}\/[^'"\n]+)['"]/g;
    for (const match of sourceText.matchAll(relativeModule)) {
        const normalized=posix.normalize(match[1]);
        if (normalized==='..' || normalized.startsWith('../') || normalized.startsWith('/')) {
            throw new Error('BLOCKED workflow import escapes the repository root.');
        }
        if (/\.(?:mjs|js|php|json)$/.test(normalized)) inputs.add(normalized);
    }
    const literalPath=/(?:\.\/)?((?:\.github\/scripts|scripts|tests)\/[A-Za-z0-9_./-]+\.(?:mjs|js|php|json))(?![A-Za-z0-9_.-])/g;
    for (const match of sourceText.matchAll(literalPath)) {
        const normalized=posix.normalize(match[1]);
        if (normalized.startsWith('../') || normalized.startsWith('/')) {
            throw new Error('BLOCKED workflow script path escapes the repository root.');
        }
        inputs.add(normalized);
    }
    return [...inputs].sort();
}
