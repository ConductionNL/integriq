## ADDED Requirements

### Requirement: The setup actions use the shared example-set ids

The setup controller SHALL answer `load-example-set` and `skip-example-set`, and SHALL keep answering `load-demo-data`, `install-demo-data` and `skip-demo-data` as aliases.

#### Scenario: Load by the shared id
- GIVEN an admin has picked the example dataset
- WHEN `load-example-set` is posted
- THEN the dataset is imported and the choice is recorded

#### Scenario: Skip by the shared id
- WHEN `skip-example-set` is posted
- THEN nothing is imported and both setup steps count as answered

### Requirement: One example import at a time

A load SHALL hold an exclusive lock for its duration.

#### Scenario: Second load while one runs
- GIVEN an import is running
- WHEN another load is posted
- THEN the response is 409 and nothing is imported
