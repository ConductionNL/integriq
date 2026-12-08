# Design: connectors-hr-learner-profiles

Kind: config. Size S. Read at integriq development `37e5f14` and learniq development `1a896227` on 2026-11-29.

## Context

- **The target.** learniq `LearnerProfile` (schema slug `learner-profile`, 0.7.0): `ncUserId` and `tenant_id` required; `department` (a path, top down, `/` between levels), `roles` (learniq's fixed list), `managerId` (the manager's Nextcloud user id), `jobTitle`, `hrSource`, `hrSyncedAt`. On a profile with `hrSource`, learniq's `HrFieldOwnershipGuard` refuses hand edits of the four HR fields and lets a write without a user session through, which is how a synchronization run writes. learniq's `ProfileScopeChangeHandler` re-assigns training on the profile's created and updated events, so the writes keep events on.
- **humaniq.** The people feed of `humaniq-learning-people` (connectors-hr-data-exchange D3).
- **AFAS Profit.** REST GetConnectors: `GET https://<participant>.rest.afas.online/ProfitRestServices/connectors/<GetConnector>?skip=&take=&filterfieldids=&filtervalues=&operatortypes=`, answering `{"skip", "take", "rows": [...]}`; header `Authorization: AfasToken <base64 of the token XML>`. A GetConnector's fields are chosen by the customer.

## D1. One profile per person, matched on the Nextcloud user

Each mapping looks up the existing `learniq/learner-profile` with `ncUserId` equal to the person's Nextcloud user and maps its `id`. A first write with that id updates the person's profile; without one it creates a profile. The contract then keys later writes on the HR record's id. The lookup reads through the allowlist an administrator keeps; without `learniq/learner-profile` on it the mapping refuses rather than writing duplicates.

## D2. What the HR system owns

`department`, `jobTitle` and `managerId` come from the HR record; an empty value is left out, so a feed that lacks a field does not clear it. `hrSource` names the system (`humaniq`, `afas`) and `hrSyncedAt` is the time of the write. `roles` is learniq's: an existing profile keeps its roles, a new one gets `learner`. `tenant_id` is the existing profile's, else learniq's default tenant `00000000-0000-4000-8000-000000000000` (learniq `CallerTenantResolverInterface::DEFAULT_TENANT`).

## D3. Incremental and off

`hr-humaniq-to-learniq-profiles` reads `modifiedSince` from `modified`; `hr-afas-to-learniq-profiles` filters the GetConnector on its `Gewijzigd` field (operator 2, greater or equal) and pages with `skip` and `take`. Both skip a record without a Nextcloud user, delete nothing, and stay idle until their source, shipped disabled, is enabled.

## D4. The AFAS GetConnector

The template expects a GetConnector `Learniq_Medewerkers` with `Medewerker` (employee number), `Gebruiker` (the person's Nextcloud user id, usually the sign-in name), `Afdeling` (the department path), `Functie` (job title), `Leidinggevende` (the manager's Nextcloud user id) and `Gewijzigd` (last change). The token is held by the credential broker as `afas-profit-hr-token`.

## D5. Catalogue

`afas-profit-hr` in `Education data`, beside `humaniq-learning-people` (connectors-hr-data-exchange D4).
