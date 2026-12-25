## ADDED Requirements

### Requirement: A story issue lands on its case with its structure (REQ-ITS-030)

The GitHub package MUST recognise a story issue by the story label in its settings (`storyLabel`,
default `story`, compared without case). For a story issue the case MUST carry the issue's labels
as native `tags`, replacing only the tags that came from the issue's previous labels and keeping
every other tag. Each section heading listed in `storySections` MUST land as the case property it
names, holding the section text. The checklist of the tasks section (`storyTasksSection`) MUST land
in `storyTasksProperty` as a JSON list of `{text, done}`. The sections MUST be read from the merged
description, so a body kept from the case wins here too. An issue without the story label MUST be
written exactly as without this requirement.

#### Scenario: A story appears as a case
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit GitHubStoryToCaseTest through OpenRegister's real mapping engine
- **GIVEN** a GitHub issue labelled `story` with the sections Acceptance criteria, Definition of done, Tasks and Spec
- **WHEN** the sync runs
- **THEN** a dossiq case exists with those sections as properties, its labels as tags and its task checklist as a list of tasks with their ticks

#### Scenario: Another issue is left as it was
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit GitHubStoryToCaseTest
- **GIVEN** a GitHub issue without the story label
- **WHEN** the sync runs
- **THEN** its case fields and tags are the same as before this change

### Requirement: A story's epic is its parent case (REQ-ITS-031)

For a story issue that is a sub-issue, the case MUST name the case of its parent issue as
`parentCase`, once that parent issue has a case.

#### Scenario: The epic is the parent case
@e2e exclude a server-side sync with no screen of its own; covered by the Newman collection tests/postman/integriq-github-issues-flows
- **GIVEN** a story issue whose sub-issue parent is an epic issue that already has a case
- **WHEN** the sync runs
- **THEN** the story's case has the epic's case as its parent case

### Requirement: dossiq changes to a story reach GitHub (REQ-ITS-032)

A task ticked or unticked in the case's task list MUST tick or untick the same checklist item in
the issue body within one sync cycle. Setting the case back to the status the settings map to a
status label MUST replace the issue's other status labels with that one.

#### Scenario: A change in dossiq reaches GitHub
@e2e exclude a server-side sync with no screen of its own; covered by the Newman collection tests/postman/integriq-github-issues-flows
- **GIVEN** a case that mirrors a story
- **WHEN** Ruben sets it back to draft or ticks a task in dossiq
- **THEN** the issue gets `status:draft` instead of `status:ready`, or the checklist item is ticked, within one sync cycle

### Requirement: Labels are a story's only status (REQ-ITS-033)

The settings MUST map status labels to case statuses. For a story issue the case status MUST follow
the mapped status label it carries; no other issue field drives it.

#### Scenario: Labels are the only status
@e2e exclude a server-side sync with no screen of its own; covered by the Newman collection tests/postman/integriq-github-issues-flows
- **GIVEN** a story whose status label changes on GitHub
- **WHEN** the sync runs
- **THEN** the case status follows the label; no other field drives it
