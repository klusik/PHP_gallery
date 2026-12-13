/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-migration-inputs.mjs
 * Module Type: Protected Capacity Dependency Policy
 * Purpose: Prove immutable origins of migration post-SQL callbacks.
 * Responsibilities:
 *   - Admit only literal migration definitions and local static callback closures
 *   - Bind callback execution to the complete migration source inventory
 *   - Reject dynamic migration definitions and callback escapes
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

import {
    isInlinePhpCallable,
    phpDispatchArguments,
} from './log-capacity-php-dispatch.mjs';

/**
 * Type: ReadonlyArray<string>
 * Units: Unqualified PHP function names.
 * Scope: Migration callback origin proof.
 * Consumers: Repair factory validation and direct invocation classification.
 * Rationale: The legacy invocation and current callback return share the same literal binding.
 */
const REPAIR_FACTORIES=Object.freeze([
    'gallery_public_path_repair_migration_definition',
    'database_maintenance_schema_repair_migration_definition',
]);

/**
 * Prove the selected migration callback comes from a literal local closure.
 * The caller proves that the inventory came from the fixed migration discovery
 * and definition loader. Every supplied source byte must stay in the owner
 * dependency identity.
 *
 * @param {Map<string,{content:string,owned:{units:Array<{symbol:string,kind:string,tokenStart:number,tokenEnd:number,bodyTokenStart:number}>}}>} entries Reached immutable PHP sources and owned scopes.
 * @param {Array<{from:string,fromSymbol:string|null,to:string,toSymbol:string,line:number,tokenIndex:number,kind:string}>} symbolEdges Resolved PHP call and load edges.
 * @param {function(string):(?Array<{value:string,start:number,end:number}>)} tokenize Offset-preserving PHP tokenizer.
 * @returns {function(string,{name:string,tokenIndex:number},?object):(false|{evidence:string[]})} Proof callback for one selected invocation.
 */
export function createCapacityMigrationProof(entries,symbolEdges,tokenize) {
    const migrationPrefix='database/migrations/';
    const callbackPaths=new Set();
    const evidence=[
        'migration definitions are literal SQL lists or literal statement/after maps with inline static callbacks',
    ];
    const allMigrationEntries=[...entries].filter(([path])=>
        path.startsWith(migrationPrefix)&&path.endsWith('.php'));
    if (!allMigrationEntries.length) return () => false;

    for (const [path,entry] of allMigrationEntries) {
        const tokens=entry && tokenize(entry.content);
        if (!tokens || !migrationDefinition(tokens,path,callbackPaths)) return () => false;
    }
    const repairPath='app/migration_repairs.php';
    const repair=entries.get(repairPath);
    const repairTokens=repair && tokenize(repair.content);
    const verifiedRepair=Boolean(repairTokens && repairFactoryDefinitions(repairTokens));
    if (callbackPaths.has(repairPath) && !verifiedRepair) {
        return () => false;
    }

    return (path,call,unit) => {
        if (verifiedRepair && path===repairPath && call.name==='repair'
            && REPAIR_FACTORIES.some(name=>unit?.symbol.toLowerCase()===`gallery\\core\\${name}`)
            && repairTokens.slice(call.tokenIndex,call.tokenIndex+6)
                .map(token=>token.value).join(' ')==='$ repair ( $ legacyPdo )') {
            return {evidence:['the reached legacy migration repair calls its single local static closure']};
        }
        const loaderPath='app/migration_definitions.php';
        if (path===loaderPath && call.name==='migration-after-observer'
            && unit?.symbol.toLowerCase()==='gallery\\core\\load_migration_definition') {
            const loader=entries.get(loaderPath);
            const tokens=loader && tokenize(loader.content);
            if (tokens && tokens.slice(call.tokenIndex,call.tokenIndex+5)
                .map(token=>token.value).join(' ')==='is_callable ( $ after )'
                && migrationLoader(tokens,loader.owned?.units,symbolEdges)) {
                return {evidence:['migration loader observes only null or a local static closure']};
            }
            return false;
        }
        if (path!=='app/migrations.php' || !unit
            || ![
                'gallery\\core\\run_migrations',
                'gallery\\core\\run_migrations_bounded',
            ].includes(unit.symbol.toLowerCase())) {
            return false;
        }
        const entry=entries.get(path);
        const tokens=entry && tokenize(entry.content);
        const loadEntry=entries.get(loaderPath);
        const loadTokens=loadEntry && tokenize(loadEntry.content);
        if (!tokens || !migrationRunner(tokens,unit,call,symbolEdges)
            || !loadTokens
            || !migrationLoader(loadTokens,loadEntry.owned?.units,symbolEdges)) {
            return false;
        }
        return {
            evidence:[
                ...evidence,
                'migration runners invoke only callbacks from the prevalidated discovered migration set',
            ],
        };
    };
}

