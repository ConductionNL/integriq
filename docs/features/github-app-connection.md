# Connect GitHub with a GitHub App

integriq talks to GitHub as a **GitHub App installation**, never as a person.
There is one way to set that up: register the App from the `github-app`
source. integriq creates the App on GitHub for you, stores its key in
OpenRegister's credential broker for your organisation, and switches the
GitHub API source over to it once the App is installed.

Why an App and not a personal access token: an App's rights are limited to
the repositories you pick, its tokens live one hour, and nothing stops working
when a colleague leaves. integriq refuses a personal access token as the App's
key.

## Before you start

- Administrator rights in Nextcloud, and owner rights in the GitHub
  organisation that will own the App.
- The `github-app` configuration package is imported, so the `github-app`
  source exists. Without it the GitHub App section says so.
- You have an active organisation in OpenRegister. The App's credential
  belongs to the `github-app` source's organisation, or to your active
  organisation when the source has none. The sync service account
  `integriq-sync` is made a member of that organisation, so the flows that
  run as it can use the App.

## Create and install the App

1. In Nextcloud, open **Administration settings**, **Integriq**, tab
   **Connections**, section **GitHub App**.
2. Under **Who owns the app**, pick **An organisation** and type its name as
   it appears in the GitHub address (for example `ConductionNL`), or pick
   **My personal account**. integriq checks with GitHub that the organisation
   exists before your browser leaves.
3. Optionally fill in **App name**. It starts as `<your Nextcloud's name>
   integriq`. App names are unique on all of GitHub: if GitHub says the name
   is taken, come back and pick another one.
4. Click **Register app**. integriq hands your browser to GitHub (click
   **Continue to the provider** if it does not go on by itself). GitHub opens
   its own page with every setting filled in. Click **Create GitHub App**
   there.
5. GitHub sends you back to integriq. integriq stores the App id, private key,
   webhook secret and client secret in one credential in the OpenRegister
   credential broker, at organisation scope. You never see them. integriq
   then opens the App's **Install** page on GitHub.
6. Choose **Only select repositories** and pick the repositories integriq may
   touch, or choose **All repositories**. Click **Install**.
7. GitHub sends you back to the **Connections** tab, which says the App is
   installed and connected. The `github-app` source now holds the
   registration (`configuration.registration.state`: the credential id, the
   App's public facts and `installed: true`) and references the credential
   from its authentication. The `github-api` source prefers `github-app`
   from now on.

Good to know:

- The start of a registration is valid for one hour and works once, and only
  for the administrator who pressed the button. A stale or someone else's
  start is refused, and the Connections tab shows why.
- If your Nextcloud is not reachable from the internet (`localhost`, a
  private address or a `.local` name), the App is created **without a
  webhook and without events**, because GitHub refuses a webhook address it
  cannot reach. Creating, installing and polling still work.
- If you are logged out on the way back, Nextcloud asks you to log in and
  then continues.

## Connect an App you made by hand

Open **I already created the app at the provider** in the same section, fill
in `appId`, `privateKeyPem` (the whole `.pem` file), `installationId` and, if
you have them, `webhookSecret`, `clientId` and `clientSecret`, and click
**Connect this app**. integriq stores them the same way as a created App: one
organisation credential, referenced from the `github-app` source.

The App needs these repository permissions and events:

| integriq feature | Repository permissions | Events |
| --- | --- | --- |
| GitHub issues sync | Issues: **Read and write**. Metadata: **Read-only**. | Issues, Issue comment, Label |

## Tokens and the request budget

integriq signs a short App token (valid 9 minutes) with the private key and
exchanges it for an installation token. It keeps that token in memory only
and fetches a new one 2 minutes before it expires. Nothing is written to the
database or the log.

## Disconnect the App

1. Open **Administration settings**, **Integriq**, tab **Connections**,
   section **GitHub App**.
2. Click **Disconnect the app**.
3. integriq removes the App's credential from the broker and clears the
   registration on the `github-app` source, so `github-api` stops preferring
   it. If the broker keeps the credential, the section says so: remove it
   under the OpenRegister credentials.
4. Delete the App on GitHub (the App's settings, **Advanced**, **Delete
   GitHub App**), or uninstall it from the repositories.

After that you can register a new App.

An instance upgraded from a version with the old GitHub App screen loses that
screen's stored connection on upgrade, together with its personal credential.
Register the App again as described above.

## Next step

Set up the GitHub issues sync, which uses the App through the `github-api`
source: import the `github-issues` configuration package and open its flows.

The same rule holds for Gmail in Nextcloud Mail: own the OAuth client. See
[Connect Google (Gmail) with your own OAuth app](google-oauth-app.md).
