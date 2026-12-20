# Design: one-click "Create GitHub App"

- **Manifest** (`GitHubAppManifest`): `name` (editable, default "<instance name> integriq"),
  `url` (the instance), `hook_attributes` (`url` = the issue webhook route, `active` false when the
  instance is not publicly reachable), `redirect_url` = `integriq.gitHubAppManifest.callback`,
  `setup_url` = `integriq.gitHubAppManifest.installed`, `setup_on_update: true`, `public: false`,
  `default_permissions` / `default_events` = the union over `GitHubAppPermissions::CONSUMERS`.
  The form action is `https://github.com/organizations/<org>/settings/apps/new?state=<nonce>` or
  `https://github.com/settings/apps/new?state=<nonce>` for a personal account.
- **Nonce** (`GitHubAppManifestNonce`): 32 random bytes as hex, stored as a user preference of the
  administrator with its expiry (1 hour). Stored per user, not in the PHP session, so a logged-out
  administrator who goes through the Nextcloud login on the way back still matches. It is consumed
  on first use; a missing, expired or other user's nonce is refused before anything else runs.
- **Conversion** (`GitHubAppManifestFlow::convert`): `POST /app-manifests/{code}/conversions`.
  The answer's `pem`, `webhook_secret` and `client_secret` go straight into one inject-only
  broker credential (provider `generic-private-key`, allowed app integriq, scope personal, owner
  the administrator) in the shape REQ-GHA-001 already reads, with `installationId` still empty.
  Only App id, slug, owner and credential id are kept in app config `github_app_connection`.
- **Install** (`installed`): GitHub sends `installation_id` to `setup_url`. The flow rewrites the
  credential with the installation id (a plain inject-only secret may be rewritten in place) and
  runs the connection test; the administrator lands on the Connections tab with the result.
- **Logged out**: the callbacks are page routes, so Nextcloud's security middleware sends a
  logged-out administrator to the login with `redirect_url` = the full request URI (query included).
- **The hop to GitHub**: Nextcloud's content security policy only lets a page post to its own origin
  (`form-action 'self'`), so the Connections tab cannot post the manifest to github.com itself. It posts
  the owner and name (with the request token) to `integriq.gitHubAppManifest.start`, which answers with a
  blank page (`templates/github-app-manifest.php`) whose own policy adds `https://github.com` as a form
  action and which posts the manifest on at once (a Continue button when scripts do not run), the same
  pattern as the LTI auto-post page.