/**
 * Check one migration's top-level return as a literal list/map or exact repair factory.
 * @param {Array<{value:string,start:number,end:number}>} tokens Exact token stream.
 * @param {string} path Repository-relative migration path.
 * @param {Set<string>} callbackPaths Set recording sources that return callbacks.
 * @returns {boolean} True when the complete file uses an admitted definition form.
 */
function migrationDefinition(tokens,path,callbackPaths) {
    const values=tokens.map(token=>token.value);
    const returns=[];
    let depth=0;
    for (let index=0;index<values.length;index++) {
        if (values[index]==='{') depth++;
        else if (values[index]==='}') depth--;
        else if (values[index]==='return' && depth===0) returns.push(index);
    }
    if (returns.length!==1 || values.slice(0,returns[0]).includes('return')) return false;
    const returnIndex=returns[0];
    const expressionStart=returnIndex+1;
    if (values[expressionStart] !== '[') {
        if (!safePrelude(values,returnIndex,path)) return false;
        return factoryReturn(tokens,expressionStart,path,callbackPaths);
    }
    const end=matching(values,expressionStart);
    if (end<0 || values[end+1]!==';' || end+2!==values.length) return false;
    const fields=arrayFields(tokens,expressionStart,end);
    if (!fields) return false;
    if (!safePrelude(values,returnIndex,path)) return false;
    const keyed=fields.some(field=>field.key!==null);
    if (!keyed) {
        return fields.every(field=>field.key===null
            &&sqlExpression(tokens,field.value,path));
    }
    if (fields.length===1&&fields[0].key==='statements') {
        return literalSqlList(tokens,fields[0].value,path);
    }
    if (fields.length!==2 || fields[0].key!=='statements' || fields[1].key!=='after') return false;
    if (!literalSqlList(tokens,fields[0].value,path)) return false;
    if (!isInlinePhpCallable(tokens,fields[1].value)) return false;
    callbackPaths.add(path);
    return true;
}

/**
 * Admit only the declaration/import prelude used by repository migrations.
 * @param {string[]} values Token values.
 * @param {number} end Index of the top-level return token.
 * @param {string} path Repository-relative migration source path.
 * @returns {boolean} True when all preceding statements use admitted forms.
 */
