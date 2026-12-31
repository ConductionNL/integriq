# Tasks: provider-app-registration

- [x] 1. `Service/AppRegistration/*`: start (manifest, action, nonce), callback (code exchange, credential, facts, install redirect, install callback) (REQ-PAR-001). Test: `tests/Unit/Service/AppRegistration/AppRegistrationTest.php`.
- [x] 2. Routes `app-registration/start` and `app-registration/callback`, template `app-registration` (REQ-PAR-001). Test: the same file.
- [x] 3. `configurations/github-app` template, proved against `GitHubAppManifest`, `GitHubAppConversion` and `GitHubAppTokenProvider` (REQ-PAR-001). Test: the same file.
- [ ] 4. Newman against a fake provider. Needs a running instance and the mock server WP6 task 6.5 builds.
- [ ] 5. Switch the Koppelingen tab's "GitHub App aanmaken" to the generic routes, then WP7 deletes `Service/GitHubApp/**` and its controllers. Needs a human check on a live instance with github.com.
