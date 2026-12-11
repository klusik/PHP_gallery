/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/runtime_plan_admission_test.mjs
 * Module Type: Regression Test
 * Purpose: Keep trusted runtime-plan admission bound to immutable identities and explicit review evidence.
 * Responsibilities: Reject malformed, stale, failed and mismatched comparator or owner-review evidence.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {bindRuntimePlanAdmission,sha256Evidence,verifyRuntimePlanAdmissionRecord} from '../.github/scripts/runtime-plan-admission.mjs';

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
assert.equal(bindRuntimePlanAdmission(report,expected,bytes,{
    candidate_sha:candidate,report_sha256:sha256Evidence(bytes),decision:'approve',
    reason:'Reviewed the comparator change and its independent baseline evidence.'},policyChange).status,'REVIEW_REQUIRED');
assert.equal(bindRuntimePlanAdmission(report,expected,bytes,null,policyChange).review,null);

process.stdout.write('runtime-plan admission evidence: PASS\n');