function safePrelude(values,end,path) {
    const statements=[];
    let start=0;
    let depth=0;
    for (let index=0;index<end;index++) {
        if (['(','[','{'].includes(values[index])) depth++;
        else if ([')',']','}'].includes(values[index])) {
            depth--;
            if (values[index]==='}'&&depth===0) {
                statements.push(values.slice(start,index+1));
                start=index+1;
            }
        }
        if (values[index]===';'&&depth===0) {
            statements.push(values.slice(start,index));
            start=index+1;
        }
    }
    if (start<end) statements.push(values.slice(start,end));
    let projectRootSeen=false;
    let legacySeen=false;
    let mediaVariantSeen=false;
    let dimensionsSeen=false;
    for (const statement of statements) {
        if (!statement.length) continue;
        const joined=statement.join(' ');
        if (joined==='declare ( strict_types = 1 )') continue;
        if (joined==='use function Gallery \\ Core \\ database_maintenance_schema_repair_migration_definition') continue;
        if (guardedConstantStatement(statement)) {
            if (path==='database/migrations/202610190001_telemetry_compact_indexes.php'
                && (statement[5]!=="'GALLERY_TELEMETRY_COMPACT_MIGRATION_RETENTION_DAYS'"
                    || statement[13]!=='7')) {
                return false;
            }
            continue;
        }
        if (statement[0]==='$'&&statement[1]==='projectRoot') {
            if (projectRootSeen||joined!=='$ projectRoot = dirname ( __DIR__ , 2 )') return false;
            projectRootSeen=true;
            continue;
        }
        if (statement[0]==='$'&&statement[1]==='mediaVariantEnum') {
            if (path!=='database/migrations/202605080001_telemetry_thumbnail_variants.php'
                || mediaVariantSeen
                || statement.length!==4
                || statement[2]!=='='
                || !literalStringToken(statement[3])
                || statement[3].includes('$')) {
                return false;
            }
            mediaVariantSeen=true;
            continue;
        }
        if (statement[0]==='$'&&statement[1]==='dimensions') {
            if (path!=='database/migrations/202610190001_telemetry_compact_indexes.php'
                || dimensionsSeen
                || statement[2]!=='='
                || !literalConcatenation(statement.slice(3))) {
                return false;
            }
            dimensionsSeen=true;
            continue;
        }
        if (statement[0]==='$'&&statement[1]==='legacyPdo') {
            if (legacySeen||joined!=='$ legacyPdo = isset ( $ pdo ) && $ pdo instanceof \\ PDO ? $ pdo : null') return false;
            legacySeen=true;
            continue;
        }
        if (statement[0]==='require_once') {
            const expression=statement.slice(1).join(' ');
            const dirnameInclude=/^dirname \( __DIR__ , 2 \) \. '\/app\/[A-Za-z0-9_./-]+\.php'$/;
            const projectInclude=/^\$ projectRoot \. '\/app\/[A-Za-z0-9_./-]+\.php'$/;
            if (!dirnameInclude.test(expression)
                && !(projectRootSeen&&projectInclude.test(expression))) {
                return false;
            }
            continue;
        }
        return false;
    }
    if (path==='database/migrations/202605080001_telemetry_thumbnail_variants.php'
        && !mediaVariantSeen) {
        return false;
    }
    if (path==='database/migrations/202610190001_telemetry_compact_indexes.php'
        && !dimensionsSeen) {
        return false;
    }
    if ([
        'database/migrations/202607120002_harden_gallery_public_paths.php',
        'database/migrations/202607120003_restore_hierarchical_gallery_public_paths.php',
        'database/migrations/202607120004_verify_gallery_public_paths_after_runner_upgrade.php',
    ].includes(path)
        && !legacySeen) {
        return false;
    }
    return true;
}

/** Prove one legacy migration returns an exact local repair factory result.
 * @param {Array<{value:string}>} tokens Complete migration token stream.
 * @param {number} start First return-expression token index.
 * @param {string} path Repository-relative migration path.
 * @param {Set<string>} callbackPaths Set recording sources that return callbacks.
 * @returns {boolean} True when the exact allow-listed factory form is used.
 */
