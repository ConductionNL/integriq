# Tasks: klantcontacten-served

- [x] 1.1 `CustomerContactsQueryEvent`: page, page size and an optional uuid in; per app the klantcontacten and the total out.
- [x] 1.2 `CustomerContactsListing`: dispatches the event, merges the answers, adds each self `url`, pages in the VNG envelope; a uuid no app answers is a 404.
- [x] 1.3 `CustomerInteractionsApiController` and the two GET routes, signed-in account only.
- [x] 1.4 Unit tests for the event, the handler and the controller.
- [x] 2.1 Live: with pipelinq installed, a logged contact moment is read back through `GET /klantinteracties/api/v1/klantcontacten` with onderwerp, kanaal and plaatsgevondenOp filled (pipelinq specify-capability-rows 15.1).
  - Live 29 Nov 2026 (sandbox NC 34 + MariaDB, OpenRegister main 8684c04d, pipelinq development b8f348a8, integriq development 1f2c496): a contact moment logged in pipelinq read back as a klantcontact (count 1, onderwerp, kanaal, plaatsgevondenOp, self url; the url answers the same klantcontact); a `request` ticket left out; unknown uuid 404; anonymous 401; a user without pipelinq access sees count 0, as OpenRegister answers that user. 200 in 0.31 s on php -S.
