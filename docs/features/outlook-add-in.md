# Outlook add-in: send a mail to intake

People who read their mail in Outlook send the open message to Integriq from a task pane, without forwarding it to a monitored mailbox. The mail takes the same path as an uploaded `.eml` file (mail intake): Integriq reads the case reference in it and offers it to the case app, which files it with that case or opens a new one. A mail nobody claims waits in the intake inbox.

## For administrators

1. Open **Administration settings → Integriq → Connections → Outlook add-in**.
2. Choose the **mailbox for mail from Outlook**: the mailbox source the mail is filed under. Until one is chosen the pane says so and sends nothing.
3. Choose **Download the Outlook add-in manifest**. The file names this instance as the task pane's address, and its add-in id stays the same on every download.
4. Deploy the manifest through Microsoft 365 centralized deployment (Microsoft 365 admin center → Integrated apps → Upload custom apps). There is no store listing.

Only people who hold the `mail.import` action in Integriq's action authorization can send. Everyone else reads in the pane that an administrator must grant mail import.

## For people in Outlook

1. Open a mail and choose **Integriq** in the message's add-in bar.
2. The first time, choose **Sign in to Nextcloud**. A Nextcloud sign-in window opens; after signing in, the pane remembers you (an app password kept in Outlook's add-in settings). **Sign out** forgets it.
3. Choose **Send to intake**. The pane says whether the mail was filed with the case it mentions, opened a new case, or is waiting in the intake inbox.

The pane needs Outlook on the web or a current Outlook that can hand over the whole mail (Mailbox requirement set 1.14).

## How it works

- `GET /apps/integriq/outlook/manifest.xml` (administrators): the Office add-in manifest. Its task pane URL is `/apps/integriq/outlook/pane` on this instance.
- `GET /apps/integriq/outlook/pane` (public): the task pane. It loads Office.js from Microsoft and may be framed by `outlook.office.com`, `outlook.office365.com` and `outlook.live.com`; that relaxation applies to this route only. The page holds no data, only the mailbox source id and its strings.
- The pane signs in with Nextcloud login flow v2, because a Nextcloud session cookie does not reach the pane in every Outlook client, and posts the mail as `file` to `POST /apps/integriq/api/mail-intake/import` with the configured `sourceId`, as the signed-in user.
- The setting is the app setting `outlook_intake_source` (`GET`/`PUT /apps/integriq/api/admin/outlook-intake-source`, administrators).

Spec: `openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md` (REQ-IRE-004).
