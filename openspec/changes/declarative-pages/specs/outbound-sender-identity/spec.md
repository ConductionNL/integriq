## MODIFIED Requirements

### Requirement: REQ-OSI-014 Opt-outs live in a table integriq owns

The opt-out list page SHALL be a manifest index page over the endpoint entity source (`GET /api/outbound/opt-outs`), read only, and SHALL NOT be a routed `type: "custom"` page. The rest of this requirement is unchanged: opt-outs are stored in integriq's own table, and the list MUST be readable by administrators only.

#### Scenario: The opt-out list is a shared index page
- **GIVEN** the opt-out page on `/outbound/opt-outs`
- **WHEN** the manifest is read
- **THEN** it is `type: "index"` with `entitySource: "endpoint"`, `readOnly: true` and the columns createdAt, address, scope, caseRef and source
- **AND** no `RecipientOptOutsPage` component is registered
- @e2e exclude covered by `tests/vitest/senderIdentityManifest.spec.js` (vitest); the manifest declaration and the registry are asserted, there is no browser surface beyond the shared index page

#### Scenario: A reader who may not see the list is refused
- **GIVEN** a user who is not an administrator
- **WHEN** the opt-out page loads
- **THEN** the endpoint refuses the request and the shared index page says so, as before
- @e2e exclude covered by `tests/vitest/senderIdentityManifest.spec.js` (vitest) for the declared `refusedText`; the refusal itself is the endpoint's administrator check (REQ-OSI-014)
