# Delta for user-management-and-login

## REMOVED Requirements

### Requirement: Read and update the authenticated user's own profile (REQ-001)

**Reason**: `GET` and `PUT /api/user/me` served only the archived tilburg-woo-ui front end. No caller remains.
**Migration**: Read and edit a profile through Nextcloud itself, or through Portaliq for portal users.

### Requirement: Authenticate via the custom login endpoint with brute-force protection (REQ-002)

**Reason**: `POST /api/user/login` was a second, public login path beside Nextcloud's own. No caller remains.
**Migration**: Sign in through Nextcloud's `/login`, or through Portaliq for portal users.

### Requirement: Terminate the active session on logout (REQ-003)

**Reason**: `POST /api/user/logout` belonged to the removed login path.
**Migration**: Sign out through Nextcloud or Portaliq.

### Requirement: Support credentialed cross-origin browser clients via CORS (REQ-004)

**Reason**: The preflights and the `user_api_allowed_origins` allow-list existed only for the removed routes.
**Migration**: None. A deployment can clear the key with `occ config:app:delete integriq user_api_allowed_origins`.

### Requirement: Sanitise input and harden responses (REQ-005)

**Reason**: `SecurityService` hardened only the removed routes.
**Migration**: None.
