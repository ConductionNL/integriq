# Tasks: portable flows in a configuration

- [x] 1. FlowHandler exports, previews and imports through OpenRegister's FlowPortability; membership instead of node-reference inference; app-and-name matching removed.
- [x] 2. ConfigurationService passes the configuration id on export and the document's configuration on import; the import result carries OpenRegister's report per flow.
- [x] 3. ConfigurationImportPreviewService previews the flows; the controller answers the import's flow report.
- [x] 4. ImportPreviewDialog shows the flows through FlowImportPreview (vitest: importPreviewDialogFlows.spec.js).
- [x] 5. occ config export and import leave flows out and say so; help text and docs.
- [x] 6. `FlowReferenceResolver` resolves a source's `webhook.flow` (or any flow a configuration names) by uuid or slug through OpenRegister; the webhook code of WP5/WP6 calls it.
- [x] 7. PHPUnit: FlowReferenceResolverTest, FlowHandlerTest, ConfigurationServiceTest, ConfigurationImportPreviewServiceTest, ConfigCommandsTest.
