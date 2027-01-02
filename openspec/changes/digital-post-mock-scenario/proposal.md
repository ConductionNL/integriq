# Proposal: digital-post-mock-scenario

## Why

The scenario "dossiq sends a letter from a case" said that a later status poll moves a letter sent through a mock-mode Berichtenbox source to `delivered`. It cannot: `BerichtenboxClientMock` never reports a result, by design (REQ-DPA-005: an operator must never be shown a delivered status for a letter that never left the instance), and `BerichtenboxProvider` answers `sent`, marked simulated. The scenario and the code contradicted each other, so no honest test could prove it (integriq#6045, found by cb-7 while covering integriq#5159).

## What changes

- The scenario now describes what the mock does: the letter is stored `sent` and simulated, the result slot carries its id, and a later poll changes nothing. `delivered` is reached through the log binding (already a scenario of its own) or a live source.
- A PHPUnit test drives `DigitalPostService::handleSendRequest` and `pollStatuses` with the real `BerichtenboxProvider` over `BerichtenboxClientMock`, and covers the scenario.

## Decision

Change the scenario, not the mock. A mock that reported delivery would break REQ-DPA-005.

## Out of scope

Any change to the mock, the provider or the service.
