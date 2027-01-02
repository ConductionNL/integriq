## Tasks

- [x] Check that `@conduction/nextcloud-vue` in `package.json` is a release carrying ConductionNL/nextcloud-vue#3767, #3781 and #3766 (bumped to `2.313.0-dev.106`, which carries the index tab that reads its own endpoint, #4031).
- [x] `DeadLetters`: declare as type:index with two tabs (event dead letters, sync dead letters), each entitySource:"endpoint" with Replay/Discard row actions in `src/manifest.json`.
- [x] Delete `src/views/Operations/DeadLettersPage.vue` and update or remove its specs.
- [x] Write this OpenSpec change, then the tests.
- [ ] Follow-up: bulk Replay and Discard, the status and subscription filters and the detail dialog on the manifest page.
