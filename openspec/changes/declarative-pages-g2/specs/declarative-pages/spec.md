# Delta for approval-workflow

## ADDED Requirements

### Requirement: The Approvals pages are manifest config over the shared page types

The approvals list and the approval detail SHALL be declared in `src/manifest.json` as an index page and a detail page over the app's own endpoints, not as `type: "custom"` pages.

#### Scenario: The approvals list loads from the endpoint with a status filter

- GIVEN the page `Approvals` on `/approvals`
- WHEN it loads
- THEN the manifest declares it as `type: "index"` over `entitySource: "endpoint"` at `/apps/integriq/api/approvals`, with a status quick filter whose first tab is Pending, and `ApprovalsIndex` is no longer a routed custom page

#### Scenario: A row opens the approval detail

- GIVEN the Approvals list shows an approval request
- WHEN the user clicks its row
- THEN the `ApprovalDetail` page on `/approvals/:id` opens

#### Scenario: Approve and Reject are offered only on a pending request

- GIVEN the page `ApprovalDetail` is a `type: "detail"` page over the approval endpoint
- WHEN a pending request loads
- THEN Approve asks for an optional comment, Reject asks for a required comment, and both post it as `comment` to the two-layer-authorized `/approve` and `/reject` routes
- AND on a request that is not pending neither action is offered

#### Scenario: A request that does not exist or may not be seen shows the not-found state

- GIVEN a record id that does not exist or that the reader may not see
- WHEN the detail page loads
- THEN the endpoint answers 403 or 404 and the shared not-found state renders
