# Tasks

- [x] 1.1 Read the lane prompt and notes (story ConductionNL/hydra#857)
- [x] 1.2 Map story sections and labels to case fields: `github-story-to-case` mapping, settings defaults, `story` step in `github-issue-inbound` (REQ-ITS-030, PHPUnit GitHubStoryToCaseTest)
- [x] 1.3 Map the sub-issue parent to `parentCase`: `parentReference` in `github-issue-facts`, `parent-read` step, `parentCase` in `github-story-to-case` (REQ-ITS-031, PHPUnit GitHubStoryToCaseTest)
- [x] 2.1 Two-way sync of checklist ticks: `github-case-changes` writes the task list ticks into the body; `github-story-to-case` keeps the case task list while the body is unchanged (REQ-ITS-032, PHPUnit GitHubStoryToCaseTest)
- [x] 2.2 Outbound status labels: `statusLabels` setting; a status change on a story case swaps its issue's mapped status label in `github-case-changes`, and `github-case-outbound` writes the new labels back onto the case (REQ-ITS-032, PHPUnit GitHubStoryStatusLabelTest)
- [x] 2.3 Inbound status labels: a `labelStatuses` setting maps a story's status label to a status name that a `dossiq.setStatus` step applies (REQ-ITS-033; `statusFrom` from ConductionNL/dossiq#10423): the `github-story-status` mapping, and `story-status`, `status-changed`, `status-case` and `set-status` after `commit` in `github-issue-inbound` (PHPUnit GitHubStoryStatusFromLabelTest)
- [ ] 3.1 Newman scenarios for 1.3 and 2.x in tests/postman/integriq-github-issues-flows
- [ ] 3.2 Prove on cloud.conduction.nl with the migrated stories
