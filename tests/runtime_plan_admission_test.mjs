/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/runtime_plan_admission_test.mjs
 * Module Type: Regression Test
 * Purpose: Keep runtime-plan admission bound to immutable identities and preserve its CLI review contract.
 * Responsibilities: Reject malformed or stale evidence and execute the original flags with optional review input.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {mkdtempSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {dirname,join,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {bindRuntimePlanAdmission,equivalentQualificationTool,sha256Evidence,verifyRuntimePlanAdmissionRecord} from '../.github/scripts/runtime-plan-admission.mjs';

import {addsRuntimeDomainRoot,isAutomaticRuntimePlanAdmission} from '../.github/scripts/develop-integration.mjs';

{
    const path='scripts/audit_php_registry.php';
    const source=Buffer.from(`<?php
return [
    'quick_tests' => ['a_test.php'],
    'serial_tests' => [
        'a_test.php' => 'Reports from the private pool.',
        'admin_updates_ui_test.php' => 'Manual preview writes to cache.',
    ],
];
`);
    const changedDescription=Buffer.from(source.toString().replace('private pool','isolated pool'));
    const removedPreview=Buffer.from(changedDescription.toString().replace(
        "        'admin_updates_ui_test.php' => 'Manual preview writes to cache.',\n",''));
    assert.equal(equivalentQualificationTool(path,source,changedDescription),true);
    assert.equal(equivalentQualificationTool(path,source,removedPreview),false);
    assert.equal(equivalentQualificationTool(path,source,removedPreview,true),true);
    for (const change of [
        removedPreview.toString().replace("'quick_tests' => ['a_test.php']", "'quick_tests' => []"),
        removedPreview.toString().replace("'Reports from the isolated pool.'","arbitrary_execution()"),
        removedPreview.toString().replace("        'a_test.php' => 'Reports from the isolated pool.',\n",''),
    ]) {
        assert.equal(equivalentQualificationTool(path,source,Buffer.from(change),true),false);
    }
}

const base='a'.repeat(40),candidate='b'.repeat(40),baseline='d'.repeat(64);
const expected={base_sha:base,candidate_sha:candidate,policy_sha:base,baseline_sha256:'sha256:'+baseline};
const report={schema_version:1,scope:'runtime-plan-qualification',base_sha:base,candidate_sha:candidate,
    status:'PASS',plan:{base:{},candidate:{}},routes:{},dependency_diff:{},problems:[]};
const bytes=Buffer.from(JSON.stringify(report));
const bound=bindRuntimePlanAdmission(report,expected,bytes);
assert.equal(bound.status,'PASS');
assert.equal(bound.report_sha256,sha256Evidence(bytes));
assert.equal(bound.policy_sha,base);
const wrapper={schema_version:1,scope:'runtime-plan-admission-record',comparator:report,admission:bound};
assert.deepEqual(verifyRuntimePlanAdmissionRecord(wrapper,bytes,{base_sha:base,candidate_sha:candidate}),bound);

const reviewReport={...report,status:'REVIEW_REQUIRED',problems:['Structural route closure changed.']};
const reviewBytes=Buffer.from(JSON.stringify(reviewReport));
assert.equal(bindRuntimePlanAdmission(reviewReport,expected,reviewBytes).review,null);
const approved={candidate_sha:candidate,report_sha256:sha256Evidence(reviewBytes),decision:'approve',
    reason:'Reviewed the route closure and measured resource evidence for this exact candidate.'};
assert.equal(bindRuntimePlanAdmission(reviewReport,expected,reviewBytes,approved).review.decision,'approve');
assert.throws(()=>bindRuntimePlanAdmission(reviewReport,expected,reviewBytes,{...approved,candidate_sha:base}),/BLOCKED/);
assert.throws(()=>bindRuntimePlanAdmission(reviewReport,expected,reviewBytes,{...approved,report_sha256:'sha256:'+'0'.repeat(64)}),/BLOCKED/);
assert.throws(()=>bindRuntimePlanAdmission(reviewReport,expected,reviewBytes,{...approved,reason:'ok'}),/BLOCKED/);
assert.throws(()=>bindRuntimePlanAdmission({...report,status:'FAIL'},expected,bytes),/BLOCKED/);
assert.throws(()=>bindRuntimePlanAdmission({...report,candidate_sha:base},expected,bytes),/BLOCKED/);
assert.throws(()=>bindRuntimePlanAdmission({...report,problems:{}},expected,bytes),/BLOCKED/);
assert.throws(()=>bindRuntimePlanAdmission(report,{...expected,base_sha:'bad'},bytes),/BLOCKED/);
const policyChange=[{path:'scripts/runtime_plan_metrics.php',base_sha256:'sha256:'+'1'.repeat(64),
    candidate_sha256:'sha256:'+'2'.repeat(64)}];
const structuralObservation={...reviewReport,problems:[]};
assert.equal(isAutomaticRuntimePlanAdmission(structuralObservation,[]),true);
assert.equal(isAutomaticRuntimePlanAdmission(reviewReport,[]),false);
assert.equal(isAutomaticRuntimePlanAdmission(structuralObservation,policyChange),false);
assert.equal(isAutomaticRuntimePlanAdmission({...report,status:'FAIL'},[]),false);
assert.equal(bindRuntimePlanAdmission(report,expected,bytes,{
    candidate_sha:candidate,report_sha256:sha256Evidence(bytes),decision:'approve',
    reason:'Reviewed the comparator change and its independent baseline evidence.'},policyChange).status,'REVIEW_REQUIRED');
assert.equal(bindRuntimePlanAdmission(report,expected,bytes,null,policyChange).review,null);

const repositoryRoot=resolve(dirname(fileURLToPath(import.meta.url)),'..');

const roots=readFileSync(join(repositoryRoot,'scripts/runtime_module_roots.php'));
const domainName='domain-ci-regression-example';
const newDomain="        '"+domainName+"' => [\n"
    +"            'Gallery\\\\Services\\\\sample_service',\n        ],\n";
const insertDomain=(addition)=>Buffer.from(roots.toString().replace(
    "    ],\n    // Distinct public surfaces",addition+"    ],\n    // Distinct public surfaces"));
assert.equal(addsRuntimeDomainRoot(roots,insertDomain(newDomain)),true);
assert.equal(addsRuntimeDomainRoot(roots,roots),false);
assert.equal(addsRuntimeDomainRoot(roots,insertDomain(newDomain.replace(domainName,'domain-admin-logs'))),false);
assert.equal(addsRuntimeDomainRoot(roots,insertDomain(newDomain.replace("'Gallery", "unsafe_call().'Gallery"))),false);
assert.equal(addsRuntimeDomainRoot(roots,Buffer.concat([insertDomain(newDomain),Buffer.from('exit;')])),false);

const rootChange=[{...policyChange[0],path:'scripts/runtime_module_roots.php'}];
assert.equal(isAutomaticRuntimePlanAdmission(structuralObservation,rootChange,true),true);
assert.equal(isAutomaticRuntimePlanAdmission(report,rootChange,true),true);
assert.equal(isAutomaticRuntimePlanAdmission(structuralObservation,rootChange),false);
assert.equal(isAutomaticRuntimePlanAdmission(reviewReport,rootChange,true),false);
assert.equal(isAutomaticRuntimePlanAdmission({...report,status:'FAIL'},rootChange,true),false);
assert.equal(isAutomaticRuntimePlanAdmission(structuralObservation,policyChange,true),false);
assert.equal(isAutomaticRuntimePlanAdmission(structuralObservation,[...policyChange,...rootChange],true),false);

const temporaryDirectory=mkdtempSync(join(tmpdir(),'php-gallery-runtime-plan-admission-'));
try {
    const output=join(temporaryDirectory,'runtime-plan-admission.json');
    const reviewPath=join(temporaryDirectory,'owner-review.json');
    const plan=join(repositoryRoot,'app/runtime/modules.php');
    const cliScript=join(repositoryRoot,'.github/scripts/runtime-plan-admission.mjs');
    const cliArguments=[cliScript,
        '--base-plan='+plan,'--candidate-plan='+plan,
        '--baseline='+join(repositoryRoot,'scripts/runtime_plan_baseline.json'),
        '--comparator='+join(repositoryRoot,'scripts/runtime_plan_metrics.php'),
        '--output='+output,'--base-sha='+base,'--candidate-sha='+candidate];
    writeFileSync(reviewPath,'{}\n');
    const rejectedReview=spawnSync(process.execPath,[...cliArguments,'--owner-review='+reviewPath],{encoding:'utf8'});
    assert.equal(rejectedReview.status,1);
    assert.match(rejectedReview.stderr,/owner review is supplied when no review is required/);
    const cli=spawnSync(process.execPath,cliArguments,{encoding:'utf8'});
    assert.equal(cli.status,0,cli.stderr);
    const cliRecord=JSON.parse(readFileSync(output,'utf8'));
    const cliReportBytes=readFileSync(output+'.report.json');
    assert.equal(cliRecord.comparator.base_sha,base);
    assert.equal(cliRecord.comparator.candidate_sha,candidate);
    assert.equal(cliRecord.admission.status,'PASS');
    assert.equal(cliRecord.admission.report_sha256,sha256Evidence(cliReportBytes));
} finally {
    rmSync(temporaryDirectory,{recursive:true,force:true});
}

process.stdout.write('runtime-plan admission evidence: PASS\n');
