/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-fixture-inputs.mjs
 * Module Type: Protected Capacity Dependency Policy
 * Purpose: Bound the disposable fixture's executable HTTP router prefix.
 * Responsibilities:
 *   - Bind the capacity launcher's selected PHP suite and HTTP startup probe
 *   - Verify the router returns the fixture identity before application dispatch
 *   - Keep unknown fixture operations conservative
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/** Source token with its exact text range in decoded PHP source.
 * @typedef {{value:string,start:number,end:number}} PhpToken
 */
/** Bounded disposable HTTP router execution source with provenance.
 * @typedef {{path:string,source:string,evidence:string[],children:string[]}} FixtureRouterPrefix
 */
/** Default fixture support paths selected by the exact launcher and PHP process proofs.
 * Type: readonly string[]. Units: Git paths. Scope: disposable capacity setup.
 * Consumers: capacityFixtureSupportPaths and capacityFixtureRouterPrefix.
 * Rationale: retain the seed and router bytes even when executable router scope is unresolved.
 */
const FIXTURE_SUPPORT=Object.freeze([
    'tests/support/gallery_workflow_fixture.php',
    'tests/support/gallery_workflow_seed.php',
    'tests/support/gallery_workflow_router.php',
]);

/** Locate a unique exact token sequence in immutable source.
 * @param {string[]} source Complete PHP token values.
 * @param {string[]} sequence Required literal code tokens.
 * @returns {number} Unique start index, or -1 for no match or ambiguity.
 */
function exactSequence(source,sequence) {
    let found=-1;
    for (let index=source.indexOf(sequence[0]);index>=0;index=source.indexOf(sequence[0],index+1)) {
        if (!sequence.every((token,offset)=>source[index+offset]===token)) continue;
        if (found>=0) return -1;
        found=index;
    }
    return found;
}

/** Bind the support files of the launcher even when its router scope is open.
 * @param {function(string):(?string)} read Immutable regular source reader.
 * @param {function(string):(?PhpToken[])} tokenize Bounded PHP tokenizer used by the runtime graph.
 * @returns {readonly string[]} Disposable support paths when the launcher's fixture import is present.
 */
export function capacityFixtureSupportPaths(read,tokenize) {
    const source=read('scripts/gallery_workflow_run.php');
    const tokens=source===null ? null : tokenize(source)?.map(token=>token.value);
    if (!tokens || exactSequence(tokens,['require_once','__DIR__','.',"'/../"+FIXTURE_SUPPORT[0]+"'",';'])<0) return [];
    return FIXTURE_SUPPORT;
}

/** Locate the close of a token-delimited PHP block.
 * @param {string[]} source Complete PHP token values.
 * @param {number} open Index of the opening brace.
 * @returns {number} Index of the closing brace, or -1 for unsupported input.
 */
function blockEnd(source,open) {
    if (source[open]!=='{') return -1;
    let depth=0;
    for (let index=open;index<source.length;index++) {
        if (source[index]==='{') depth++;
        if (source[index]==='}' && --depth===0) return index;
    }
    return -1;
}

/** Require matched statements to occur directly in the same PHP block.
 * @param {string[]} source Complete PHP token values for a containing block.
 * @param {number[]} positions Start indexes of the statements in source order.
 * @param {number} level Required nesting depth within the supplied tokens.
 * @returns {boolean} Whether the matched statements execute in that direct scope.
 */
function directStatements(source,positions,level) {
    let depth=0,position=0;
    for (let index=0;index<source.length && position<positions.length;index++) {
        if (index===positions[position]) {
            if (depth!==level) return false;
            position++;
        }
        if (source[index]==='{') depth++;
        if (source[index]==='}') depth--;
    }
    return position===positions.length;
}

/** Test for additional HTTP destinations or an alternate fixture launch.
 * @param {string[]} source Tokens in the admitted launcher or fixture workload.
 * @returns {boolean} Whether the source could address a path beyond the verified startup probe.
 */
