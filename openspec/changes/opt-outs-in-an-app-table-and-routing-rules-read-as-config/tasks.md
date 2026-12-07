# Tasks: opt-outs-in-an-app-table-and-routing-rules-read-as-config

Ruben approved both decisions on 2026-10-05.

- [x] 1.1 Routing rules read with `_rbac: false`, `_multitenancy: false`; PHPUnit red before (`testAnEnabledRuleRoutesWhenTheCallerCannotReadRules`)
- [x] 2.1 Migration, `OptOut`, `OptOutMapper` (one row per address, scope and case)
- [x] 2.2 `OptOutRegistry` reads and writes the table; the unsubscribe link writes it after the token verifies (200, 400, 410)
- [x] 2.3 Token format v2 with expiry; v1 honoured; PHPUnit red before (`UnsubscribeLinkTest`)
- [x] 2.4 Repair step `MigrateOptOutsToTable`, idempotent, tested; app version bumped
- [x] 2.5 Opt-out page reads `GET /api/outbound/opt-outs`; English and Dutch strings
- [x] 3.1 Live on the throwaway instance (`iur-live/commands.md`)
- [ ] 4.1 Retire `recipient_opt_out` once the copy has run on every instance (follow-up)
  - 7 Dec 2026, laptop demo host (localhost-1; Ruben's 7 Dec decision: the laptop counts as the demo host; NC 34.0.0 + PostgreSQL 16, OpenRegister main 9b45fde8, integriq development 3d535c8, zuiddrecht example set): the copy ran: 'MigrateOptOutsToTable: 0 read, 0 copied, 0 already present, 0 skipped (no address)'. Retiring `recipient_opt_out` is handed back to a cloud lane.
