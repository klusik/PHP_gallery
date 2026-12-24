/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/github-api-transport.mjs
 * Module Type: Hosted GitHub API Transport
 * Purpose: Provide bounded literal command and JSON API transport to trusted workflow policy owners.
 * Responsibilities:
 *   - Execute GitHub CLI commands without a shell or inherited input stream
 *   - Preserve structured API request and response handling
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {spawnSync} from 'node:child_process';
import {completionCount,completionRequest,recordOperation} from './release-completion-diagnostics.mjs';

/** Bound one command process before a hosted transport can hang its caller.
 * Type: number. Units: milliseconds. Scope: one literal child process.
 * Consumers: command. Rationale: retain the existing transport deadline.
 */
const COMMAND_TIMEOUT_MS=60000;
/** Bound captured transport output before refusing an oversized response.
 * Type: number. Units: bytes. Scope: one literal child process.
 * Consumers: command. Rationale: preserve the existing bounded response ceiling.
 */
const COMMAND_MAX_BUFFER_BYTES=16*1024*1024;

/** Recursive JSON transport values; domain validators narrow the fields they consume.
 * @typedef {null|boolean|number|string|JsonValue[]|{[key: string]: JsonValue}} JsonValue
 */

/** Observe an existing literal subprocess without exposing its arguments.
 * @param {string} executable Installed executable.
 * @param {string[]} args Original literal arguments.
 * @param {import('node:child_process').SpawnSyncOptions} options Original process options.
 * @param {typeof spawnSync} spawn Existing subprocess adapter.
 * @returns {import('node:child_process').SpawnSyncReturns<Buffer|string>} Unmodified process result.
 */
export function observedSpawn(executable,args,options,spawn=spawnSync) {
    const started=performance.now();
    const result=spawn(executable,args,options);
    const ms=performance.now()-started;
    const outcome=result.error?.code==='ETIMEDOUT'?'timeout':result.error?'process-error':
        result.status===0?'success':'nonzero-exit';
    const commandName=['git','gh','zip','unzip','php','bash','python','python3','tar'].includes(executable)?executable:'other';
    const gitVerb=['fetch','push','ls-remote','rev-parse','show','diff','merge-base','archive','cat-file','update-ref','hash-object'].includes(args[0])
        ? args[0] : 'other';
    recordOperation('subprocess',commandName==='git'?'git '+gitVerb:commandName,ms,outcome);
    if (executable==='gh' && args[0]==='api') {
        const method=args.indexOf('--method');
        if (!args.includes('--paginate')) completionRequest(method===-1?'GET':args[method+1],args[1],ms,outcome);
        else completionCount('paginated_api_calls_unknown_requests');
    }
    if (executable==='gh' && args[0]==='run' && args[1]==='download') {
        completionCount('opaque_download_attempts');
        if (!result.error && result.status===0) completionCount('downloads_unknown_bytes');
        recordOperation('transfer','opaque-download',ms,outcome,null);
    }
    return result;
}

/** Execute bounded tooling without a shell or inherited input stream.
 * @param {string} executable Installed command to execute.
 * @param {string[]} args Literal command arguments.
 * @param {string|null} input Optional UTF-8 standard input.
 * @returns {string} Complete Git diff/NUL-delimited bytes as UTF-8, otherwise trimmed stdout; throws on timeout, failure or overflow.
 */
export function command(executable,args,input=null) {
    const result=observedSpawn(executable,args,{encoding:'utf8',input,
        timeout:COMMAND_TIMEOUT_MS,maxBuffer:COMMAND_MAX_BUFFER_BYTES});
    if (result.error || result.status!==0) {
        const stderr=result.stderr ?? '';
        const denied=executable==='gh' && args[0]==='api' && /HTTP (401|403)/.test(stderr);
        const missing=executable==='gh' && args[0]==='api' && /HTTP 404/.test(stderr);
        const providerFailure=executable==='gh' && args[0]==='api' && /HTTP 5\d\d\b/.test(stderr);
        throw new Error((denied?'BLOCKED_API_PERMISSION: ':missing?'BLOCKED_API_NOT_FOUND: '
            :providerFailure?'BLOCKED_API_PROVIDER: ':'BLOCKED_COMMAND: ')+executable
            +' command failed ('+(result.status ?? 'unavailable')+').');
    }
    return executable==='git' && (args.includes('-z') || args[0]==='diff')
        ? result.stdout : result.stdout.trim();
}

/** Call the repository API with literal paths and JSON request bodies.
 * @param {string} path GitHub REST path relative to the authenticated API.
 * @param {string} method HTTP verb.
 * @param {JsonValue|null} payload Optional structured request payload.
 * @returns {JsonValue} Parsed complete server response.
 */
export function api(path,method='GET',payload=null) {
    const args=['api',path,'--method',method];
    if (payload!==null) args.push('--input','-');
    return JSON.parse(command('gh',args,payload===null?null:JSON.stringify(payload)) || 'null');
}
