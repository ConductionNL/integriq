# Proposal: admin-settings-tabs

## Why

Decided 29 Nov 2026 (Ruben, FINISH-ORDER DECISIONS; fleet change hydra `admin-settings-tabs`, hydra#797, ADR-004 Settings amended): every Conduction app's admin settings page is one `CnAdminSettingsShell` with tabs, the way launchpad does it: `:tabs`, `tabsVariant="underline"`, the open tab in the URL fragment (`tabInFragment`), `lazyTabs`, `look="board"`, one `CnSettingsSection` per section, the version card first. Integriq's page (`/settings/admin/integriq`) is today seventeen bare child components in one column under a shell with the version card hidden: hydra's adoption table row 10.

## What changes

- The admin root `src/views/admin/AdminSettings.vue` draws six tabs, as hydra row 10 proposes and the amended boards IqBeheerinstellingen and IqBeheerKoppelingen draw: `general` General (version card, Action authorization, Expression sources, Mapping lookup, Personal data fields), `connections` Connections (Webhook connections, Connection alerts, Open Formulieren), `government` Government services (DSO PKI, DSO activities, Digital post account, Berichtenbox, Authentication, Woo starter set), `developer` Developer portal, `observability` Observability (traces, errors), `retention` Retention.
- Each of the seventeen sections is wrapped in a `CnSettingsSection` carrying its title; the child no longer draws its own `<h3>`.
- The version card shows (the engine's `GenericAdminSettings::getForm()` provides `version`; the old reason for hiding it is gone).
- The webpack entry is renamed `settings` -> `adminSettings` (`integriq-adminSettings.js`), as the fleet table asks.
- `@conduction/nextcloud-vue` is raised to `^2.259.0`, the first release with `tabInFragment`.

## Out of scope

The pixel pass against the amended boards and the settings-floor speed number (hydra task 3.1): live, done by a live lane.
