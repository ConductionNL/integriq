# ADR-018: Local tables for opt-outs, an exception to the OpenRegister data rule

- **Status:** Proposed
- **Date:** 2026-12-01
- **Sunset:** 2027-12-31
- **Gate 23 rules:** or-capability:local-tables
- **Deciders:** Ruben van der Linde
- **Scope:** integriq, the classes in `lib/Db/` and the three tables they map
- **References:** hydra ADR-128 (data layer: OpenRegister owns the data and the capabilities), Decision 2. Hydra ADR-099 section 9 (`runAsSystem()` is unreachable from a request path). Hydra gate-23, row "`lib/Db/` without an exception ADR". Change `opt-outs-in-an-app-table-and-routing-rules-read-as-config` and the archived change `opt-out-before-send`.

## Context

Hydra ADR-128 says all domain data lives in OpenRegister. An app that keeps its own tables in `lib/Db/` needs an app-local exception ADR. That ADR names the tables, the hard requirement OpenRegister cannot meet, and how drift is bounded.

Integriq is OpenRegister-backed. Sources, synchronisations, endpoints and logs live in OpenRegister. Opt-outs did too, in the `recipient_opt_out` schema, until 2026-10-05.

That broke the unsubscribe link. A recipient follows `GET /unsubscribe/{token}` or the SMS short link `GET /u/{shortToken}` with no Nextcloud account and no session. OpenRegister refuses an anonymous write, and the schema was deny-all for everyone but an administrator. Measured live on 2026-10-05: the link answered 500 without a login and 500 for an ordinary account. ADR-099 section 9 forbids `runAsSystem()` from a request path, so the write cannot be elevated either.

The send gate has a second requirement. `OptOutRegistry::decide()` runs before every outbound message. It must see every opt-out. A read that a permission filter could empty would send mail to someone who asked not to receive it (integriq#2114).

Ruben approved moving opt-outs to an app table on 2026-10-05.

## Decision

Integriq keeps opt-outs, the opt-out decision log and the SMS short links in its own tables, created by its own migrations. This exception covers these tables only. Everything else integriq stores stays in OpenRegister.

### The tables

| Table | Entity and mapper | Holds | Why not OpenRegister |
|---|---|---|---|
| `integriq_opt_outs` | `OptOut`, `OptOutMapper`, `OptOutMapperInterface` | One recipient's request not to be written to, per address, scope and case. | Written by the public unsubscribe link with no session. Read unfiltered by the send gate. |
| `integriq_opt_out_log` | `OptOutLogEntry`, `OptOutLogMapper`, `OptOutLogMapperInterface` | Append-only log of every recorded change, suppression, override and allowed count. Kept seven years. | Written in the same call as the opt-out, including from the public link, and on every send decision. |
| `integriq_unsubscribe_short` | `UnsubscribeShortLink`, `UnsubscribeShortLinkMapper`, `UnsubscribeShortLinkMapperInterface` | The ten-character id an SMS carries, mapped to its full unsubscribe token. | Resolved by the public short link with no session. |

`lib/Db/DbRegistrar.php` has no table. It binds each mapper interface to its class.

The migrations are `Version2Date20261005100000` (opt-outs) and `Version2Date20261006110000` (log and short links). These three tables are the full list. A new table in `lib/Db/` needs this ADR amended first.

### What OpenRegister still holds

- `recipient_opt_out` stays as read-only history. The repair step `MigrateOptOutsToTable` (through `OptOutTableMigrator`) copies it into `integriq_opt_outs` once. Nothing writes it.
- All other integriq data, including the routing rules the intake reads.

### Capabilities integriq builds itself

| Capability | Where | Why not OpenRegister's |
|---|---|---|
| Access control | `SenderIdentityController`: the opt-out list and log are for administrators only | The tables have no RBAC on purpose, so the send gate reads them whole. |
| Audit | `integriq_opt_out_log` | It must be written from the anonymous request that changes the opt-out. |
| Retention | `OptOutLogRetentionJob` | Same reason. |

### Drift

- Only opt-out data qualifies. A table holding anything else is not covered by this ADR.
- `recipient_opt_out` is removed from the register once the copy has run on every instance.

## When to review

- When OpenRegister can accept a scoped anonymous write from a signed public request without `runAsSystem()`. Then the three tables are weighed again for a move back.
- When a table is added to or removed from these migrations.
- By the sunset date at the latest. The date forces the question; it is not a planned migration.

## Consequences

- Gate-23 can match every `lib/Db/` class to this ADR.
- The unsubscribe link works without an account, and the send gate cannot be emptied by a permission filter.
- Integriq owns three small tables and their retention job. The cost is bounded to the tables above.
