# Tasks: remove-user-api

- [x] 1.1 Remove the `/api/user/*` routes, `UserController` and the services only it used
  - Files: appinfo/routes.php, lib/Controller/UserController.php, lib/Service/{UserService,UserServiceInterface,UserApiOriginPolicy,SecondFactorGate,SecurityService,SecurityServiceInterface,LoginAttempt,LoginAttemptCounts}.php, lib/Service/ServiceBindings.php
  - Test: `RetiredUserApiTest` pins the removal: no `user#` route and no `/api/user` URL, the classes are gone, nothing reads `user_api_allowed_origins`, and the OpenAPI document offers no `/user/*` path.
- [x] 1.2 Remove the tests, Postman requests, OpenAPI paths, speed budget entry and docs of the removed surface
- [x] 1.3 Remove the `user-management-and-login` spec and its parity entries
