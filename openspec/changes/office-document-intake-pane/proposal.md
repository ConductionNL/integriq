---
kind: code
depends_on: [messaging-intake-routing-rules]
---

# Proposal: office-document-intake-pane

## Summary

A person working in Word or Excel sends the open document to Integriq from a
task pane, as the Outlook pane does for a mail. The document arrives as an
intake message on a new channel, `office-document`, and goes through the
routing rules every other channel has: a rule on its title or its application
opens the case type it names, and a document no rule matches waits in the
intake inbox with its file. The document is the message's one attachment, so
the case it opens carries it.

## Why

- dossiq capability row `1.9` (REQ-CRS-25, dossiq change
  `capability-rows-say-the-whole-capability` task 1.13): "A case can be started
  from a Word or Excel document", provider integriq. Its scenario: a routing
  rule sends documents titled "Aanvraag" to the permit case type; a user sends
  an open Word document titled "Aanvraag dakkapel"; a permit case exists with
  the document attached.
- `messaging-intake-routing-rules` left a Word, Excel or PowerPoint add-in out
  of scope, on the grounds that a document reaches a case through Nextcloud
  Files. Ruben decided on 7 Dec 2026 to build the Office task pane route
  (the Outlook pane, REQ-IRE-004). The Word and Excel pane is the same add-in
  mechanism, the same sign-in and the same intake, so it is built on that
  decision (coordinator queue, DECISION 2026-12-07, helper-integriq-1).
  PowerPoint stays out: no row asks for it.

## What changes

1. `OfficeDocumentAdapter`, channel `office-document`: the document's title is
   the message text and `fields.title`; `fields.host` is `word` or `excel`;
   the document is the one attachment. No reply leg.
2. `OfficeAddinController`: `GET /office/manifest.xml` (administrators), a
   TaskPaneApp manifest for the Document and Workbook hosts with its own
   stable id per instance; `GET /office/pane` (public), the pane, framed by
   the Office on the web hosts only and loading Office.js from Microsoft only.
3. `OfficeIntakeController`: `POST /api/office-intake/document`, the signed-in
   pane's call. It needs the new ADR-023 action `intake.document` (seeded
   admin only, area "Mail and intake"); `OfficeDocumentIntake` builds the
   message and hands it to `IntakeRoutingService::route()`.
4. `src/office/pane.js`: the Outlook pane's class with a different thing to
   send. It reads the whole document with `getFileAsync` (File 1.1,
   compressed, slice by slice), keeps the credential in its own local storage
   (Word and Excel have no roaming settings, and document settings would
   write the app password into the document) and lets the person correct the
   title before sending.
5. The Outlook add-in section of the admin Connections tab also offers the
   Word and Excel manifest.

## Sibling half

dossiq files the files of a routed message on the case it opens
(`ChannelIntake`, dossiq PR in the same lease). Before that, the case opened
but the files stayed on the integriq message.

## Out of scope

- PowerPoint and Outlook-on-Mac desktop quirks beyond what Office.js offers.
- Sending a document to an existing case by its reference. The routing rules
  open a new case; linking to an existing one stays the mail intake's.
