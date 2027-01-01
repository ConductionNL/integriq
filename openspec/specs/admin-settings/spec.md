# admin-settings Specification

## Purpose

How Integriq's admin settings page (`/settings/admin/integriq`) is laid out: one tabbed
`CnAdminSettingsShell` in the board look, per the fleet change admin-settings-tabs (hydra, ADR-004
Settings). The individual settings sections are specified by the capabilities that own them.

## Requirements

### Requirement: The admin settings page is one tabbed shell (REQ-AST-001)

Integriq's admin settings page MUST be one `CnAdminSettingsShell` in the board look with an underline tab strip, the open tab in the URL fragment and only the open tab's panel mounted. It MUST draw the tabs `general`, `connections`, `government`, `developer`, `observability` and `retention`, in that order, with the version card first on `general`. Every section MUST sit in a `CnSettingsSection` named by its title, and every section MUST be on exactly one tab.

#### Scenario: A link opens the second tab
@e2e tests/e2e/admin-settings-tabs.spec.ts
- GIVEN an administrator
- WHEN they open `/settings/admin/integriq#connections`
- THEN the Connections tab is open and shows Webhook connections, Who hears about connection alerts and Open Formulieren connection
- AND the version card is not shown

#### Scenario: The first tab carries the version card
@e2e tests/e2e/admin-settings-tabs.spec.ts
- GIVEN an administrator
- WHEN they open `/settings/admin/integriq`
- THEN the General tab is open, the version card is shown first, and Action authorization follows it
