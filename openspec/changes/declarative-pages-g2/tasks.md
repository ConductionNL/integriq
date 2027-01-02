## Tasks

- [x] Bump `@conduction/nextcloud-vue` to a release that carries the endpoint verb actions.
- [ ] `NotificatiesAbonnementen`: declare as type:index with entitySource:"endpoint" and create/update/delete actions.
- [ ] `DeveloperPortal`: declare as type:index/links page over entitySource:"endpoint" with a request-access action.
- [x] `Approvals`: declare as type:index with entitySource:"endpoint", status filter, row click to ApprovalDetail.
- [x] `ApprovalDetail`: declare as type:detail over entitySource:"endpoint" with Approve and Reject (comment required) header actions.
- [ ] `TraceDetail`: declare as type:detail with a step timeline widget and a Replay dry-run then confirm action.
- [ ] `EgressDestinations`: declare as type:index with a header toggle.
- [ ] Delete the components and CSS that are no longer used (Approvals pair done), and update or remove their specs.
- [x] Spec delta and tests for the Approvals pair.
