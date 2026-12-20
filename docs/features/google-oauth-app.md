# Connect Google (Gmail) with your own OAuth app

Nextcloud Mail reads Gmail over IMAP and sends over SMTP with OAuth 2.0
(XOAUTH2). For that it needs a Google **OAuth client**: a client ID and a
client secret from a Google Cloud project. Whoever owns that project owns the
consent screen your users see, the list of every account that signed in, and
the power to switch Gmail off for your whole Nextcloud by deleting the client.

So own the client yourself. This is the same lesson as
[Connect GitHub with a GitHub App](github-app-connection.md): the access your
organisation depends on sits in your organisation's account, not in a hosting
party's and not in a colleague's.

How to tell whose client you run today: add a Gmail account in Nextcloud Mail
and read Google's consent screen. It names the app and links its home page. If
that is not your organisation, follow this page.

## What you need

- A Google Workspace account with rights to create projects in your
  organisation's Google Cloud (for example a Workspace super admin).
- Administrator rights in Nextcloud, with the **Mail** app enabled.
- The address of your Nextcloud, written below as `<nextcloud>`.

## Internal or External: choose Internal

Nextcloud Mail asks Google for one scope: `https://mail.google.com/` (full
Gmail access over IMAP and SMTP). Google counts that as a **restricted** scope.
The consent screen's user type decides what that costs:

| User type | Who can sign in | Google review |
| --- | --- | --- |
| **Internal** | Only accounts in your own Google Workspace organisation. | None. No verification and no security assessment, also for restricted scopes. |
| **External** | Any Google account. | Verification by Google, and for a restricted scope a yearly third-party security assessment. While unverified, at most 100 test users, and in the **Testing** status their refresh tokens expire after 7 days, so Gmail stops working every week. |

Choose **Internal** when the Gmail accounts belong to your Workspace domain.
Internal is only offered for a project inside a Workspace organisation; a
project under a personal Gmail account cannot be Internal.

## 1. Create a project

1. Sign in to the Google Cloud console, `https://console.cloud.google.com/`,
   with your Workspace account.
2. In the project picker at the top, click **New project**.
3. **Project name**: a name people recognise, for example
   `nextcloud-mail-<your organisation>`.
4. **Organization**: your Workspace organisation. **Location**: the
   organisation or a folder in it. Not **No organization**: that project
   cannot be Internal and leaves with whoever created it.
5. Click **Create**.

No billing account is needed. The Gmail API and OAuth have no charge.

## 2. Enable the Gmail API

1. With the new project selected, open **APIs & Services**, then **Library**
   (`https://console.cloud.google.com/apis/library/gmail.googleapis.com`).
2. Open **Gmail API** and click **Enable**.

## 3. Set up the consent screen

Google calls this part **Google Auth Platform** (older consoles: **OAuth
consent screen**).

1. Open **Google Auth Platform** (`https://console.cloud.google.com/auth/overview`)
   and click **Get started**.
2. **App name**: what your users should see, for example `<your organisation>
   Mail`. **User support email**: a shared mailbox, not a person.
3. **Audience**: choose **Internal**.
4. **Contact information**: a shared mailbox again. Google writes to it about
   the project.
5. Agree to the policy and click **Create**.
6. Under **Branding**, add your home page and logo if you want them on the
   consent screen. Optional for Internal.
7. Under **Data access**, click **Add or remove scopes** and add
   `https://mail.google.com/`. Save.

## 4. Create the OAuth client

1. In Nextcloud, open **Administration settings**, **Groupware**, and scroll to
   **Gmail integration**. The text there names the redirect URI Nextcloud will
   use. Copy it exactly. It looks like one of these, depending on whether your
   Nextcloud uses pretty URLs:

   ```
   https://<nextcloud>/apps/mail/integration/google-auth
   https://<nextcloud>/index.php/apps/mail/integration/google-auth
   ```

   Nextcloud builds it from its own configured address, so a wrong
   `overwrite.cli.url` or `overwritehost` in `config.php` shows up here first.
2. In Google, open **Google Auth Platform**, **Clients**
   (`https://console.cloud.google.com/auth/clients`), and click **Create
   client**.
3. **Application type**: **Web application**.
4. **Name**: for example `Nextcloud Mail <nextcloud>`. Only you see it.
5. **Authorized redirect URIs**: click **Add URI** and paste the URI from
   step 1. One character off and Google answers every sign-in with
   `redirect_uri_mismatch`. Leave **Authorized JavaScript origins** empty.
6. Click **Create**. Google shows the **Client ID** and the **Client secret**.
   Copy both now: Google shows the secret only once.

## 5. Store the secret in the credential broker

The client secret is a password. Its source of truth is OpenRegister's
credential broker, in keepiq, the same place as every other connection
secret. Nextcloud Mail keeps its own encrypted copy, because Mail reads the
secret from its own settings and cannot ask the broker.

