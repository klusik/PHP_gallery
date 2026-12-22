# WinApp Tk Canvas experiment (historical)

The application now uses the [Qt-only runtime](../WINAPP_GUI_BACKENDS.md). The
[original exact experiment protocol and decision log](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/performance/issue_361_tk_canvas.md) preserve the
retired execution commands, phases, rendering deltas and record identities.
These results cover the Tk experiment only.

## Original frozen calibration checkpoint

The calibrated full pilot passed all sixteen process observations at harness
revision `657ba64b9c2356c142bea8cd07fc3f1939d7cea5`:
[hosted run](https://github.com/klusik/PHP_gallery/actions/runs/43956736647),
[raw artifact](https://github.com/klusik/PHP_gallery/actions/runs/43956736647/artifacts/14271743235).
Its workload SHA-256 is
`e2796d3ac0f0f1ca2e25a12b3ef98954e5ca1e97a3eb3663a310b0ffa9cf7ca4`,
driver/statistics SHA-256 is
`2eb773ee831f93680be72d3e095e7d0a959dcbe61b36fbc8b7297355045f2fe3`,
and semantic protocol SHA-256, excluding only the stage selector, is
`316afd2898aa11c70f4f817423454766522ac6c749074cf42773ff00e96975b2`.
Baseline and comparison must retain those bytes and semantic settings; a
harness change requires a fresh baseline before performance claims.

The one-pair-per-cell overhead table describes whole-process wall time,
including startup and fixture generation. The first dashboard/cold process
showed 20.131 percent; other cells ranged from -3.247 to 4.033 percent.
These exploratory values do not isolate probe cost or establish statistical
equivalence. Measured steady-state windows exclude warmup; subsequent paired
results describe the instrumented workload with this limitation retained.
This pilot is calibration evidence, not the ten-process numerical baseline.

## Original accepted numerical baseline and implementation scope

The numerical baseline passed all eighty process observations at experiment
revision `03bdf58070e5a3fb684d642b318347e6de442b0b`, with ten independent
processes per scenario/cache cell. [Hosted run](https://github.com/klusik/PHP_gallery/actions/runs/43957959744)
and [raw JSON/CSV and complete statistics](https://github.com/klusik/PHP_gallery/actions/runs/43957959744/artifacts/14274751211)
were published to [issue 361](https://github.com/klusik/PHP_gallery/issues/361#issuecomment-6929991612)
and [issue 397](https://github.com/klusik/PHP_gallery/issues/397#issuecomment-6929992065)
before production optimization started. All three frozen hashes matched the
accepted calibration. The VM had four logical cores of an AMD EPYC 9V45,
17,174,360,064 bytes RAM, Windows build 26100, Python 3.14.10, Tk/Tcl 9.0.4,
and a 1024 by 768 display at approximately 96 DPI. Its image version was
20261103.298.1. Do not compare these absolute times with another VM as a
candidate effect; P3 repeats the control and candidate together on one VM.

The following values are medians of independent process-level p95 values,
in milliseconds. Cold and warm observations remain separate.

| Scenario | Feedback cold / warm | Dispatch drift cold / warm |
| --- | ---: | ---: |
| Dashboard | 1.142 / 1.104 | 14.791 / 14.709 |
| Import | 72.313 / 71.219 | 50.970 / 51.998 |
| Photos | 126.295 / 178.523 | 173.710 / 116.684 |
| Lightbox | 113.884 / 106.553 | 238.915 / 232.008 |

Import produced 164,000 to 166,000 Tk row insertions across twenty actions,
and dashboard activity also rebuilt thousands of rows. Photos constructed
2,042 widgets in the cold process and 1,528 in the warm process. Lightbox
GUI raster resizing occupied median totals of 2.53 to 2.65 seconds per
process; image-constructor p95 was approximately 2.1 ms. These observations
justify incremental row reconciliation, same-ID/order tile reconciliation,
and removal of a duplicate synchronous fullscreen-exit repaint. They do not
justify a transport, cache-capacity, worker or rendering-framework rewrite.

The exact experiment revision passed BASIC and the complete required Windows
and Linux functional inventories. macOS remained advisory with explicit
cache/update/platform test failures. Physical presentation, flicker and
installed-client behavior are outside the measured qualification.
