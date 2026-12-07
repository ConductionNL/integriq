# Word and Excel add-in: send a document to intake

People who work in Word or Excel send the open document to Integriq from a task pane. The document becomes an intake message on the **Word or Excel document** channel (`office-document`) and goes through the routing rules like a Teams message or a form submission: a rule on its title or its application opens the case type it names, with the document attached. A document no rule matches waits in the intake inbox with its file.

## For administrators

1. Open **Administration settings → Integriq → Connections → Outlook add-in** and choose **Download the Word and Excel add-in manifest**. The file names this instance as the task pane's address; its add-in id stays the same on every download and differs from the Outlook add-in's.
2. Deploy the manifest through Microsoft 365 centralized deployment (Microsoft 365 admin center → Integrated apps → Upload custom apps).
3. Add a routing rule on the channel `office-document`, for example: condition `fields.title` contains `Aanvraag`, target the permit case type. A rule can also read `fields.host` (`word` or `excel`) and `fields.fileName`.
4. Grant the action **Send a Word or Excel document to intake** (`intake.document`) to the groups that may send. It is seeded for administrators only.

## For people in Word or Excel

1. Open the document and choose **Integriq** on the ribbon.
2. The first time, choose **Sign in to Nextcloud**. After signing in, the pane remembers you in its own storage, never in the document. **Sign out** forgets it.
3. Check the **Title** (it starts as the file name) and choose **Send to intake**. The pane says whether the document opened a case or waits in the intake inbox.

The pane needs a Word or Excel that can hand over the whole document (File requirement set 1.1): Word and Excel on the web, or a current desktop version.

## How it works

- `GET /apps/integriq/office/manifest.xml` (administrators): a TaskPaneApp manifest for the Document and Workbook hosts, permission `ReadDocument`.
- `GET /apps/integriq/office/pane` (public): the pane. It loads Office.js from Microsoft and may be framed by `*.officeapps.live.com`, `*.office.com`, `*.sharepoint.com` and `onedrive.live.com`; that relaxation applies to this route only.
- `POST /apps/integriq/api/office-intake/document` (signed in, `intake.document`): `file`, `title` and `host`. The same person sending the same document twice is one message, so the case app answers the first case.

Spec: `openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md` (REQ-ODI-001).
