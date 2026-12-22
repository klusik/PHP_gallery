# Catalog preservation during gallery creation

Project: PHP Gallery  
Author: Rudolf Klusal

Create never deletes catalog rows. If the folder is missing or unsafe to
observe while the catalog owns it or a descendant, refuse HTTP 409
`gallery_catalog_conflict` with the existing gallery ID in canonical metadata.

Check configured storage, permissions and recent FTP/restore. Return a
displaced directory to its original path and use discovery for intended changes.
Back up before explicit catalog maintenance. Use authorized deletion/Trash if
the old gallery should go, restoring storage first where necessary. Repeated
create attempts cannot clean the catalog.

An intentional Admin or linked WinApp create may pick a numbered sibling only
when a registered base gallery has a healthy directory. Keep the requested
title. [Operation-key replay](ADMIN_OPERATION_KEYS.md#request-contract) returns
the original receipt. Refuse unregistered base entries or unverified absence.
Require stable readable parent enumeration and exclusive mkdir under a still
existing parent.

Coverage includes a disposable HTTP journey that displaces an uploaded gallery
with a child, checks original identities/rows/hash after a refused create,
restores
the folder, and continues editing and Trash restoration. No production storage
is moved by the test runner.