function factoryReturn(tokens,start,path,callbackPaths) {
    const values=tokens.map(token=>token.value);
    const expected=path.includes('202607250001_database_maintenance_schema_repair')
        ? 'database_maintenance_schema_repair_migration_definition'
        : 'gallery_public_path_repair_migration_definition';
    let opening=start;
    while (opening<values.length&&values[opening]!=='(') opening++;
    const callee=values.slice(start,opening).join('');
    const qualified=`Gallery\\Core\\${expected}`;
    const exactImport=containsSequence(values.slice(0,start),[
        'use','function','Gallery','\\','Core','\\',expected,';',
    ]);
    if ((callee!==`\\${qualified}` && (callee!==expected || !exactImport))
        || values[opening]!=='(') return false;
    const args=phpDispatchArguments(tokens,opening);
    if (!args||args.length!==(expected.startsWith('gallery_')?2:1)) return false;
    const first=values.slice(args[0].start,args[0].end).join(' ');
    const validFirst=expected.startsWith('gallery_')
        ? first==='$ legacyPdo'
        : first==='isset ( $ pdo ) && $ pdo instanceof PDO ? $ pdo : null';
    if (!validFirst) return false;
    if (args.length===2
        && (!['true','false'].includes(values[args[1].start])
            || args[1].end!==args[1].start+1)) {
        return false;
    }
    let tail=args.at(-1).end;
    if (values[tail]===',') tail++;
    if (values[tail]!==')'||values[tail+1]!==';'||tail+2!==values.length) return false;
    callbackPaths.add('app/migration_repairs.php');
    return true;
}

/** Prove one guarded constant declaration cannot vary with runtime input.
 * @param {string[]} statement Complete semicolon-delimited PHP statement tokens.
 * @returns {boolean} True when it is exactly `if (!defined(name)) define(name, literal)`.
 */
function guardedConstantStatement(statement) {
    if (statement[0]!=='if'||statement[1]!=='('||statement[2]!=='!'
        ||statement[3]!=='defined'||statement[4]!=='(') {
        return false;
    }
    const name=statement[5]?.startsWith("'")
        &&/^'[A-Z0-9_]+$/.test(statement[5].slice(0,-1));
    if (!name||statement[6]!==')'||statement[7]!==')'
        ||statement[8]!=='{') {
        return false;
    }
    const close=statement.lastIndexOf('}');
    if (close!==statement.length-1) return false;
    const body=statement.slice(9,close);
    if (body[0]!=='define'||body[1]!=='('||body[2]!==statement[5]
        ||body[3]!==',') {
        return false;
    }
    const literal=body[4];
    if (!/^(?:[0-9]+|'[^'\\]*')$/.test(literal)
        ||body[5]!==')'||body[6]!==';'||body.length!==7) {
        return false;
    }
    return true;
}

/**
 * Split a PHP array into exact non-spread fields.
 * @param {Array<{value:string}>} tokens Token stream.
 * @param {number} open Opening bracket index.
 * @param {number} close Matching close index.
 * @returns {Array<{key:string|null,value:{start:number,end:number}}>|null} Fields or failure.
 */
function arrayFields(tokens,open,close) {
    const fields=[];
    let start=open+1;
    let parenDepth=0;
    let bracketDepth=0;
    let braceDepth=0;
    for (let index=open+1;index<close;index++) {
        const value=tokens[index].value;
        if (value==='(') parenDepth++;
        else if (value===')') parenDepth--;
        else if (value==='[') bracketDepth++;
        else if (value===']') bracketDepth--;
        else if (value==='{') braceDepth++;
        else if (value==='}') braceDepth--;
        else if (value==='...'
            &&parenDepth===0&&bracketDepth===0&&braceDepth===0) {
            return null;
        } else if (value===','
            &&parenDepth===0&&bracketDepth===0&&braceDepth===0) {
            if (start===index) return null;
            const field=fieldAt(tokens,start,index);
            if (!field) return null;
            fields.push(field);
            start=index+1;
        }
        if (parenDepth<0||bracketDepth<0||braceDepth<0) return null;
    }
    if (start<close) {
        const field=fieldAt(tokens,start,close);
        if (!field) return null;
        fields.push(field);
    } else if (fields.length&&tokens[close-1].value!==',') {
        return null;
    }
    return fields;
}

/** Parse one array field without evaluating its key or value.
 * @param {Array<{value:string}>} tokens Exact PHP token stream.
 * @param {number} start Inclusive first field token index.
 * @param {number} end Exclusive final field token index.
 * @returns {{key:string|null,value:{start:number,end:number}}|null} Literal string key and value span, or null for unsupported syntax.
 */
