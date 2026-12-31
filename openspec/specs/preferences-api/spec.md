---
status: done
---

# preferences-api Specification

## Purpose
Provides a per-user preferences API that stores and retrieves preference values scoped to the authenticated user within a sanitized `pref_` key namespace. Reads return the stored value or a default when unset, writes persist non-empty values and clear the preference when an empty string is supplied, and both reject unauthenticated requests and invalid keys.

@e2e exclude backend per-user preferences API (controller auth + key sanitization, no browser UI) — covered by Newman/PHPUnit

## Requirements
### Requirement: Get user preference (REQ-PREF-001)
The system SHALL return a stored per-user preference value for a given key (scoped to the current user), or a default when unset. The get-preference endpoint MUST require an authenticated user, MUST sanitize the requested key to a safe charset within the `pref_` namespace, and MUST return the stored value (or null when unset). An unauthenticated request MUST be rejected and an invalid key MUST yield a bad-request response.

#### Scenario: Unauthenticated read rejected
- **GIVEN** no logged-in user
- **WHEN** get-preference is called
- **THEN** the response MUST be 401 Unauthorized

#### Scenario: Key is sanitized
- **GIVEN** a key containing unsafe characters
- **WHEN** the value is read
- **THEN** only the sanitized key within the `pref_` namespace MUST be consulted

### Requirement: Set user preference (REQ-PREF-002)
The system SHALL persist a per-user preference value for a given key scoped to the authenticated user. The set-preference endpoint MUST require an authenticated user, MUST sanitize the key, MUST store a non-empty value, and MUST clear the value when an empty string is supplied; an unauthenticated request MUST be rejected and an invalid key MUST yield a bad-request response.

#### Scenario: Empty value clears the preference
- **GIVEN** an existing stored preference
- **WHEN** set-preference is called with an empty value
- **THEN** the preference MUST be deleted and null returned

### Requirement: The page carries the user's stored preferences (REQ-PREF-003)
The system SHALL provide every preference the signed-in user stored for this app as the initial state `user_preferences`, shaped `{values: {<stored key>: <value>}}` with `values` always a JSON object, on the app's own SPA page only. A key the user never set MUST be absent, and nothing MUST be carried when nobody is signed in, so the shell asks the preferences endpoint as before.

#### Scenario: Stored preferences travel with the page
- **GIVEN** a signed-in user with a stored saved-view menu preference
- **WHEN** the integriq SPA page renders
- **THEN** `user_preferences.values` MUST hold that preference under its stored key

#### Scenario: Nobody signed in
- **GIVEN** no signed-in user
- **WHEN** the preferences are read for the page
- **THEN** nothing MUST be carried

