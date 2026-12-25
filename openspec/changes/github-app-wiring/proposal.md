# Proposal: the GitHub App setup wires the sync flows itself

## Why
The github-issues package README still asks for two hand edits after the one-click App
registration: point every flow step that calls `github-api` at the App source, and point the
webhook trigger at the App credential. A hand edit per flow step is exactly what a
configuration package should not need, and a missed step keeps calling with the token.

## What changes
- A source may declare `configuration.preferSource` (`{source, whenSet}`): once the named source
  holds a value at `whenSet` (a dot path in its configuration), every flow step that names this
  source calls through the preferred one. Until then nothing changes. This is generic: a token
  source and an app source for the same provider stay two alternatives, chosen at run time.
- The source-webhook-ensure step treats a source whose preferred source is connected as inactive,
  so its own hooks are removed: the app receives the provider's deliveries itself.
- The github-issues `github-api` source prefers `github-app` once its registration records the
  installation (`registration.state.installed`). The `github-app` source gets the slug
  `github-app` and names `github-webhook` as its `webhookFlow`, so the manifest's webhook address
  is that flow's trigger and no separate webhook is registered.

- The `github-webhook` trigger lists the App credential (now named `github-app`) as a
  `verification.alternatives` entry with `secretSelector: jsonMember:webhookSecret`, next to the
  plain `github-issues-webhook-secret`. This needs OpenRegister's webhook verification
  alternatives (openregister change `webhook-verification-alternatives`); an older OpenRegister
  ignores the key and keeps verifying with the plain secret.

## Not in this change
- The admin screen listing the App's installed repositories.

## Impact
No provider-specific code. A source without `preferSource` behaves exactly as before.
