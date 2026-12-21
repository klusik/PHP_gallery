/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/integration-branches.mjs
 * Module Type: Integration policy
 * Purpose: Validate ordinary working branch identities in integration and retained evidence.
 * Responsibilities: Admit the working namespaces shared with independent BASIC.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
/** Validate a Git branch name while allowing ordinary punctuation such as comma and hash.
 * @param {string} branch Exact source branch name.
 * @returns {boolean} True when the name is a valid single Git ref component sequence.
 */
export function validBranchName(branch) {
    return typeof branch==='string' && branch.length>0 && branch.length<=240
        && !branch.startsWith('-') && !branch.startsWith('/') && !branch.endsWith('/')
        && !branch.endsWith('.') && !branch.includes('..') && !branch.includes('@{')
        && !/[\x00-\x20\x7f~^:?*\[\\]/.test(branch)
        && branch.split('/').every(part=>part.length>0 && !part.startsWith('.') && !part.endsWith('.lock'));
}

/** Admit only the working namespace accepted by ordinary BASIC.
 * @param {string} branch Exact source branch name without the ref prefix.
 * @returns {boolean} Whether the branch can participate in protected integration.
 */
export function validIntegrationBranch(branch) {
    return validBranchName(branch) && /^(feature|fix|bugfix|hotfix|codex)\//.test(branch);
}
