# Tasks: environment-status-sources

- [x] 1. `openconnector.source-probe` node delegating to the source call, down as data (REQ-ESS-001). Test: `tests/Unit/Flow/SourceProbeNodeTest.php`.
- [x] 2. `PeerCertificateReader`: certificate end of a source's host, unverified handshake (REQ-ESS-001). Test: `tests/Unit/Service/PeerCertificateReaderTest.php`.
- [x] 3. `latencyMs` on the source-call response (REQ-ESS-002). Test: `tests/Unit/Flow/SourceCallNodeTest.php`, golden `tests/fixtures/flow/source-call-outcomes.json`.
- [x] 4. Connector templates `nextcloud/nextcloud-instance.json` and `nextcloud/nextcloud-public.json` (REQ-ESS-003). Test: `npm run check:connector-templates`.
- [x] 5. Docs: the probe and the Nextcloud templates in `docs/features/flow-nodes.md`.
- [x] 6. Mappings and dormant synchronizations for S2, S3 and the self-hosted pull in `lib/Settings/register.d/environment-status-feeds.json` (REQ-ESS-004). Test: `tests/Unit/Settings/EnvironmentStatusFeedsTest.php`.
- [x] 7. Live run against a real instance once stackiq's flows are on main (human step: no agent touches the cluster or cloud.conduction.nl). Moved to ConductionNL/integriq#5333.
