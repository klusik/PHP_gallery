/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/retained_capacity_476_fixture.mjs
 * Module Type: Integration Recovery Regression Fixture
 * Purpose: Preserve the original protected capacity artifact when a sealed execution is recovered.
 * Responsibilities: Exercise exact candidate binding, repeated recovery and different origin rejection.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

import assert from 'node:assert/strict';
import {loadRetainedCapacityBinding} from '../../.github/scripts/integration-retained-capacity.mjs';

/** Verify retention of the original run and attempt without a write or workload dispatch.
 * @returns {void} Throws if a recovery promotes a mismatched seal or artifact origin.
 */
export function runRetainedCapacity476Fixture() {
    const repository='owner/gallery';
    const request={candidate:'a'.repeat(40),tree:'b'.repeat(40),base:'c'.repeat(40),branch:'feature/recovery'};
    const artifact={artifact_id:23,digest:'sha256:'+'1'.repeat(64)};
    const report={candidate_sha:request.candidate,base_sha:request.base,owners:['archive']};
    const original={run_id:'101',run_attempt:'2',source_branch:request.branch,
        log_capacity:report,log_capacity_impact_artifact:artifact};
    const resealed={...original,run_id:'102',run_attempt:'1',
        log_capacity_impact_artifact:{...artifact,run_id:'101',run_attempt:'2'}};
    const records=new Map([['101',original],['102',resealed]]);
    const reads=[];
    const readExecution=(repo,id,expected)=>{
        assert.equal(repo,repository);
        assert.deepEqual(expected,request);
        reads.push(id);
        if (!records.has(id)) throw new Error('BLOCKED fixture seal unavailable.');
        return {record:records.get(id)};
    };
    const load=id=>loadRetainedCapacityBinding(repository,id,request,{},readExecution);
    const expected={report,...artifact,run_id:'101',run_attempt:'2'};
    assert.deepEqual(load('101'),expected);
    assert.deepEqual(reads.splice(0),['101']);
    assert.deepEqual(load('102'),expected);
    assert.deepEqual(reads.splice(0),['102','101']);

    for (const forged of [
        {...resealed,source_branch:'feature/other'},
        {...resealed,log_capacity:{...report,base_sha:request.candidate}},
        {...resealed,log_capacity:{...report,owners:['export']}},
        {...resealed,log_capacity_impact_artifact:{...artifact,run_id:'101',run_attempt:'1'}},
        {...resealed,log_capacity_impact_artifact:{...artifact,run_id:'101',run_attempt:'2',artifact_id:24}},
        {...resealed,log_capacity_impact_artifact:{...artifact,run_id:'103',run_attempt:'1'}},
        {...resealed,log_capacity_impact_artifact:{...artifact,run_id:'102',run_attempt:'2'}},
    ]) {
        records.set('102',forged);
        assert.throws(()=>load('102'),/BLOCKED/);
    }
}