1. Create a credential with provider **Generic OAuth2 client secret
   (app-injected)** (`generic-oauth2`). The value is the client secret only.
2. Put the client ID, the project id and the redirect URI in the credential's
   description. They are not secret, and the next person who rotates this
   needs them.
3. Note the credential's id in your runbook. That is where the secret lives
   from now on; the copy in Mail is the consumer.

Do not paste the secret into a ticket, a chat or this documentation.

## 6. Paste the client into Nextcloud Mail

1. In Nextcloud, open **Administration settings**, **Groupware**, **Gmail
   integration**.
2. Fill in **Client ID** and **Client secret** and click **Save**. Mail stores
   the client ID in app config `mail` / `google_oauth_client_id` and the secret,
   encrypted, in `google_oauth_client_secret`.

From the command line, use Mail's admin endpoint, not `occ config:app:set`:
Mail encrypts the secret before it stores it, and a value written with `occ`
is not encrypted, so every sign-in fails to decrypt it.

```bash
curl -u admin -X POST -H 'OCS-APIREQUEST: true' \
  --data-urlencode 'clientId=<client id>' \
  --data-urlencode 'clientSecret=<client secret>' \
  https://<nextcloud>/index.php/apps/mail/api/integration/google
```

Reading the client ID back is safe with `occ`:

```bash
occ config:app:get mail google_oauth_client_id
```

## 7. Link a Gmail account

1. As a user, open **Mail** and add an account with a Gmail or Workspace
   address.
2. Mail recognises the Google address and shows **Sign in with Google**.
3. Google's consent screen now shows **your** app name. Accept.
4. The pop-up closes and Mail syncs the mailboxes.

Mail asks for offline access, so Google returns a refresh token. Mail stores
it encrypted on the account and uses it to get a new access token a minute
before the old one expires. The user signs in once.

## Rotate the client secret

Do this once a year, and at once when the secret may have leaked. A new secret
for the same client keeps every user's link working: refresh tokens belong to
the client ID, not to the secret.

1. In Google, open the client under **Google Auth Platform**, **Clients**, and
   click **Add secret**. The client now has two valid secrets. Copy the new one.
2. Replace the value of the `generic-oauth2` credential in the broker.
3. Paste the new secret in **Gmail integration** in Nextcloud (or send it to
   the endpoint above) and click **Save**.
4. Check that Mail still syncs: open a Gmail inbox and wait for new mail, or
   look for `Could not refresh Google OAuth token` in the Nextcloud log.
5. Back in Google, disable the old secret, then delete it.

## Switching from an existing client

If Gmail already works on your Nextcloud through someone else's client, every
linked account holds a refresh token issued to **that** client. Google refuses
those tokens for any other client ID. So switching means: **every user re-links
Gmail once**. Nothing else is lost: mail stays on Google, and the account,
its folders and its settings in Nextcloud stay as they are.

What happens in Nextcloud the moment you save a new client ID: Mail sends the
old refresh token with the new client's ID and secret, Google refuses, and Mail
logs `Could not refresh Google OAuth token for account <id>`. The account keeps
its expired access token, so it stops syncing and sending within the hour. The
user sees a failing account, not a prompt to sign in again.

Switch in this order:

1. Do steps 1 to 5 above. Nothing changes for users yet.
2. Tell users the day and time, and what to do after it: "Open Mail, open
   **Account settings** for your Gmail account, under **Mail server** click
   **Reconnect Google account**, and accept." That button reuses the account,
   so nobody has to add it again.
3. At that time, do step 6: save the new client in Nextcloud.
4. Re-link one account yourself and check it syncs.
5. Watch the log for `Could not refresh Google OAuth token` and the account ids
   in it. Those are the users who have not re-linked yet. Remind them.
6. When the log is quiet, ask the owner of the old client to delete it, or to
   remove your Nextcloud's redirect URI from it. Until then that party could
   still offer your users a consent screen in your name.

Users can also see and revoke the old app themselves in their Google account
under **Security**, **Your connections to third-party apps & services**.

## Remove a third-party client

When you are not switching to a client of your own but just stopping
(for example because users move to app passwords):

1. In **Gmail integration**, click **Unlink**. Mail deletes the client ID and
   secret from its settings.
2. Linked Gmail accounts stop refreshing and stop syncing. Users either remove
   the account or edit it to use an app password.
3. Ask the client's owner to remove your redirect URI, and delete the
   `generic-oauth2` credential if you made one.

## Next step

Create the project as Internal under your own Workspace (steps 1 to 3) today;
it changes nothing for users until you save the client in step 6. Then plan the
re-link moment with your users. For GitHub, the same move is
[Connect GitHub with a GitHub App](github-app-connection.md).
