## Why

Every fleet app answers the same first-time setup actions, `load-example-set` and `skip-example-set` (ADR-042), so a shared wizard and a restart option in the admin menu can drive any app. Integriq answers only its own ids, and two clicks on Load can run two imports at once.

## What changes

- The setup controller also answers `load-example-set` and `skip-example-set`. The older `load-demo-data`, `install-demo-data` and `skip-demo-data` stay as aliases.
- A load takes an exclusive lock. A second load while one runs gets a 409 and imports nothing. The lock is released when the import fails.
- Nothing changes for a fresh install: nothing is loaded unless an admin picks a set.
