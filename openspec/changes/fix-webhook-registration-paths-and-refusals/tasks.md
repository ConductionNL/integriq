# Tasks

- [x] 1.1 Tempo registration paths relative to the `/4` location (package, `TempoWebhookRegistration`, tests, Postman copy)
- [x] 2.1 `registration.refusals` per HTTP status; the github-issues package explains its 403; README states the permission
- [x] 3.1 `registration.requires`; an empty required variable refuses before any call; (jira-cloud dropped it again in 3.3)
- [ ] 3.2 Fill `variables.projects` from the jira-issues sync settings (the overlay sets it until then)
- [x] 3.3 Quote every key in the jira-cloud filter and the jira-issues JQL; an empty project list registers without a project filter (package, README, Postman copy, docs)
- [x] 4.1 `secretFrom.credentialRef` by name: `BrokeredCallServiceInterface::credentialIdOf()`, used by `BrokerWebhookSecrets::write()`
- [x] 4.2 A secret that cannot be stored rolls the new registrations back (refused deletes stay in the state)
- [x] 5.1 Only the registration writes `configuration.webhook.state`: `WebhookStateGuardListener` puts the stored state back on every other source update (`WebhookStateKeeper`, `WebhookStateWrites`)
- [x] 6.1 Without a session the flow is read in the source's organisation through OpenRegister's `FlowOrganisationLookupInterface` (openregister `flow-lookup-without-session`); the catalogue stays the fallback
