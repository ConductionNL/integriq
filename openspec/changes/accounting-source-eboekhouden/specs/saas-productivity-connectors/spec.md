## ADDED Requirements

### Requirement: Accounting packages are bridged as read-only accounting sources (REQ-SPC-ACS)

The e-Boekhouden, Exact Online, MoneyBird and SnelStart bridges MUST implement the `accounting-source` contract (REQ-ACS-001) and MUST be read-only towards the package (REQ-ACS-002). shillinq consumes them by slug and carries no HTTP client of its own to the package.

#### Scenario: shillinq pulls through integriq
@e2e exclude an architecture rule; covered by the reviewer check of shillinq's composer and lib/
- **WHEN** shillinq runs a live e-Boekhouden pull
- **THEN** the request leaves through integriq's `eboekhouden` connection and shillinq's code contains no `api.e-boekhouden.nl` URL
