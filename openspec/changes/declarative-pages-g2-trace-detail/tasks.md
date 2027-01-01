# Tasks

- [x] Check that `@conduction/nextcloud-vue` in `package.json` is a release carrying ConductionNL/nextcloud-vue#3766: 2.313.0-dev.44 carries the `api-call` preview and confirm (read in its source).
- [ ] The replay answer carries the address of the trace it wrote, so the page can open the dry-run preview; unit test.
- [ ] `TraceDetail`: declare as `type: "detail"` over the endpoint with a facts widget, the step timeline body widget and a two Replay `api-call` actions (dry run that opens the preview trace; confirmed forced replay on a dry-run trace).
- [ ] Keep "Save as test case" reachable from the page.
- [ ] Delete `TraceDetailPage.vue` and any CSS that is no longer used, and update or remove its specs.
- [ ] Spec delta scenarios, then the tests for each.
