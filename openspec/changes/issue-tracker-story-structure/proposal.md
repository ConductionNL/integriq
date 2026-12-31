# Proposal: a story issue keeps its structure on its dossiq case

## Why
The pool's backlog is GitHub issues labelled `story`, each a sub-issue of an `epic`, with fixed
sections: Acceptance criteria, Definition of done, Tasks (a checklist) and Spec. The issue sync
copies such an issue as a plain case: the body as one description, the labels as JSON text in a
`labels` property. Product owners who manage the backlog from dossiq cannot see the acceptance
criteria, tick a task or filter by label, and the epic a story belongs to is lost.

Tracking story: ConductionNL/hydra#857.

## What changes
- A new package mapping `github-story-to-case` runs in `github-issue-inbound` after the merge. For
  an issue that carries the story label it writes the labels as native case `tags`, each mapped
  section as its own case property, and the tasks checklist as a JSON list of `{text, done}`.
  Any other issue passes through unchanged.
- For a story that is a sub-issue, the inbound flow finds the case of its parent issue (the epic)
  by reference and writes it as the story case's `parentCase`.
- The settings mapping gains `storyLabel`, `storySections`, `storyTasksSection` and
  `storyTasksProperty`, with defaults for the pool's story format.
- A task ticked or unticked in the case's task list is written into the issue body's checklist by
  `github-case-changes`. Inbound keeps the case's own task list while the issue body has not
  changed, so a tick made in dossiq is not undone before it reaches GitHub.
- Later in this change: a status label as the only driver of the case status.

## Not in this change
- Native dossiq task objects per checklist item. The checklist is a case property first; moving it
  onto OpenRegister's task objects is a follow-up once the property round trip is proven.

## Impact
Configuration only. Issues without the story label are written exactly as before, so the parity
test against the hand-written classes is untouched.
