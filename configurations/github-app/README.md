# GitHub App

A configuration package with one source: a GitHub App this instance creates and connects itself.

1. Import the package: choose this folder (or a zip of it) on the import screen, or run `occ integriq:config:import` on it. Install it before or with `github-issues`, whose `github-api` source hands over to it. Its `configuration.registration.webhookFlow` is `github-webhook`, the github-issues package's receiver; set it to another flow whose webhook trigger receives GitHub's deliveries, or empty it for no webhook. A source that declares `preferSource: {source: github-app}` hands its flow calls to this source once the installation is recorded.
2. Start the registration: `POST /apps/integriq/api/sources/{id}/app-registration/start` with `ownerType` (`organization` or `user`), `organization` and an optional `name`. The page posts the manifest to GitHub.
3. GitHub creates the App and sends the browser back. integriq stores the App id, private key and webhook secret in one broker credential and points `configuration.authentication.credential` at it.
4. Install the App on GitHub. GitHub sends the browser back once more and integriq records the installation id on the credential.
5. Enable the source. Calls carry an installation token minted by the signed JWT exchange.

No secret is committed or written to the source.