function fieldAt(tokens,start,end) {
    if (tokens[start].value==='...') return null;
    let nestedDepth=0;
    let arrowIndex=-1;
    for (let index=start;index<end;index++) {
        const value=tokens[index].value;
        if (['(','[','{'].includes(value)) nestedDepth++;
        else if ([')',']','}'].includes(value)) nestedDepth--;
        else if (value==='=>'&&nestedDepth===0) {
            arrowIndex=index;
            break;
        }
    }
    if (arrowIndex<0) return {key:null,value:{start,end}};
    const keyToken=tokens[start].value;
    if (arrowIndex!==start+1||keyToken[0]!=="'"
        ||!/^'[A-Za-z_][A-Za-z0-9_]*'$/.test(keyToken)) {
        return null;
    }
    return {key:keyToken.slice(1,-1),value:{start:arrowIndex+1,end}};
}

/** Prove one expression is one non-interpolated PHP string literal.
 * @param {Array<{value:string}>} tokens Exact PHP token stream.
 * @param {{start:number,end:number}} span Candidate expression token span.
 * @returns {boolean} True for one supported literal string token.
 */
function literalString(tokens,span) {
    const value=tokens[span.start]?.value;
    if (span.end!==span.start+1||typeof value!=='string') return false;
    if (/^'(?:[^'\\]|\\\\|\\')*'$/.test(value)) return true;
    return /^"(?:[^"\\$]|\\\\|\\")*"$/.test(value);
}
/** Prove one statements value is a literal list of SQL expressions.
 * @param {Array<{value:string}>} tokens Exact PHP token stream.
 * @param {{start:number,end:number}} span Candidate list expression span.
 * @param {string} path Repository-relative migration source path.
 * @returns {boolean} True when every item is an admitted static SQL expression.
 */
function literalSqlList(tokens,span,path) {
    if (tokens[span.start]?.value!=='[') return false;
    const values=tokens.map(token=>token.value);
    const close=matching(values,span.start);
    if (close!==span.end-1) return false;
    const fields=arrayFields(tokens,span.start,close);
    return Boolean(fields&&fields.every(field=>field.key===null
        &&sqlExpression(tokens,field.value,path)));
}

/** Prove one token is a quoted string without interpolation or escapes.
 * @param {string} value One exact lexer token value.
 * @returns {boolean} True for a plain PHP single- or double-quoted string.
 */
function literalStringToken(value) {
    return typeof value==='string'
        && (/^'(?:[^'\\]|\\\\|\\')*'$/.test(value)
            || /^"(?:[^"\\$]|\\\\|\\")*"$/.test(value));
}

/** Prove a token span is a concatenation of constant string pieces.
 * @param {string[]} values PHP token values for one expression.
 * @returns {boolean} True for a non-empty alternating literal/dot sequence.
 */
function literalConcatenation(values) {
    if (!values.length||values.length%2===0) return false;
    for (let index=0;index<values.length;index++) {
        if (index%2===0) {
            if (!literalStringToken(values[index])) return false;
        } else if (values[index]!=='.') {
            return false;
        }
    }
    return true;
}

/** Prove one interpolated token contains only one exact local scalar marker.
 * @param {string} value Candidate double-quoted PHP string token.
 * @param {string} variable Reviewed local variable name without `$`.
 * @returns {boolean} True when that marker is the token's only interpolation.
 */
function exactInterpolation(value,variable) {
    const marker=`{\$${variable}}`;
    return typeof value==='string'
        &&value.startsWith('"')
        &&value.endsWith('"')
        &&value.split(marker).length===2
        &&value.replace(marker,'').indexOf('$')===-1;
}

/** Prove one array item is a static SQL string or reviewed literal expression.
 * @param {Array<{value:string}>} tokens Exact PHP token stream.
 * @param {{start:number,end:number}} span Array item expression token span.
 * @param {string} path Repository-relative migration source path.
 * @returns {boolean} True for a literal SQL value with allow-listed interpolation.
 */
