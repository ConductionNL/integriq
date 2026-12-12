---
kind: code
depends_on: []
---

# Proposal: open-formulieren-attachments-onto-the-case

Follow-up of `open-formulieren-submits-into-its-case` (archived 8 December 2026). The coordinator's decision of 8 December 2026, 09:03Z (delegated by Ruben), on the b-integriq question about `open-formulieren-intake` REQ-005: option (b), keep REQ-005 and build the attachment fetch onto the created case, starting from `DestinationSubmitter`, in a follow-up change.

## Why

Since `open-formulieren-submits-into-its-case` task 1.2 an Open Formulieren submit creates its case through OpenRegister's form submit, in the inbound request. The staging submission that used to receive the attachments, and the copy onto the case after the handoff, are gone (task 1.4). A submission's `attachments` are now read by nobody, so a resident's photo or plan never reaches the case. REQ-005 still promises it.

## What changes

1. **The submitter hands the attachments over.** `OpenFormulierenController::inbound()` passes the payload's `attachments` to `DestinationSubmitter::submit()`. After OpenRegister created the object, `AttachmentHandover` queues one `FetchOpenFormulierenAttachmentsJob` with the created object (the answer's first write: id, register, schema), the account the submit ran as, and the refs. The webhook's answer stays OpenRegister's and is not delayed by downloads. A refused submit queues nothing.
2. **The job stores the files on the case.** The job runs as the queued account through the connection's `runAs()` (never as no user, never `runAsSystem()`). `SubmissionAttachmentFetcher` downloads each ref with Nextcloud's HTTP client, which refuses local and private addresses, and stores it through OpenRegister's `FileService::addFile()` on the created object, tagged `open-formulieren-bijlage`. Only `https` URLs without credentials are fetched, at most 50 attachments and 100 MB each. Each attachment's outcome (`stored`, `skipped`, `failed`) is logged; one failure never stops the others.
3. **No second copy.** A redelivered submission answers with the first object (the submission id is the idempotency key), so the job may run twice for one case. A file name the object already has is skipped.
4. **REQ-005 is rewritten** to the path above: no staging object, no copy after a handoff.

## Out of scope

The `ns#Case` contract still has no attachment field; the files live in the case object's folder, which is where OpenRegister and dossiq show them.
