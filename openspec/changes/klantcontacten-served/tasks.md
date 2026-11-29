# Tasks: klantcontacten-served

- [x] 1.1 `CustomerContactsQueryEvent`: page, page size and an optional uuid in; per app the klantcontacten and the total out.
- [x] 1.2 `CustomerContactsListing`: dispatches the event, merges the answers, adds each self `url`, pages in the VNG envelope; a uuid no app answers is a 404.
- [x] 1.3 `CustomerInteractionsApiController` and the two GET routes, signed-in account only.
- [x] 1.4 Unit tests for the event, the handler and the controller.
- [ ] 2.1 Live: with pipelinq installed, a logged contact moment is read back through `GET /klantinteracties/api/v1/klantcontacten` with onderwerp, kanaal and plaatsgevondenOp filled (pipelinq specify-capability-rows 15.1).