function sqlExpression(tokens,span,path) {
    if (literalString(tokens,span)) return true;
    if (span.end===span.start+1) {
        const value=tokens[span.start].value;
        if (path==='database/migrations/202605080001_telemetry_thumbnail_variants.php') {
            return exactInterpolation(value,'mediaVariantEnum');
        }
        if (path==='database/migrations/202610190001_telemetry_compact_indexes.php') {
            return exactInterpolation(value,'dimensions');
        }
    }
    if (path!=='database/migrations/202610190001_telemetry_compact_indexes.php') {
        return false;
    }
    const values=tokens.slice(span.start,span.end).map(token=>token.value);
    if (values.length%2===0) return false;
    for (let index=0;index<values.length;index++) {
        if (index%2===1) {
            if (values[index]!=='.') return false;
            continue;
        }
        if (literalStringToken(values[index])
            ||exactInterpolation(values[index],'dimensions')
            ||values[index]==='GALLERY_TELEMETRY_COMPACT_MIGRATION_RETENTION_DAYS') {
            continue;
        }
        return false;
    }
    return true;
}
/** Find a matching PHP delimiter without interpreting string token contents.
 * @param {string[]} values Ordered PHP token values.
 * @param {number} open Opening delimiter token index.
 * @returns {number} Matching close index, or -1 for malformed nesting.
 */
function matching(values,open) {
    const closeFor={'[':']','(':')','{':'}'};
    const firstClose=closeFor[values[open]];
    if (!firstClose) return -1;
    const stack=[firstClose];
    for (let index=open+1;index<values.length;index++) {
        const value=values[index];
        if (closeFor[value]) {
            stack.push(closeFor[value]);
        } else if ([']',')','}'].includes(value)) {
            if (stack.pop()!==value) return -1;
            if (!stack.length) return index;
        }
    }
    return -1;
}

/** Prove both allow-listed factories return their local static closure.
 * @param {Array<{value:string}>} tokens Exact migration repair PHP tokens.
 * @returns {boolean} True when both factory definitions keep the closed form.
 */
function repairFactoryDefinitions(tokens) {
    const values=tokens.map(token=>token.value);
    return REPAIR_FACTORIES.every(factoryName=>{
        const nameIndex=values.indexOf(factoryName);
        if (nameIndex<1 || values[nameIndex-1]!=='function') return false;
        const bodyStart=values.indexOf('{',nameIndex);
        if (bodyStart<0) return false;
        const bodyEnd=matching(values,bodyStart);
        if (bodyEnd<0) return false;
        const repair=bodyStart+1;
        const closureStart=repair+3;
        const closureBody=values.indexOf('{',closureStart);
        const closureEnd=matching(values,closureBody);
        if (values.slice(repair,closureStart+2).join(' ')!=='$ repair = static function'
            || closureBody<0 || closureEnd<0 || closureEnd>=bodyEnd
            || !isInlinePhpCallable(tokens,{start:closureStart,end:closureEnd+1})
            || containsSequence(values.slice(closureStart,closureEnd+1),['$','repair'])) {
            return false;
        }
        const tail=[
            ';','if','(','$','legacyPdo','!==','null',')','{',
            '$','repair','(','$','legacyPdo',')',';','return','[',']',';','}',
            'return','[',"'statements'",'=>','[',']',',',"'after'",'=>','$','repair',',',']',';',
        ];
        return values.slice(closureEnd+1,bodyEnd).join(' ')===tail.join(' ');
    });
}

/** Prove one runner's exact migration callback invocation site.
 * @param {Array<{value:string}>} tokens Complete immutable runner token stream.
 * @param {{symbol:string,tokenStart:number,tokenEnd:number}} unit Owned runner scope.
 * @param {{name:string,tokenIndex:number}} call Parsed dynamic callback call.
 * @param {Array<{from:string,fromSymbol:string|null,to:string,toSymbol:string}>} edges Resolved PHP symbol edges.
 * @returns {boolean} True when discovery, loader bindings, guard, and callsite are exact.
 */
