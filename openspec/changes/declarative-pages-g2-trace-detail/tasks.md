# Tasks

- [x] Check that `@conduction/nextcloud-vue` in `package.json` is a release carrying ConductionNL/nextcloud-vue#3766: 2.313.0-dev.44 carries the `api-call` preview and confirm (read in its source).
- [ ] `GET /api/execution-traces/{id}/replay-preview`: the dry-run answer as a GET, same rights as the POST, with a unit test.
- [ ] `TraceDetail`: declare as `type: "detail"` over the endpoint with a facts widget, the step timeline body widget and a Replay `api-call` action (preview, then forced commit).
- [ ] Keep "Save as test case" reachable from the page.
- [ ] Delete `TraceDetailPage.vue` and any CSS that is no longer used, and update or remove its specs.
- [ ] Spec delta scenarios, then the tests for each.
