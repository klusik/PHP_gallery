# Archived OCI CI experiment

Use the [installed CI contract](../../docs/CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract)
and [locked TinyTeX toolchain](../../docs/LATEX_BUILD.md) for current work.
The archived GHCR image is ineligible for default CI. The workflow sources
under `archived-workflows/` are inert. `MODE=archived` is evidence, not a toggle.
Docker images, test adapter, image lock, TinyTeX verifier and Chromium sandbox
policy here are retained for analysis and excluded from production release inputs.

Reactivation, paid VM images or persistent self-hosted runners require a separate
maintainer infrastructure decision. Reinstated workflows need updated authority
review before a hosted run. Any adopted CI infrastructure changes its current
Markdown and all four TeX manual editions as part of that change. Follow the
existing native CI and toolchain cache work in [#217](https://github.com/klusik/PHP_gallery/issues/217).

[Decision #232](https://github.com/klusik/PHP_gallery/issues/232) · [Raw results](RESULTS.json) · [Immutable A/B report and limits](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/.github/ci-experiment/README.md)
