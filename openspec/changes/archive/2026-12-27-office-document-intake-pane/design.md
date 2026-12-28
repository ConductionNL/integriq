# Design: office-document-intake-pane

## D1 A channel, not the mail intake

The Outlook pane posts an EML to the mail intake, which links a mail to the
case it mentions. A Word or Excel document mentions nothing a mail detector
reads, and REQ-CRS-25 routes by title. So the document goes through the
intake channels (`IntakeRoutingService`), whose rules already match on
`text` and `fields.<name>` with `equals`, `contains`, `exists` and `in`.
A rule "channel `office-document`, `fields.title` contains `Aanvraag`, target
the permit case type" is the scenario.

## D2 One message per person and document

`externalId` is `sha256(uid + "\n" + bytes)`. The same person sending the same
document twice is the same message, so the case app answers the first case
(dossiq's duplicate check reads channel and external id). A changed document
is a new message.

## D3 Sign-in and credential

Login flow v2 in an Office dialog, as the Outlook pane. Word and Excel offer
no roaming settings; `Office.context.document.settings` is stored inside the
document, so it would ship the app password with the file. The pane keeps the
credential in its own `localStorage`, which Office partitions per add-in
origin.

## D4 Frame ancestors

Word and Excel on the web frame the pane from `*.officeapps.live.com` inside a
SharePoint, office.com or OneDrive page, and `frame-ancestors` checks every
ancestor. The policy lists those four, on the pane route only. The desktop
applications use a web view with no ancestor.

## D5 Its own action

Sending a document opens a case the way an assign does, so it is an ADR-023
action of its own, `intake.document`, seeded admin only. An administrator
grants it per group on the Action authorization screen.
