# Archived OCI Chromium sandbox profile

The profile belongs only to the [inactive CI experiment](README.md). It is
excluded from installed CI and production. Keep the upstream provenance and
exact allowlist with the [original security review](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/.github/ci-experiment/CHROMIUM_SANDBOX.md).
Any approved reactivation needs owned browser-only containers, normal Chromium
sandboxing without SYS_ADMIN and new hosted verification of kernel/AppArmor
behavior. Use the [current browser fixture contract](../../docs/BROWSER_LIFECYCLE.md#browser-evidence-and-fixture-observation)
for installed CI.
