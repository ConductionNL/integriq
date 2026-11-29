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
- [x] Playwright on `#connections` (`tests/e2e/admin-settings-tabs.spec.ts`): 2/2 live on NC 34.0.6 + MariaDB, OpenRegister main; the admin specs around it (action-rights-coverage, spec-coverage/action-authorization, admin-retention-defaults) 11/11
- [x] axe (WCAG 2.1 A/AA) on the tab strip and the open tab, all six tabs: 0 violations
- [x] The settings-floor speed number (hydra 3.1), sandbox reference stack (nginx, php-fpm, MariaDB, Redis): General was +650..+750 ms over the core settings page (1,836 NcCheckboxRadioSwitch cells in the action matrix); with native cells it loads in 727-730 ms against 798-849 ms for core's; every tab's first content within the Sharing floor's own +/- 50 ms, load within Sharing + 150 ms (one Government round +180, the other two -1/+85); every admin API read 37-86 ms
- [ ] Pixel pass against IqBeheerinstellingen (the board site needs a sign-in the sandbox does not have)
