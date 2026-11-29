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
- [x] Pixel pass against IqBeheerinstellingen: RED against design-system main (board rendered locally from `preview/screens/boards/IqBeheerinstellingen.html`). The board draws no tab strip: it shows the admin pages as left-navigation entries (Algemeen, Koppelingen met de overheid), the title "Integriq-beheer: algemeen", a breadcrumb path line with a visibility note, a Documentatie button, a full-width "Rechten per actie" card (plain checkboxes, as the cells are now), then two half-width cards (Standaarden, Meldingen bij storingen). The live page has the six-tab shell, the version card first and the matrix in a half-width card. Per FINISH-ORDER ADMIN SETTINGS TABS ("the drawn board decides, amend it first where it has no tab strip") the board gets its tab strip first (design-system), then this pass reruns. Colours and the Fira Sans font differ because the sandbox has no thematiq.
  Rerun 29 Nov 2026 after the board drew the strip (design-system#1251, version card first #1252), own sandbox (NC 34 on
  MariaDB, OpenRegister main, integriq development a455c7d, 1440 px, nl): the strip drew as filled pill buttons because
  the admin page never linked the library stylesheet (`templates/settings/admin.php`); it now links
  `css/nextcloud-vue.css` (test `AdminSettingsTemplateTest`), after which the strip matches the board: six tabs in the
  board's order and wording (Algemeen, Koppelingen, Overheidsdiensten, Ontwikkelaarsportaal, Monitoring,
  Bewaartermijnen), plain labels on a rule, the open tab bold on the 3 px primary underline, the version card first.
  Outside the strip (follow-up for the app's builder, not this change): the board draws Rechten per actie full width
  and Toegestane bronnen voor expressies under it, the page puts the matrix in a half-width card beside the
  environment variables and adds the register-lookup and personal-data cards the board does not draw yet; the board
  header shows the path Beheerinstellingen / Integriq / Algemeen in place of the title and description.
