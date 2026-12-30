# Flows of an imported package run as the importing administrator

## Why
The 16 flows that integriq's packages ship carry `"runAs": ""`. OpenRegister refuses to publish a trigger without one and does not fall back to the flow's owner, so none of them could be published as shipped.

## What changes
When a configuration is imported, an empty `runAs` on a flow node is set to the user doing the import. A `runAs` the package names is kept. An import without a signed-in user (the command line) leaves it empty. Decided by Ruben on 27 Dec 2026 (integriq#5461).

## Out of scope
A prompt that lets the administrator pick another user at import time.
