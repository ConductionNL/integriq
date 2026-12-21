## ADDED Requirements

### Requirement: A configuration export carries its flows (REQ-CEI-FLOWS)

A configuration export MUST include, under `flows/`, every OpenRegister flow with a node that references one of the configuration's sources, mappings, rules, endpoints or synchronizations, with those references written as slugs and without owner, organisation, sharing, run state or uuid. An import MUST resolve the references to the importing instance's ids, update a flow with the same app and name, and create any other flow disabled. A configuration without flows MUST keep the index it had before.

#### Scenario: A flow travels to another instance
@e2e exclude covered by a PHPUnit round trip through the directory format
- **GIVEN** a flow whose fetch step names the synchronization `jira-issues`
- **WHEN** the configuration is exported and imported on an instance where that synchronization has another id
- **THEN** the imported flow names the new id and is disabled
