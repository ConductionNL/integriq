# jira-ids-on-contracts

## Why

Dossiq cases must not keep ids, keys or URLs from Jira (integriq#5295): Conduction core objects
carry no external ids, integriq contracts hold them. Before this change `jira-issue-to-case`
wrote `externeSleutel`, `issueUrl`, `originSystem` and `originIdentifier` onto every case, and the
write-back, Tempo, reconcile and GitHub-guard mappings read them. The issue's contract already
links the case to the Jira issue, so these copies only tie dossiq's schema to Jira.

## What changes

- The issue's contract keeps the key and the browse address: `jira-issue-facts` computes `url`
  next to `key`, and the upsert's commit step stores both (`originKeyPosition`,
  `originUrlPosition`, contract-origin-key-url, #5296).
- A mapping function `contractLinks(targetId)` lists the contracts whose target an object is
  (`synchronizationId`, `originId`, `originKey`, `originUrl`), so a mapping reads an outside id
  without a flow step. It reads in system context, like `getOriginIdByTargetId`.
- `jira-issue-to-case` stops writing the four Jira values.
- `case-to-jira-issue-fields`, `case-to-jira-assignee`, `case-to-jira-transition`,
  `note-to-jira-comment`, `jira-note-pending`, `time-entry-to-tempo-worklog`, `jira-case-stored`
  and `jira-reconcile-page-ask` take the issue key from the case's contract: the first `originKey`
  that is a Jira key. Until the migration has run they fall back to `originSystem`/
  `originIdentifier` (or `externeSleutel` in the reconcile), so write-back keeps working
  throughout the rollout.
- `case-to-github-issue` blocks a case that is the target of a contract of another
  synchronization than `github-issues`, next to the old `originSystem` check (integriq#5252).
- `occ integriq:contracts:adopt-case-jira-ids [--apply]` moves the ids of existing cases onto
  their `jira-issues` contracts and clears them from the cases, silently. Dry run by default.

## Decisions

- **`identifier` stays the Jira key.** Strictly the rule asks for dossiq's own sequence, but people
  know and search these cases by their Jira key, and no case page shows the contract's key yet
  (integriq#5301). The identifier is kept until that link exists; then Ruben decides whether new
  Jira cases get dossiq's sequence.
- **No dossiq schema change here.** dossiq's case schema keeps `originSystem` and
  `originIdentifier` as generic fields; only the Jira package stops filling them.
- **A comment has a contract of its own (Ruben, 28 Dec 2026, option A on integriq#5298).** Each
  synced comment, or each part of a long one, gets a contract on the new `jira-comments`
  synchronization, and the note keeps no Jira id. The contract's hash (the comment's `updated`)
  replaces the note's `externalId` dedupe, and write-back reads the comment id from it. Matching
  comments by their text (option B) was cheaper but would post an edited Jira comment again.

## Rollout

1. Release integriq with this change; inbound writes the key and address on the contract, outbound
   reads the contract first and the old fields second.
2. `occ integriq:contracts:adopt-case-jira-ids` (dry run), check the counts, then `--apply`, then
   the dry run again: `casesCleared` 0 and `noContract` unchanged.
3. Remove the fallbacks once cloud reports no Jira case with the old fields.
