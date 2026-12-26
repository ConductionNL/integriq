# jira-ids-on-contracts

## Why

Dossiq cases and notes must not keep ids, keys or URLs from Jira (integriq#5295). Today
`jira-issue-to-case` writes `externeSleutel`, `issueUrl`, `originSystem` and `originIdentifier`
onto every case, and `jira-comment-to-note` writes `jiraCommentId` onto every note. The issue's
contract already links the case to the Jira issue, so these copies only tie dossiq's schema to
Jira.

## What changes

- The issue's contract keeps the key people read and the issue's browse address: the
  `jira-issue-facts` mapping computes `url` next to `key`, and the upsert's commit step stores
  both through `originKeyPosition` and `originUrlPosition` (contract-origin-key-url, #5296).
- `jira-issue-to-case` and `jira-comment-to-note` stop writing the Jira fields.
- `JiraReconcile`, `CommentParts` and the case-to-Jira mappings read the key from the contract.
- `JiraCaseTypes` drops the `externeSleutel` and `issueUrl` property definitions.

## Open point

A Jira comment has no contract of its own today: `jira-issue-children` posts notes and skips a
note whose text is already on the case. Keeping the comment id off the note needs either a
contract per comment (a `jira-comments` synchronization) or dropping the id, since the text
check already prevents a second post. Decided in this change before task 4.

## Out of scope

- Existing data: integriq#5302.
- The "Open in Jira" link in dossiq: integriq#5301.
