# sync-service-account

## Why

The Jira, Tempo and GitHub sync flows write as the service account `integriq-sync`, so a synced
change shows as the sync and not as a person (Ruben, 28 Dec 2026). On cloud.conduction.nl the
account was made by hand. Sibling apps already grant rights to the group `integriq-sync`: dossiq
and pipelinq give it `assign` on cases (`99-case-sync-identity-rights.json`), planninq reads it as
the default `import_sync_group`. An instance without the account and the group has rights nobody
holds. Integriq should provide the account itself (integriq#5745).

## What changes

- A repair step `EnsureSyncServiceAccount`, in `<install>` and `<post-migration>`, creates the group
  `integriq-sync` and the enabled user `integriq-sync` (display name "Integriq sync") when they are
  missing, and puts the user in `integriq-sync` and in OpenRegister's service-account group (app
  config `openregister` / `delegation_service_account_group`, default `service`).
- A new account gets a random password of four character classes. It is not stored, printed or
  logged.
- An existing account is never changed: no password, name, email or enabled state is written. It
  only gains a group membership it lacks. On cloud the account exists (enabled, in `service` and
  `integriq-sync`), so the step is a no-op there.
- `unassignedOwner` in the shipped `jira-tempo-settings` and `github-issues-settings` mappings
  defaults to `integriq-sync`. An overlay that sets another value keeps it, because an overlay
  replaces the mapping as a whole.

## Decisions

- **The account stays enabled.** OpenRegister refuses a disabled account as a flow's `runAs`
  (`FlowRunAsScope`, `ScheduleIdentityCheck`: "is a disabled account; the step is refused").
  Nextcloud has no per-user switch that turns off password login while keeping the account
  usable, so the account has a password nobody knows and no email address, which also rules out
  a password reset.
- **Integriq does not write any flow's `runAs`.** Naming another account as `runAs` needs a
  delegation grant: a save or an import with a session is refused without one, and a trigger
  written without the server's `runAsDeclaredBy` stamp is held as a draft and does not fire.
  Writing `runAs` from a repair step would either give flows that never run or forge a grant. The
  grant is an administrator's act: a standing grant over a service account (hydra#871,
  openregister#17040), then `runAs: integriq-sync` on the flow screen or in an overlay. The
  READMEs say so. For the same reason the package triggers keep an empty `runAs`: an importer
  without the grant would be refused.
- **Alignment with hydra#871.** That design makes a service account a member of
  `delegation_service_account_group` (default `service`). The account joins that group, so the
  standing grant can be given as soon as openregister#17040 is merged.
- **Conflict to note with integriq#5571.** That open PR fills an empty `runAs` with the importing
  administrator. Once the standing grant exists, `integriq-sync` is the better default there; this
  change leaves the import path alone.