function migrationRunner(tokens,unit,call,edges) {
    const values=tokens.map(token=>token.value);
    const scope=values.slice(unit.tokenStart,unit.tokenEnd);
    const hasSequence=sequence=>containsSequence(scope,sequence);
    const bounded=unit.symbol.toLowerCase()==='gallery\\core\\run_migrations_bounded';
    const files=bounded?'pendingFiles':'files';
    const discovery=[
        'discover_migration_files','(','dirname','(','__DIR__',')','.',
        "'/database/migrations'",')',
    ];
    const definitionAssignment=[
        '$','definition','=','$','definitionsByFile','[','$','file',']',';',
    ];
    if (!hasSequence(['$',files,'=','pending_migration_files','(',...discovery,
        ',','$','appliedVersions',',',')',';'])
        || !hasSequence([
            '$','definitionsByFile','=','load_migration_definitions','(','$',files,')',';',
        ])
        || !hasSequence(definitionAssignment)
        || !hasVariableUseCounts(scope,{[files]:bounded?5:3,appliedVersions:2,
            definitionsByFile:2,file:3,definition:bounded?4:3})) {
        return false;
    }

    let callIndex=-1;
    if (!bounded) {
        if (call.name!=='after'
            || !hasSequence(['foreach','(','$','files','as','$','file',')','{'])
            || !hasSequence([
                '$','after','=','$','definition','[',"'after'",']',';',
            ])) {
            return false;
        }
        const afterUses=[];
        for (let index=0;index<scope.length;index++) {
            if (scope[index]==='$'&&scope[index+1]==='after') {
                afterUses.push(index);
            }
        }
        if (afterUses.length!==3) return false;
        const hasDefinitionAssignment=afterUses.some(index=>
            scope[index+2]==='='&&scope[index+3]==='$'
                &&scope[index+4]==='definition');
        const hasNullGuard=afterUses.some(index=>
            scope[index+2]==='!=='&&scope[index+3]==='null');
        if (!hasDefinitionAssignment||!hasNullGuard) return false;

        callIndex=scope.findIndex((value,index)=>
            value==='$'&&scope[index+1]==='after'&&scope[index+2]==='(');
        if (callIndex<0||scope[callIndex+3]!=='$'
            ||scope[callIndex+4]!=='pdo'||scope[callIndex+5]!==')') {
            return false;
        }
    } else {
        if (call.name!=='definition'
            || !hasSequence([
                'foreach','(','array_slice','(','$','pendingFiles',',','0',',',
                '$','maxMigrations',')','as','$','file',')','{',
            ])) {
            return false;
        }
        const afterReads=[];
        for (let index=0;index<scope.length;index++) {
            if (scope[index]==='$'&&scope[index+1]==='definition'
                &&scope[index+2]==='['&&scope[index+3]==="'after'"
                &&scope[index+4]===']') {
                afterReads.push(index);
            }
        }
        const guardedAfter=['if','(','$','definition','[',"'after'",']',
            '!==','null',')','{'];
        if (afterReads.length!==2||!hasSequence(guardedAfter)) return false;
        callIndex=afterReads.find(index=>scope[index+5]==='('
            &&scope[index+6]==='$'&&scope[index+7]==='pdo'
            &&scope[index+8]===')');
        if (callIndex===undefined) return false;
    }

    // The computed-call lexer reports the close bracket, while bare calls report the dollar sign.
    const absoluteCall=unit.tokenStart+callIndex+(bounded?4:0);
    if (call.tokenIndex!==absoluteCall || values[absoluteCall]!== (bounded?']':'$')) {
        return false;
    }
    const pathEdges=edges.filter(edge=>edge.from==='app/migrations.php'
        &&edge.fromSymbol?.toLowerCase()===unit.symbol.toLowerCase());
    return ['discover_migration_files','load_migration_definitions'].every(name=>
        pathEdges.some(edge=>edge.toSymbol?.toLowerCase().endsWith('\\'+name)
            ||edge.toSymbol?.toLowerCase()===name));
}

