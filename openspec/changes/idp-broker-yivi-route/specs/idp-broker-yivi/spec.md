# idp-broker-yivi Specification (delta)

## ADDED Requirements

### Requirement: Yivi is a provider on the broker, reached as an OIDC registration (REQ-YIVI-001)

Integriq MUST accept `yivi` as a provider on an `idpRegistration`, and MUST refuse to save a `yivi` registration whose kind is not `oidc-rp`. A `yivi` registration MUST list the Yivi attributes the organisation may ask for (`yiviAttributes`) and MUST state the trust its logins carry (`yiviTrust`, default `low`). *Beheer > Authenticatie* MUST offer Yivi as a provider and MUST show and edit the attribute list.

#### Scenario: an administrator adds Yivi for the municipality
- **WHEN** an administrator adds a registration for provider `yivi`, kind `oidc-rp`, with the bridge's issuer and two attributes
- **THEN** the registration is saved with `yiviTrust` `low`, and the screen lists it with its readiness
- @e2e exclude admin settings screen covered by the e2e of `portal-idp-broker-config`; the save rule is covered by PHPUnit

#### Scenario: Yivi over SAML is refused
- **WHEN** an administrator saves a `yivi` registration with kind `saml-sp`
- **THEN** the save is refused with a message that Yivi needs an OIDC bridge
- @e2e exclude backend validation; covered by PHPUnit

### Requirement: A login asks for exactly the attributes the consumer names (REQ-YIVI-002)

The browser start address for `yivi` MUST take a list of attribute ids. Integriq MUST refuse a start whose list is empty or names an attribute outside the registration's `yiviAttributes`, on its own error page and redirecting nowhere. Otherwise it MUST record the list in the signed state and MUST ask the bridge for each attribute as an essential claim.

#### Scenario: a form asks for name and e-mail
- **WHEN** portaliq starts a Yivi login with the attributes for full name and e-mail
- **THEN** the browser goes to the bridge with a `claims` request for exactly those two
- @e2e exclude cross-app browser redirect against a stub OIDC issuer; covered by PHPUnit and a Newman round trip

#### Scenario: an attribute the organisation did not allow
- **WHEN** a start names an attribute outside the registration's list
- **THEN** integriq shows its error page and does not redirect
- @e2e exclude backend refusal; covered by PHPUnit

### Requirement: A Yivi envelope carries only the disclosed attributes (REQ-YIVI-003)

After a verified callback, integriq MUST issue an envelope with `provider` `yivi`, `subType` `attributes`, a `sub` derived from the disclosure with the registration's salt, `trust` from `yiviTrust`, and `attributes` holding only the attributes recorded in the signed state. It MUST refuse the login when a requested attribute is missing from the ID token. A disclosed BSN attribute MUST be replaced by its pseudonym unless the registration allows the consumer to receive it.

#### Scenario: the resident shares what the form asked
- **WHEN** the stub issuer returns name and e-mail claims for a login that asked for both
- **THEN** the redeemed envelope carries both attributes, `trust` `low` and no other claim
- @e2e exclude cross-app browser redirect against a stub OIDC issuer; covered by PHPUnit and a Newman round trip

#### Scenario: the resident shares less than asked
- **WHEN** the ID token lacks the e-mail claim that was asked for
- **THEN** integriq refuses on its own page with "U heeft niet alle gevraagde gegevens gedeeld" and issues no code
- @e2e exclude backend refusal; covered by PHPUnit

### Requirement: The assurance floor applies to every provider, a Yivi login carries its registration's trust (REQ-YIVI-004)

Integriq MUST keep the substantial floor of REQ-IDPC-006 for every provider, `yivi` included. For `yivi` the level the floor is checked against MUST be the registration's `yiviTrust` (absent means `low`), and the envelope MUST carry that trust. A `yivi` registration whose `yiviTrust` is below the floor or unknown MUST NOT be ready (REQ-IDPC-007), and its readiness MUST name `yiviTrust` as the reason.

#### Scenario: a Yivi login at low trust is refused
- **WHEN** a Yivi login completes on a registration with `yiviTrust` `low`
- **THEN** no code is issued and the browser goes back with `error=assurance_below_floor`, as a DigiD login at Basis for the same organisation does

#### Scenario: a Yivi registration at substantial trust logs in
- **WHEN** a Yivi login completes on a registration with `yiviTrust` `substantial`
- **THEN** the envelope carries `trust` `substantial`

#### Scenario: a Yivi registration below the floor is not ready
- **WHEN** the screen reads the readiness of a `yivi` registration with `yiviTrust` `low` or without it
- **THEN** the status is incomplete with the reason `Below the floor: yiviTrust.`
- @e2e exclude backend trust mapping; covered by PHPUnit
