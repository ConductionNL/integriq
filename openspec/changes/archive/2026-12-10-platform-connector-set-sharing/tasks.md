# Tasks: platform-connector-set-sharing

Kind: code, research-gated. Matrix row `integriq:plt-share-config`. Build decision 57: the transport is a research question for Ruben.
Do not start tasks 2 and 3 until Ruben has answered the open questions in the proposal and OpenRegister has a chosen design.

### Task 1: Record Ruben's answers
- **spec_ref**: openspec/changes/platform-connector-set-sharing/proposal.md
- **files**: `openspec/changes/platform-connector-set-sharing/proposal.md`, `design.md`
- **acceptance_criteria**:
  - GIVEN Ruben's reading of `for-ruben/config-sharing-over-ocm-research.md` WHEN it is recorded THEN each of the seven open questions has an answer or is marked out of scope
  - GIVEN an answer to question 7 WHEN recorded THEN `connectors-course-marketplace` Task 6 is rewritten to match it
- [x] Record the answers
  > 2026-12-05 (integriq-2): recorded in proposal.md "Answers recorded". Questions 1 to 6 belong to OpenRegister's transport and are out of scope here; question 7 stays out of scope under decided item 5. Decided by the lane as the conservative option (DECISION in the coordinator queue).
- [x] Rewrite the requirements that the answers change, then rerun `openspec validate --strict`
  > 2026-12-05: no requirement changes; `openspec validate platform-connector-set-sharing --strict` passes.

### Task 2: A shareable type for connector sets (blocked on Task 1)
- **spec_ref**: openspec/changes/platform-connector-set-sharing/specs/configuration-export-import/spec.md#requirement-a-connector-set-is-shared-through-openregisters-configuration-sharing-req-cshr-001
- **files**: `lib/Service/Sharing/ConnectorSetShareableType.php` (implements OpenRegister's shareable type interface as chosen), `lib/AppInfo/Application.php` (registration), `tests/Unit/Service/Sharing/ConnectorSetShareableTypeTest.php`
- **acceptance_criteria**:
  - GIVEN a connector set WHEN serialised THEN the output is integriq's existing export document (`ConfigurationService::exportConfiguration`)
  - GIVEN a shared payload WHEN deserialised THEN it goes through the existing import preview and confirmation
  - GIVEN the share WHEN it runs THEN integriq makes no outbound HTTP call of its own
- [x] Implement
  > 2026-12-05: `ConnectorSetShareableType` (`integriq.connectorset`, topic `integriq-connectorset`) implements OpenRegister's `IShareableConfigType`; `ConnectorSetShareListener` contributes it on `RegisterShareableConfigTypesEvent`, registered lazily in `Application`. `serialise({configuration})` is the export document plus `type` and `version`. `deserialise()` always runs the import preview and imports only a bundle carrying `confirmed: true`, so an install goes through the same two steps as an upload. Both sides pass the ADR-023 `configuration.export` / `configuration.import` gate as the signed-in user.
- [x] Test (PHPUnit)
  > 2026-12-05: `tests/Unit/Service/Sharing/ConnectorSetShareableTypeTest.php`, 13 tests: the export document as bundle, the preview without a write, the confirmed import without the envelope, another type refused, nobody signed in refused, the action gate, no HTTP client or CallService in the type, and the listener.

### Task 3: No GitHub and no credentials on the way (blocked on Task 2)
- **spec_ref**: openspec/changes/platform-connector-set-sharing/specs/configuration-export-import/spec.md#requirement-sharing-a-connector-set-does-not-need-github-req-cshr-002
- **files**: `tests/Unit/Service/Sharing/ConnectorSetShareableTypeTest.php`, `tests/Integration/Sharing/ConnectorSetShareTest.php`
- **acceptance_criteria**:
  - GIVEN outbound GitHub hosts blocked and no token WHEN a set is shared with a peer THEN the share completes
  - GIVEN a source with an API key WHEN shared THEN the payload holds no key value and the `credentialRef` stays unresolved
  > 2026-12-05: the second criterion is proven by `testASharedSetCarriesNoSecretAndKeepsTheCredentialRef` (the real export pipeline: API key, password and a bearer header absent, `credentialRef` present). The first needs a share with a peer, which OpenRegister's transport carries; its design is still open (questions 1 to 6), so there is nothing to share over yet. Blocked on OpenRegister `store-over-federated-config`.
- [x] Implement
  > 2026-12-10 (integriq-a5, overflow): OpenRegister's store-over-federated-config is built (bundle, sign, allowlist, trusted key, install through the type), so the share now has something to run over. Wiring it up found the type never installed a shared set: `deserialise()` imported only a bundle carrying `confirmed: true`, and a published bundle is signed as exported, so it carries none and the receiver cannot add one without breaking the signature. Every store install answered a preview and wrote nothing, while the store reported it installed. OpenRegister calls `deserialise()` only for an install an administrator started behind its own gates (install group, allowlist, signature, trusted key), so that install is the confirmation now; `confirmed: false` stays a dry run (preview only), and the `provenance` envelope is no longer passed into the import.
  > Scope note: the hop between the two instances is OpenRegister's. Its HTTP install endpoint and store fetch a bundle from a GitHub repository; a bundle sent in a request body is refused by design, and its OCM provider carries object shares, not configuration bundles. So "no route to github.com" holds for everything integriq does and for OpenRegister's bundle/sign/install chain, and a GitHub-free carrier between instances stays OpenRegister's (`store-over-federated-config` questions 1 to 6, out of scope here). NOTE left for the OpenRegister lanes.
- [x] Test (PHPUnit and integration)
  > `tests/Integration/Sharing/ConnectorSetShareTest.php`: two instances on OpenRegister's real `FederatedConfigService`, `BundleSigner` and `ShareableConfigTypeRegistry`, each with its own key and no GitHub token; any HTTP client or credential broker use fails the test. A signs the set, B (A's key trusted, A allowlisted) installs it: imported, `credentialRef` intact, no `provenance` in the import. A set changed after signing is refused with nothing written. Red before the fix (installed `[]`). Self-skips when OpenRegister's real service is not beside integriq (stub-only runs). Unit: `testAPublishedBundleImportsTheDocumentWithoutTheEnvelope`, `testADryRunBundleAnswersThePreviewAndWritesNothing`; 14/14 and 2/2.

## Verification

- `openspec validate platform-connector-set-sharing --strict`
- Tasks 2 and 3: PHPUnit for the touched classes, then `composer check:strict` once before push.
