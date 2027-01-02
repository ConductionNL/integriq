# The job editor spec describes what the Jobs screens do today

## Why

`endpoint-job-editor-ui` still says the job "Test" action is a dry run. `JobsController::test()` runs the job for
real with `forceRun` on, and the run modal already says so. The spec also carries a scenario about prefilled
interval and retention windows that no code provides.

## What changes

- REQ-EPJOBUI-004 and its scenario say the action is a force run that ignores the schedule and the enabled flag,
  and name the vitest case that proves the modal text.
- The scenario "Create prefills the interval and retention windows" is removed: 3600 and 86400 are set nowhere in
  `src/`, and the schema defaults live in the register.

## Not in this change

`JobFormFields.vue` is registered in `src/registry.js`, but no page in `src/manifest.json` or `src/manifest.d/`
names it (the Jobs list is the library's `Flows` page). Deleting it also removes six vitest specs and eight spec
scenarios, so it is a story of its own.
