# Coordinated off-host recovery procedure

Measure a real representative off-host restore into isolation, including
access protection and application behavior. File/hash comparisons and
[synthetic CLI PASS](RECOVERY_ASSURANCE.md#synthetic-drill-tests-and-limitations)
cover only their recorded scope.

## Inventory the existing process first

Ask the hosting/backup owner for the mechanism, retention, last successful job,
consistency guarantee, off-host location under separate failure/credential
control, encryption/key custody, restore access and most recent restore report.
Record bounded receipts rather than credentials or raw console output. Confirm
another authorized operator can retrieve/decrypt the backup without the primary
host or its credentials.

Reuse the existing provider process when it supplies this coverage. The CLI is
not a backup scheduler, uploader, repository or retention engine. Unknown
answers stay unknown. Agree numerical RTO (elapsed recovery time) and RPO
(maximum acceptable loss window); the fixture's example limits are not
production targets.

## One recovery set

Give all components one snapshot ID and consistent recovery point:

| Component | Preserve and verify |
| --- | --- |
| Database | Entire database, migrations, catalog, access state, settings, translations/tags, Trash records, authentication and optional subsystem rows |
| Originals | Configured gallery tree, original/companion files, nested structure, covers, gallery-owned assets and access-policy files |
| Configuration | Config, secrets and external key material through encrypted backup/vault custody; never CLI evidence contents |
| Persistent data | Relevant `data/`, especially `data/gallery-trash/`, `data/admin-log-archives/`, and configured external storage |
| Custom assets | Installation branding/theme files, custom CSS and locally owned assets outside galleries |
| Application | Exact release/archive, version, managed-file manifest, migrations, deployment recipe and PHP/extensions |

Trash rows and payloads are one unit. Older installations may retain
`cache/gallery-trash/`; review existing Trash storage behavior before omitting
it. Log archives contain history removed from the live database. Neither is
disposable thumbnail cache. Do not assume all of `cache/` or `data/` is
regenerable.

Generated thumbnail sizes/formats, authorized download artifacts and ordinary
render caches may be rebuilt from verified originals through existing services.
Originals, metadata, access policy, Trash payloads, assets and logs cannot.
Include derivatives or a warm-up plan if rebuilding would breach RTO. Measure
representative regeneration count/bytes, elapsed time, peak storage, CPU/I/O
limits and hosting cost in isolation; leave unknown values explicit. Exercise
both permanent `progressive` and `responsive` renderers.

## Consistency and off-host storage

1. Prefer provider snapshots explicitly coordinating database and filesystem
   state across all storage volumes. Crash-consistent disks alone do not
   establish application consistency.
2. Otherwise arrange an approved bounded maintenance window. Stop
   browser/classic uploads, WebDAV, edits/deletes/Trash, ingestion/migration,
   scheduled/cron workers, request-triggered maintenance, integrations and
   updater activation. Block new work and let active writes finish. Name the
   operator who reopens service.
3. Use the provider's established database backup and filesystem snapshot/export
   under that write barrier. Record start/end and shared recovery point.
   Independently dumping SQL and copying a changing tree is insufficient.
4. Capture component receipts, exact application manifest, baseline counts and
   original sample hashes while source state is stable. Retain the previous
   known-good set if components are uncertain or partial. Never derive expected
   evidence from the later restored files.
5. Transfer with existing encrypted off-host tooling; verify provider
   checksums/receipts there and confirm key material remains separately
   recoverable. Resume writers after the provider's safe snapshot/export point
   rather than waiting unnecessarily for network transfer.
6. Retain multiple generations, verify immutability/deletion protections, and
   keep evidence outside the host's failure domain. Hashes do not prevent
   simultaneous replacement of payload and receipt.

These procedures require the hosting owner's authority. The CLI does not stop
production jobs or perform these mutations.

## Restore into isolation before starting PHP

Use a fresh VM/container or separate machine/database without production mounts,
aliases or credentials. Keep original encrypted media and receipts intact and
read-only where practical.

Before starting restored PHP, deny host/network egress to SMTP,
HTTP/API/OAuth and production databases. Remove restored schedulers and workers
including web-cron, and disable request maintenance, mail and integrations
through supported controls. A local mail sink is optional. Bind HTTP to a
restricted private interface and disposable hostname with no public DNS or
production cookies. Apply these barriers to every worker.

Restore only with existing provider tooling into the fresh target. Supply
isolated configuration privately. Replace or disable production credentials
and DB/SMTP/API/OAuth/WebDAV destinations. Disable external upload clients and
use disposable local storage. [The marker is an attestation](RECOVERY_ASSURANCE.md#isolated-validation);
network and process isolation must already be in force.

Restore the database and original application version before upgrades. Restore
originals, persistent data, assets and web-server protections from the same set.
Verify ownership/permissions and that configuration, `data/`, Trash and archives
are not publicly downloadable on the chosen web server.

Generate the marker and observations following
[RECOVERY_ASSURANCE.md](RECOVERY_ASSURANCE.md). Use existing model-backed
reports/diagnostics for counts and relationships. Never point diagnostics or
migration tools at production to obtain drill evidence. If the restored release
actually needs schema work, use its existing migration runner only after
isolation, recording pre/post state and reassessing the baseline. Validation
itself does not migrate anything.

Follow the [operator evidence matrix](RECOVERY_ASSURANCE.md#isolated-validation).
Include configured NSFW/share/access, actual browser/DB checks and restoration
of representative Trash metadata, access and assets. Use a second disposable
copy for mutations or undo them before the final baseline. Measure from
retrieval/preparation through checks. Retain backup age, agreed targets,
pass/fail/pending and sanitized receipts. Leave unavailable checks pending.
The responsible operator validates automatic comparisons against private
browser/DB evidence. Repeat on the owner-agreed schedule and after material
hosting, storage, backup or schema change.

## Update rollback decision

Updater rollback restores application files. It does not reverse database
migrations or changes to photographs, Trash and other persistent state.

| Situation | Decision |
| --- | --- |
| Pre-activation failure, live state unchanged | Review updater state and use its existing retry/cancel workflow |
| Activated files, prior code demonstrably compatible with current schema/data | Existing file rollback may apply; verify compatibility and smoke checks in isolation |
| Incompatible migration, or compatibility unknown | Keep writes stopped; recover a complete coordinated set into a new isolated target and validate |
| Lost host, missing originals, inconsistent database/files | Restore the complete set; file rollback alone cannot repair it |

Do not infer compatibility from version numbering, updater success or a matching
manifest. Review migrations/release changes with the existing updater owner.
Preserve failed-installation evidence and recovery media. Production cutover,
rollback, DNS changes, credential rotation and acceptance of data loss require
the incident owner's separate decision; the CLI does not authorize or implement
them.

## Handoff and retention

Keep the recovery inventory, provider receipts, original sample hashes,
isolation attestation, all validation attempts, operator-report digest and
acceptance in restricted off-host storage. Keep secrets under existing encrypted
custody rather than in the evidence bundle. Record unresolved coverage and
breached targets explicitly.

This implementation establishes repeatable tooling behavior with synthetic
fixtures. Real recovery assurance remains pending until an operator retrieves a
representative off-host set, restores it into isolation, verifies
database/application behavior, and meets agreed targets.
