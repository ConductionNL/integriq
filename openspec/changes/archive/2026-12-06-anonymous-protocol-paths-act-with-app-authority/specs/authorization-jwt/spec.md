## ADDED Requirements

### Requirement: An anonymous protocol path acts with the app's authority (REQ-010)

A route that answers a caller without a Nextcloud user, and authenticates that caller through its own protocol (a ZGW notification's abonnement token, an EUDI wallet's pre-authorized code or access token, an EUDI consumer key, an endpoint an administrator published as `isPublic`), SHALL read and write integriq's own protocol state in OpenRegister with the app's authority (`_rbac: false`), not as the anonymous caller. Such a path SHALL keep working when OpenRegister requires a signed-in caller for a schema without its own rule (openregister change `rbac-default-authenticated`). A signed webhook keeps running as its connection's account (REQ-CM-020), and a credentialed call keeps acting as its consumer's user (REQ-006); neither changes here.

#### Scenario: A ZGW notification arrives for an abonnement
- GIVEN an abonnement on the schema `notificaties_abonnement`, which has no authorization rule
- WHEN the notification service calls back with the abonnement's token and no Nextcloud user
- THEN integriq finds the abonnement with the app's authority and handles the notification
- @e2e exclude the callback needs a ZGW notification service; asserted on the OpenRegister calls in PHPUnit

#### Scenario: A wallet collects a credential
- GIVEN an offer and an issuance session on `eudi_credential_offer` and `eudi_issuance_session`, which have no authorization rule
- WHEN a wallet resolves the offer, exchanges its code and collects the credential, with no Nextcloud user
- THEN each write of the offer, the session and the status list runs with the app's authority
- @e2e exclude the flow needs an EUDI wallet; asserted on the OpenRegister calls in PHPUnit

#### Scenario: An anonymous caller reads a public endpoint
- GIVEN an endpoint published with `isPublic: true` that belongs to an API product
- WHEN a caller without a credential reads it
- THEN integriq finds the endpoint's product and its GET endpoints with the app's authority, so the deprecation headers and the call log still apply
- @e2e exclude asserted on the OpenRegister calls in PHPUnit; the endpoint's own target schema is the operator's to mark public
