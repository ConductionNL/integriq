# iBabs push uploads the bijlagen and a DOCX voorstel as PDF

## Why

`IBabsConnectorService::pushProposal` documented the voorstel document and its bijlagen but only sent the metadata, so the vergaderstuk in iBabs arrived without its documents. The spec requires the bijlagen to be uploaded to the same vergaderstuk and a DOCX voorstel to be converted to PDF first (REQ-RIS-002).

## What changes

- The proposal may carry `document` (the voorstel) and `bijlagen`, each entry a Nextcloud file (`{fileId}`) or inline content (`{name, content, mimeType?}`).
- A new `ProposalDocuments` service reads those entries. A DOCX voorstel is converted to PDF through Nextcloud's conversion manager (`OCP\Files\Conversion\IConversionManager`, provided by Nextcloud Office); the converted copy is read and deleted, so the zaak folder stays as it was. The spec's "Docudesk converts" is met by that generic Nextcloud abstraction, not by a call into another app.
- All documents are read before anything is sent, so an unreadable or unconvertible document leaves iBabs untouched.
- After the vergaderstuk is created, the voorstel and each bijlage are uploaded to `documents/{id}/attachments` as multipart, typed `voorstel` or `bijlage`. The first failed upload stops the push; the result names the file, keeps the vergaderstuk id and lists the files already uploaded (`uploaded`).

## Impact

- `lib/Service/IBabsConnectorService.php`, `lib/Service/IBabsConnectorServiceInterface.php`, new `lib/Service/ProposalDocuments.php`.
- Tracking story: ConductionNL/integriq#6194.
