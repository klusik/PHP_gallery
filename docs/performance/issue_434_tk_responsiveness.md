# WinApp Tk responsiveness phase 2 (historical)

[Issue 434](https://github.com/klusik/PHP_gallery/issues/434) compared
Watcher presentation, Import progress and Lightbox rendering against B0
WinApp 1.5.4 at `072dbf2fb824342c90110891b4612c9a30202c88`. The
[original report and exact protocol](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/performance/issue_434_tk_responsiveness.md) retain all workload definitions,
recovery history and measurement methodology. Current qualification is
[Qt-only](../WINAPP_GUI_BACKENDS.md).

## Import progress measurements

The Import worker assigns a new revision after the job store completes its
durable save and readback. A revision carries counters and only the changed
rows within the existing item cap. Start, cancellation, completion and a
revision gap use a complete bounded projection. One UI drain merges ordinary
visual updates, with a target interval of 100 ms while Import is active.
Opening an affected pane or receiving a terminal transition publishes its
current state immediately.

The compact upload-state experiment compared the same logical JSON data with
and without pretty-printing during normal job saves and Activity appends. Both
routes retain the accepted-work owner, atomic replacement and readback. The
targeted hosted selection includes long-session, concurrent Import/Lightbox,
large standalone Import and Watcher burst against B0 and the first BF SHA.
The probe times entry to the owner context, its protected body and each
atomic state write by GUI or worker thread. Owner entry can include native
file and directory checks as well as lock acquisition. Protected-body time
ends before context cleanup. Both source legs use the same instrumentation.
The Windows probe recognizes the temporary profile both as created and as
resolved. The isolated readback exercises both reference legs again when an
alias prevents earlier timing samples from matching.
The full long-session pairs against the first BF supplied no reliable
throughput improvement from compact encoding. The original write format was
restored. The long-session driver schedules the next input after the previous
action returns. A more responsive UI can execute more Watcher and media work
over the same fixed duration, so interpret the confirmed Import rate together
with completed steps, offered and consumed events, and state-owner timings.

Activity requests a bounded history list and selected details on a single
background reader. List refresh and explicit selection have independent
latest tickets. A read result adopts a separate selected job model for
explicit actions. The write owner and recovery path keep their accepted-work,
destination and receipt checks.

Paired Import comparisons observe the time from progress enqueue to takeover
by the existing Tk event pump and time/count of successful progress text
writes. These describe distinct stages. The workload feeds the same ordered
synthetic outcomes through the production save path for each SHA. The
state probe times both the original full-list entry point and the bounded
history entry point and continues to count JSON decodes by thread.

Cadence experiments use a real feature SHA with the changed timing policy.
They pair the specified Import or Lightbox cases directly with the
corresponding ordinary checkpoint on the same Windows VM.

## Lightbox publication measurements

One raster worker belongs to each Tk interpreter. A Lightbox transfers
its source to that worker, which detects the black matte and prepares
bounded Pillow rasters. A source replacement fences old results before
they can reach Tk. The active resize can finish while one replaceable
request follows it. Both the source owner and the current request identity
are checked before publishing. The viewer also checks its live media
session and clears the overlay on withdrawal of access.

Zoom and resize use BILINEAR previews while input continues. A trailing
LANCZOS pass renders the settled viewport with the original pixel cap.
Tk retains a Canvas photo item, positions or replaces its Tk image, and
maintains a separate status item. Toolbar changes update HDR occlusion
using the current displayed crop and prepare a new raster only if the
viewport geometry changes.
The slideshow starts the next interval after the first displayed frame or
visible retrieval error. A replaced or revoked request cannot advance it.

Paired runs time viewport request entry through successful Tk Canvas
attachment and positioning. Preview and final requests retain separate
latency distributions. The earlier callback-duration proxy remains
historical. Candidate HDR updates have their own attachment outcome,
and the provider's virtual display limits physical presentation evidence.
The regular and rapid input workloads record their event-loop feedback
separately from raster publication.
The cadence experiments first vary preview, final debounce and result poll
together, then vary only the active result poll after observing a tail cost.
The independent poll comparison keeps the input schedule, image quality,
render bounds and other WinApp changes identical in each pair.
The selected setup schedules previews at 33 ms with a 90 ms trailing render
and checks the active result every 8 ms. The isolated poll comparison improves
rapid-input preview publication and event-loop tails. Regular settled raster
publication still includes the asynchronous worker and Tk attachment.
