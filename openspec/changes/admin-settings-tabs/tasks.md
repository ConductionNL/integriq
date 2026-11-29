# Tasks: admin-settings-tabs

Kind: code. Size S. Integriq's row (10) of hydra `admin-settings-tabs` (hydra#797).

### Task 1: The tabbed admin root
- **spec_ref**: `openspec/changes/admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001`
- **files**: `src/views/admin/AdminSettings.vue`, `src/views/admin/adminSettingsTabs.js`, the seventeen section components, `src/components/admin/AllowlistEditor.vue`, `webpack.config.js`, `templates/settings/admin.php`, `package.json`, `l10n/`
- **acceptance_criteria**:
  - GIVEN the admin page WHEN it renders THEN the shell has the five props, six tabs in order, and the version card shown
  - GIVEN the tab list WHEN read THEN every section is on exactly one tab and each section has a title
- [x] Implement
- [x] Test (`tests/vitest/adminSettingsTabs.spec.js`)

### Task 2: Live
- [ ] Playwright on `#connections` (`tests/e2e/admin-settings-tabs.spec.ts`, written), axe, pixel pass against IqBeheerinstellingen, the settings-floor speed number (hydra 3.1)
