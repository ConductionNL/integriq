# Design

- Aliases, not a rename: the manifest step keeps `load-demo-data` so existing runbooks and the e2e spec keep working; the controller also answers `load-example-set` and `skip-example-set`.
- The lock is Nextcloud's `ILockingProvider`, taken around the import and released in `finally`. It is optional in the constructor so older tests stay small.
- The cross-app example set (`lib/Settings/example-sets/zuiddrecht.json`) is not offered yet: it creates accounts across apps and needs the OpenRegister HTTP path (lane env-example-sets-or-api).
