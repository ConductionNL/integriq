# Tasks

- [x] 1.1 Read the lane prompt and notes (story ConductionNL/hydra#857)
- [x] 1.2 Map story sections and labels to case fields: `github-story-to-case` mapping, settings defaults, `story` step in `github-issue-inbound` (REQ-ITS-030, PHPUnit GitHubStoryToCaseTest)
- [x] 1.3 Map the sub-issue parent to `parentCase`: `parentReference` in `github-issue-facts`, `parent-read` step, `parentCase` in `github-story-to-case` (REQ-ITS-031, PHPUnit GitHubStoryToCaseTest)
- [ ] 2.1 Two-way sync of checklist ticks (REQ-ITS-032)
- [ ] 2.2 Two-way sync of status labels (REQ-ITS-032, REQ-ITS-033)
- [ ] 3.1 Newman scenarios for 1.3 and 2.x in tests/postman/integriq-github-issues-flows
- [ ] 3.2 Prove on cloud.conduction.nl with the migrated stories
