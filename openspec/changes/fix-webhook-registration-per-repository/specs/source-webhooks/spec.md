# Source webhooks (delta)

## ADDED Requirements

### Requirement: A registration may be made once per value of a list

A source's webhook registration MAY name `registration.perValue`, a path in the template context to a list. It MUST then make one registration per non-empty value, with the value as `{{ key }}` in its requests, and keep each id under its value. With an empty list it MUST register nothing, remove what it registered before, and answer `no-targets`.

#### Scenario: One repository hook per synced repository
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testOneHookPerRepository` (phpunit)
- GIVEN `perValue: variables.repositories` and repositories `acme/one` and `acme/two`
- WHEN the webhook is ensured
- THEN `POST /repos/acme/one/hooks` and `POST /repos/acme/two/hooks` are sent and both ids are kept
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testOneHookPerRepository` (phpunit); one create per repository, both ids kept

#### Scenario: An empty list registers nothing
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testAnEmptyListRegistersNothing` (phpunit)
- GIVEN `perValue: variables.repositories` and an empty list, and a hook registered before
- WHEN the webhook is ensured
- THEN the old hook is deleted, nothing is created and the outcome is `no-targets`
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testAnEmptyListRegistersNothing` (phpunit); the old hook is deleted and the outcome is no-targets

### Requirement: A removal renders the configured variables

A delete request MUST be rendered with the source's `variables` besides `id` and `key`, so a delete path that names a variable reaches the registered hook.

#### Scenario: An organisation hook is deleted at its organisation
- GIVEN a delete path `/orgs/{{ variables.organisation }}/hooks/{{ id }}` and organisation `acme`
- WHEN the registration is removed
- THEN `DELETE /orgs/acme/hooks/<id>` is sent
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testADeleteRendersTheVariables` (phpunit); the delete path renders the source's variables