/** Prove definition loading is isolated from the runner PDO variable.
 * @param {Array<{value:string}>} tokens Complete immutable loader token stream.
 * @param {Array<{symbol:string,tokenStart:number,tokenEnd:number}>} units Owned loader declarations.
 * @param {Array<{from:string,fromSymbol:string|null,to:string,toSymbol:string}>} edges Resolved PHP symbol edges.
 * @returns {boolean} True when the loader requires and validates each selected file.
 */
function migrationLoader(tokens,units,edges) {
    const values=tokens.map(token=>token.value);
    const scopeOf=name=>{
        const unit=units?.find(candidate=>candidate.symbol?.toLowerCase()===`gallery\\core\\${name}`);
        return unit ? values.slice(unit.tokenStart,unit.tokenEnd) : [];
    };
    const single=scopeOf('load_migration_definition');
    const batch=scopeOf('load_migration_definitions');
    const discovery=scopeOf('discover_migration_files');
    const pending=scopeOf('pending_migration_files');
    if (!containsSequence(single,['$','definition','=','require','$','file',';'])
        || !containsSequence(single,['is_array','(','$','definition',')'])
        || !containsSequence(single,['$','after','=','null',';'])
        || !containsSequence(single,['$','after','=','$','definition','[',"'after'",']','??','null',';'])
        || !containsSequence(single,["'after'",'=>','$','after',',',']',';'])
        || !hasVariableUseCounts(single,{definition:7,after:5,file:7,pdo:0})
        || !containsSequence(batch,['$','definitions','=','[',']',';','foreach','(','$','files','as','$','file',')','{'])
        || !containsSequence(batch,['$','definitions','[','$','file',']','=','load_migration_definition','(','$','file',')',';'])
        || !containsSequence(batch,['return','$','definitions',';'])
        || !hasVariableUseCounts(batch,{definitions:3,file:8,files:2})
        || !containsSequence(discovery,['$','files','=','glob','(','rtrim','(','$','migrationPath',',',
            "'/\\\\'",')','.',"'/*.php'",')','?',':','[',']',';'])
        || !containsSequence(discovery,['return','array_values','(','$','files',')',';'])
        || !hasVariableUseCounts(discovery,{files:3,migrationPath:2})
        || !containsSequence(pending,['return','array_values','(','array_filter','(','$','files',',',
            'static','fn','(','string','$','file',')',':','bool','=>','!','isset','(',
            '$','applied','[','basename','(','$','file',',',"'.php'",')',']',',',')',',',')',')',';'])
        || !hasVariableUseCounts(pending,{files:2,file:2,applied:2})) {
        return false;
    }
    return edges.some(edge=>edge.from==='app/migration_definitions.php'
        &&edge.fromSymbol?.toLowerCase()==='gallery\\core\\load_migration_definitions'
        &&edge.toSymbol?.toLowerCase()==='gallery\\core\\load_migration_definition');
}

/** Require the known uses of each bound variable so an extra assignment or escape fails closed.
 * @param {string[]} values Exact declaration tokens.
 * @param {Record<string,number>} expected Number of occurrences per PHP variable.
 * @returns {boolean} True when every listed variable has exactly the expected occurrences.
 */
function hasVariableUseCounts(values,expected) {
    const counts=new Map(Object.keys(expected).map(name=>[name,0]));
    for (let index=0;index<values.length-1;index++) {
        const name=values[index+1];
        if (values[index]==='$' && counts.has(name)) counts.set(name,counts.get(name)+1);
    }
    return [...counts].every(([name,count])=>count===expected[name]);
}

/** Find one exact token sequence inside a larger immutable scope.
 * @param {string[]} values Scope token values.
 * @param {string[]} sequence Expected contiguous token values.
 * @returns {boolean} True when the complete sequence occurs.
 */
function containsSequence(values,sequence) {
    for (let start=0;start<=values.length-sequence.length;start++) {
        if (sequence.every((value,offset)=>values[start+offset]===value)) {
            return true;
        }
    }
    return false;
}
