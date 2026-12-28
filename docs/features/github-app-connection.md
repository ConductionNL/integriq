# Connect GitHub with a GitHub App

integriq talks to GitHub as a **GitHub App installation**, never as a person.
You create one App, install it on the repositories integriq may touch, and
store its values once as a **GitHub App connection**. Every GitHub feature in
integriq uses that connection by its id. The issue-tracker sync is the first.

Why an App and not a personal access token: an App's rights are limited to
the repositories you pick, its tokens live one hour, and nothing stops working
when a colleague leaves. integriq refuses a personal access token outright.

## Quick route: Create GitHub App

This is the route to take. integriq creates the App for you, so you do not
copy any value by hand.

Before you start on a cloud instance, check two things: integriq is installed
there, and OpenRegister is version 2.2.0-beta.1 or newer (it holds the App's
key). If the credential broker cannot store an App, integriq says so before
anything is created on GitHub.

1. In Nextcloud, open **Administration settings**, **integriq**, tab
   **Connections**, section **GitHub App connection**.
2. Under **Who owns the App**, pick **A GitHub organisation** and type its
   name as it appears in the GitHub address (for example `ConductionNL`), or
   pick **My personal GitHub account**.
3. Check **App name**. It starts as `<your Nextcloud's name> integriq`. App
   names are unique on all of GitHub: if GitHub says the name is taken, come
   back, change it and press the button again.
4. Click **Create GitHub App**. GitHub opens its own page with every setting
   already filled in. Click **Create GitHub App** there too.
5. GitHub sends you back to integriq, which stores the private key, the
   webhook secret and the client secret straight in the OpenRegister
   credential broker. You never see them. It also puts the webhook secret on
   the `github-issues-webhook` connection (replacing a secret set there by
   hand, keeping its account), and points the issue sync at the new App when
   no App was chosen for it yet. integriq then opens the App's **Install** page
   in GitHub.
6. Choose **Only select repositories** and pick the repositories integriq may
   touch, or choose **All repositories** if integriq may touch every
   repository of the owner. Click **Install**.
7. GitHub sends you back to the Connections tab. integriq records the
   installation and runs the connection test. A green note means the App, its
   key and the installation work for you, right now. Until OpenRegister lets
   background jobs read the key without a signed-in user, the scheduled issue
   sync on a cloud instance may still fail to read it; check the sync's
   journal after its first run.

Good to know:

- The start of a creation is valid for one hour and works once, and only for
  the administrator who pressed the button. A stale or someone else's start
  is refused with "Start again with Create GitHub App".
- If your Nextcloud is not reachable from the internet (`localhost`, a private
  address or a `.local` name), the App is created **without a webhook and
  without events**: GitHub refuses a webhook address it cannot reach, even a
  switched-off one. integriq says so. Creating, installing and polling still
  work. Once the instance has a public address, open the App's settings on
  GitHub, tick **Active** under **Webhook**, set the webhook URL (see step 1.6
  below) and a webhook secret, subscribe to the events **Issues**, **Issue
  comment** and **Label**, and put the same secret on the
  `github-issues-webhook` connection (step 3.4).
- If GitHub created the App but integriq could not store it, the message
  names the App. Open the App's settings on GitHub, generate a private key and
  set a webhook secret, install it, and connect it under **I already have an
  App**. Or delete the App on GitHub and start again.
- Every address GitHub sends your browser to is an integriq address, never
  the root of your Nextcloud, so it does not matter which app your Nextcloud
  opens by default. If you are logged out on the way back, Nextcloud asks you
  to log in and then continues.
- **I already have an App** takes the App id, the installation id, the
  webhook secret and the `.pem` file of an App you made before, stores them in
  the broker and runs the test.

The sections below are the manual route, and explain what the quick route
does for you.

## What you need

- Owner rights in the GitHub organisation.
- Administrator rights in Nextcloud.
- The address of your Nextcloud, written below as `<nextcloud>`.

## 1. Create the App in GitHub

1. In GitHub, open your organisation, then **Settings**.
2. In the left menu, open **Developer settings**, then **GitHub Apps**.
3. Click **New GitHub App**.
4. **GitHub App name**: a name people recognise, for example
   `integriq-<your organisation>`.
5. **Homepage URL**: your Nextcloud address.
6. **Webhook**: tick **Active**.
   - **Webhook URL**: the address of the consumer that receives the events.
     For the GitHub issues flows this is the hook address of the `github-webhook`
     flow, shown on that flow's page in Integriq.
   - **Webhook secret**: generate a long random value, for example with
     `openssl rand -hex 32`. Keep it for step 3.
7. **Permissions**: set the repository permissions from the table below for
   every integriq feature you will use. Leave everything else on
   **No access**.
8. **Subscribe to events**: tick the events from the same table.
9. **Where can this GitHub App be installed?**: choose **Only on this
   account**.
10. Click **Create GitHub App**. GitHub shows the App's settings page.
11. Note the **App ID** at the top of that page.
12. Scroll to **Private keys** and click **Generate a private key**. Your
    browser downloads a `.pem` file. This file is the App's password: keep it
    out of mail, chat and repositories.

### Permissions per integriq feature

| integriq feature | Repository permissions | Events |
| --- | --- | --- |
| Issue-tracker sync | Issues: **Read and write**. Metadata: **Read-only** (GitHub sets this one itself). | Issues, Issue comment, Label |

A feature that needs more than the App may do is named in the connection
test (step 4), so you can fix it before its first run fails.

## 2. Install the App on the repositories

