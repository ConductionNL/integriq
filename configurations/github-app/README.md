# GitHub App

A source template for a GitHub App this instance creates and connects itself.

1. Import `sources/github-app.json`. Set `configuration.registration.webhookFlow` to the flow whose webhook trigger receives GitHub's deliveries, or leave it empty.
2. Start the registration: `POST /apps/integriq/api/sources/{id}/app-registration/start` with `ownerType` (`organization` or `user`), `organization` and an optional `name`. The page posts the manifest to GitHub.
3. GitHub creates the App and sends the browser back. integriq stores the App id, private key and webhook secret in one broker credential and points `configuration.authentication.credential` at it.
4. Install the App on GitHub. GitHub sends the browser back once more and integriq records the installation id on the credential.
5. Enable the source. Calls carry an installation token minted by the signed JWT exchange.

No secret is committed or written to the source.
