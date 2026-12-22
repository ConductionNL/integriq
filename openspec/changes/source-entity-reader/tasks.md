# Tasks: source-entity-reader

- [x] 1. `Flow/SourceEntityReader` answers a source's state without secrets (REQ-SWH-002). Test: `tests/Unit/Flow/SourceEntityReaderTest.php`.
- [x] 2. `Flow/FlowEntityReaderListener` registers it as `integriq.source` (REQ-SWH-002). Test: `tests/Unit/Flow/SourceEntityReaderTest.php`.
- [ ] 3. The Jira/Tempo polls read the webhook state through `openregister.entity-read` instead of `settings.webhooksActive`, once OpenRegister ships the step.