function additionalFixtureRequests(source) {
    return source.some((token,index)=>{
        const name=token.toLowerCase();
        if (source[index-1]==='->') {
            if (name==='start') return source[index+1]!=='(' || source[index+2]!==')';
            if (['url','request','sendrequest'].includes(name)) return true;
        }
        return /^(?:curl_[a-z_]+|fsockopen|pfsockopen|stream_socket_client|socket_connect|soapclient)$/.test(name)
            || /^['"](?:https?:|tcp:|ssl:|ftp:|data:)/i.test(token)
            || /endpoint\.json|GALLERY_WORKFLOW_ENDPOINT/.test(token);
    });
}

/** Ensure the selected capacity mode, suite and fixture object cannot escape their bindings.
 * @param {string[]} source Launcher tokens in the selected execution path.
 * @param {function(string):string[]} tokens Tokenize trusted literal proof expressions.
 * @returns {boolean} Whether all selector and fixture uses remain bounded.
 */
function confinedFixtureSelection(source,tokens) {
    const mode=exactSequence(source,tokens("$mode = (string) ($argv[1] ?? '');"));
    const capacity=exactSequence(source,tokens('$capacitySuite = match ($mode) {'));
    const suite=exactSequence(source,tokens("$suite = $capacitySuite ?? 'php-regression';"));
    const initial=exactSequence(source,tokens('$fixture = null;'));
    const fixture=exactSequence(source,tokens('$fixture = new Fixture(dirname(__DIR__), getenv());'));
    if ([mode,capacity,suite,initial,fixture].some(index=>index<0)) return false;
    for (let index=0;index<source.length-1;index++) {
        if (source[index]!=='$') continue;
        const name=source[index+1],previous=source[index-1],next=source[index+2];
        if (['$','{'].includes(name) || previous==='&') return false;
        if (name==='mode' && index!==mode
            && !(next==='===' && source[index+3]==="'--route-probes'")
            && !(previous==='(' && ['in_array','match'].includes(source[index-2]))) return false;
        if (name==='capacitySuite' && index!==capacity && next!=='??'
            && !(source[index+3]==='null' && ['===','!=='].includes(next))) return false;
        if (name==='suite' && index!==suite && previous!=='.') return false;
        if (name==='fixture' && ![initial,fixture].includes(index)
            && !(next==='->' && ['start','run','close'].includes(source[index+3]))
            && !(previous==='(' && source[index-2]==='if' && next===')')) return false;
    }
    return exactSequence(source,tokens('$fixture->start();'))>=0
        && source.filter((token,index)=>token==='run' && source[index-1]==='->').length===1
        && !source.some(token=>['eval','extract','class_alias'].includes(token));
}

/** Project the exact directly invoked disposable capacity launcher arm.
 * @param {string[]} source Launcher PHP token values.
 * @param {function(string):string[]} tokens Tokenize a trusted literal proof expression.
 * @returns {boolean} Whether the launcher starts the default fixture and selects only the capacity suite.
 */
function capacityLauncher(source,tokens) {
    const admission=tokens([
        "$mode = (string) ($argv[1] ?? '');",
        '$capacitySuite = match ($mode) {',
        "'--log-capacity=archive' => 'log-archive-capacity',",
        "'--log-capacity=export' => 'log-export-capacity',",
        'default => null,',
        '};',
    ].join('\n'));
    const start=tokens([
        '$fixture = new Fixture(dirname(__DIR__), getenv());',
        "$stage = 'provisioning';",
        '$fixture->start();',
    ].join('\n'));
    const entry=exactSequence(source,admission),provision=exactSequence(source,start);
    if (entry<0 || provision<entry) return false;
    const guards=[
        "if ($mode === '--development') {",
        "elseif ($mode === '--route-probes') {",
        "elseif ($mode === '--audit-gallery-request') {",
        "elseif ($mode === '--audit-php-regression' || $capacitySuite !== null) {",
    ];
    const chain=exactSequence(source,tokens(guards[0]));
    if (chain<provision || !directStatements(source,[entry,provision,chain],1)) return false;
    let cursor=chain;
    let selected=[];
    for (const guard of guards) {
        const condition=tokens(guard);
        if (!condition.every((token,index)=>source[cursor+index]===token)) return false;
        const open=cursor+condition.length-1,close=blockEnd(source,open);
        if (close<0) return false;
        selected=source.slice(open+1,close);
        cursor=close+1;
    }
    if (source[cursor]!=='else') return false;
    const end=blockEnd(source,cursor+1);
    const launch=tokens("$fixture->run([PHP_BINARY, __DIR__ . '/audit.php', '--suite=' . $suite],"
        +' GALLERY_WORKFLOW_CENTRAL_AUDIT_TIMEOUT_SECONDS, $stage,);');
    const active=[...source.slice(0,chain),...selected,...source.slice(end+1)];
    return end>cursor && exactSequence(selected,launch)>=0
        && exactSequence(selected,tokens("$suite = $capacitySuite ?? 'php-regression';"))>=0
        && confinedFixtureSelection(active,tokens) && !additionalFixtureRequests(active);
}

/** Verify the fixture's single loopback HTTP request and its unchanged destination.
 * @param {string[]} fixture Complete disposable fixture PHP token values.
 * @param {function(string):string[]} tokens Tokenize a trusted literal proof expression.
 * @returns {boolean} Whether the fixture starts and probes its fixed router and process.
 */
function fixtureHealthProbe(fixture,tokens) {
    const signatures=[
        {tokens:tokens('public function start(array $phpOptions = [], ?string $routerSource = null,): void {'),
            routerSource:true},
        {tokens:tokens('public function start(array $phpOptions = []): void {'),routerSource:false},
    ];
    const matches=signatures.map(signature=>({
        ...signature,declaration:exactSequence(fixture,signature.tokens),
    })).filter(signature=>signature.declaration>=0);
    if (matches.length!==1) return false;
    const {tokens:signature,routerSource,declaration}=matches[0];
    const open=declaration+signature.length-1,close=blockEnd(fixture,open);
    if (close<0) return false;
    const source=fixture.slice(open+1,close);
    const url=exactSequence(source,tokens("$this->url = 'http://127.0.0.1:' . $port;"));
    const router=routerSource ? exactSequence(source,tokens([
        '$selectedRouter = $routerSource ?? (',
        "    $this->source . '/tests/support/gallery_workflow_router.php'",
        ');',
        '$resolvedRouter = realpath($selectedRouter);',
    ].join('\n'))) : exactSequence(source,tokens(
        "copy($this->source . '/tests/support/gallery_workflow_router.php', $this->directory . '/router.php',);",
    ));
    const copy=routerSource
        ? exactSequence(source,tokens("copy($resolvedRouter, $this->directory . '/router.php');"))
        : router;
    const seed=exactSequence(source,tokens([
        '$this->run([',
        "    PHP_BINARY, $this->source . '/tests/support/gallery_workflow_seed.php',",
        '    $this->directory, $this->token,',
        "], 120, 'migration and seed', true,);",
    ].join('\n')));
    const serve=exactSequence(source,tokens([
        '$this->httpProcess = proc_open([',
        "    PHP_BINARY, ...$phpOptions, '-d', 'display_errors=0', '-d', 'log_errors=1',",
        "    '-d', 'session.save_path=' . $this->directory . '/sessions',",
        "    '-d', 'disable_functions=mail', '-S', '127.0.0.1:' . $port, '-t',",
        "    $this->directory . '/public', $this->directory . '/router.php',",
        '], [',
        "    0 => ['pipe', 'r'],",
        "    1 => ['file', $this->directory . '/http.log', 'a'],",
        "    2 => ['file', $this->directory . '/http.log', 'a'],",
        "], $pipes, $this->directory, $this->environment(), ['bypass_shell' => true],);",
    ].join('\n')));
    const readiness=exactSequence(source,tokens([
        "$socket = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1,);",
        'if ($socket) { fclose($socket); $ready = true; break; }',
    ].join('\n')));
    const probe=exactSequence(source,tokens([
        "$probe = curl_init($this->url . '/__workflow_' . $this->token . '/health',);",
        'curl_setopt_array($probe, [',
        '    CURLOPT_RETURNTRANSFER => true,',
        '    CURLOPT_TIMEOUT => 5,',
        "    CURLOPT_PROXY => '',",
        ']);',
        '$identity = curl_exec($probe);',
        'unset($probe);',
    ].join('\n')));
    const requiredStatements=routerSource
        ? [url,seed,router,copy,serve,probe] : [url,seed,router,serve,probe];
    if (url<0 || readiness<serve || readiness>probe
        || !directStatements(source,requiredStatements,0)) return false;
    const uses=source.filter(token=>/^(?:curl_[a-z_]+|fsockopen|pfsockopen|stream_socket_client|socket_connect|soapclient)$/i.test(token));
    return uses.join('|')==='fsockopen|curl_init|curl_setopt_array|curl_exec'
        && source.filter(token=>token==='phpOptions').length===1
        && source.filter(token=>token==='socket').length===3
        && source.filter(token=>token==='proc_open').length===1
        && source.filter(token=>token==='copy').length===3
        && source.filter((token,index)=>token==='url' && source[index-1]==='->').length===4
        && source.filter(token=>token==='selectedRouter').length===(routerSource?3:0)
        && source.filter(token=>token==='resolvedRouter').length===(routerSource?4:0)
        && source.filter(token=>token==='routerSource').length===(routerSource?1:0);
}

/** Prove which fixture router bytes execute for the selected capacity workloads.
 * @param {function(string):(?string)} read Immutable regular source reader.
 * @param {Set<string>} roots Selected workload PHP entrypoint paths.
 * @param {function(string):(?PhpToken[])} tokenize Bounded PHP tokenizer used by the runtime graph.
 * @param {Set<string>} [testPaths=roots] Complete selected test dependency paths.
 * @returns {FixtureRouterPrefix|null} Source prefix with proven return boundary, or unresolved scope.
 */
export function capacityFixtureRouterPrefix(read,roots,tokenize,testPaths=roots) {
    const [fixture,seed,path]=FIXTURE_SUPPORT;
    const router=read(path);
    if (router===null || !roots.size) return null;
    const values=source=>tokenize(source)?.map(token=>token.value) ?? [];
    const tokens=expression=>values('<?php\n'+expression);
    if (!capacityLauncher(values(read('scripts/gallery_workflow_run.php')),tokens)
        || !fixtureHealthProbe(values(read(fixture)),tokens)) return null;
    for (const root of new Set([...roots,...testPaths,seed])) {
        if (root===fixture || root===path || !root.startsWith('tests/')) continue;
        if (/\.[cm]?js$/.test(root)) return null;
        if (!root.endsWith('.php')) continue;
        const source=values(read(root));
        if (!source.length || additionalFixtureRequests(source)) return null;
    }
    const expected=tokens([
        'declare(strict_types=1);',
        "$token = (string) getenv('GALLERY_WORKFLOW_TOKEN');",
        "if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'",
        "    || !preg_match('/^[a-f0-9]{24}$/D', $token)",
        "    || !hash_equals($token, (string) @file_get_contents(__DIR__ . '/.workflow-owner'),)",
        ') { http_response_code(403); exit(); }',
        "$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);",
        "if ($path === '/__workflow_' . $token . '/health') {",
        "    header('Content-Type: text/plain'); echo $token; return;",
        '}',
    ].join('\n'));
    const actual=tokenize(router);
    if (!actual || !expected.length || !expected.every((token,index)=>actual[index]?.value===token)) return null;
    const children=[...FIXTURE_SUPPORT];
    if (children.some(child=>read(child)===null)) return null;
    return {path,source:router.slice(0,actual[expected.length-1].end),children,evidence:[
        'capacity launcher selects the central workload in a disposable PHP process',
        'the loopback startup request returns its fixture token before public HTTP dispatch',
        'complete router bytes remain in the workload input identity',
    ]};
}