1. On the App's settings page, open **Install App** in the left menu.
2. Click **Install** next to your organisation.
3. Choose **Only select repositories** and pick the repositories integriq may
   read and write. Start with one test repository.
4. Click **Install**.
5. GitHub opens the installation's page. Its address ends in
   `/settings/installations/<number>`. That number is the **installation id**.

## 3. Store the connection in Nextcloud

The App id, installation id, private key and webhook secret go into
OpenRegister's credential broker as **one** credential. The broker keeps the
value encrypted and never shows it again, not in the API and not in a log.

1. Create an **inject-only** credential, allowed for app `integriq`, whose
   value is this JSON object:

   ```json
   {
     "appId": 123456,
     "installationId": 456789,
     "privateKeyPem": "-----BEGIN RSA PRIVATE KEY-----\n...\n-----END RSA PRIVATE KEY-----\n",
     "webhookSecret": "<the secret from step 1>"
   }
   ```

   Paste the whole `.pem` file into `privateKeyPem`, with its line breaks
   written as `\n`. `webhookSecret` is optional in the credential; the
   connection test reports whether it is there.
2. Note the credential's id. This id **is** the connection id.
3. Give the id to each feature that uses GitHub:
   - Issue-tracker sync: Nextcloud **Administration settings**, **integriq**,
     tab **Connections**, section **Issue sync**, field **GitHub App
     credential** (stored as `credentialId` in app config
     `issue_tracker_sync`).
4. Put the same webhook secret on the consumer that verifies the feature's
   webhook. (An App made with the quick route had its secret put there for
   you, and that secret cannot be copied out of the broker. To set one by
   hand, set a new secret in the App's settings on GitHub first.) For the issue-tracker sync that is integriq's
   `github-issues-webhook` consumer, signature scheme `github`, header
   `X-Hub-Signature-256`. integriq refuses unsigned or wrongly signed
   deliveries.

Do not use a host-locked proxy credential: integriq must sign the App's token
request itself, so the connection needs the inject-only kind.

## 4. Test the connection

1. In Nextcloud, open **Administration settings**, **integriq**, tab
   **Connections**.
2. In section **GitHub App connection**, fill in the connection id under
   **GitHub App credential**.
3. Click **Test connection**.

Or send the connection id to the admin endpoint:

```bash
curl -u admin -X POST \
  -H 'OCS-APIREQUEST: true' -H 'Content-Type: application/json' \
  -d '{"credentialId": "<connection id>"}' \
  https://<nextcloud>/index.php/apps/integriq/api/github-app/connections/test
```

The test makes three read-only calls, and stops at the first that fails:

| Step | Call | Proves |
| --- | --- | --- |
| `app` | `GET /app` with the App's signed token | The private key and the App id belong together. |
| `installation` | `GET /app/installations/<id>` | The installation belongs to this App. Gives the permissions and events granted. |
| `repositories` | `GET /installation/repositories` with an installation token | The token exchange works. Lists the repositories the App may see. |

A passing test answers `"ok": true` with the App's name, the organisation, the
granted permissions and events, the repositories, whether a webhook secret is
stored, and `warnings`: per integriq feature, what the App still lacks. An
empty `warnings` object means every feature has what it needs.

A failing test answers `"ok": false` with the `step` that failed:

| `step` | Check |
| --- | --- |
| `credential` | The credential exists, is inject-only, is allowed for `integriq`, holds the JSON above, and the key is the `.pem` file and not a personal token. |
| `app` | The App id matches the App whose private key you stored. |
| `installation` | The installation id is from step 2 and the App is still installed. |
| `token` or `repositories` | The installation is not suspended, and GitHub is reachable from the Nextcloud server. |

No answer contains the key, a token or the webhook secret.

## Tokens and the request budget

integriq signs a short App token (valid 9 minutes) with the private key and
exchanges it for an installation token. It keeps that token in memory only and
fetches a new one 2 minutes before it expires. Nothing is written to the
database or the log.

All features that share one App share its hourly request quota. The
issue-tracker sync stops a run when fewer than 500 requests remain and picks
up after GitHub's reset time.

## Rotate the private key

Do this once a year, and at once when a key may have leaked.

1. On the App's settings page, under **Private keys**, click **Generate a
   private key**. GitHub now has two valid keys.
2. Replace `privateKeyPem` in the credential with the new file.
3. Run the connection test. It must pass.
4. Back in GitHub, click **Delete** next to the **old** key.
5. Delete the downloaded `.pem` files from your computer.

Rotate the webhook secret the same way: set a new secret in GitHub and in both
places from step 3, then send a test delivery from the App's **Advanced** tab.

## Disconnect the App

Use this when you created the App on the wrong account, or when you stop
using it.

1. Open **Settings**, **Administration**, **integriq**, tab **Connections**.
2. In the GitHub App section, click **Disconnect** and confirm.
3. integriq forgets the App, removes its credential from the vault and
   stops pointing the issue sync at it. If the vault keeps the credential,
   the screen says so: remove it under the OpenRegister credentials.
4. Click **Open the App on GitHub** and delete the App there (**Advanced**,
   **Delete GitHub App**), or uninstall it from the repositories.

After that you can create or connect a new App.

## Next step

Set up the first feature that uses the connection: the
[issue-tracker sync](issue-tracker-sync.md), starting with a dry run.

The same rule holds for Gmail in Nextcloud Mail: own the OAuth client. See
[Connect Google (Gmail) with your own OAuth app](google-oauth-app.md).
