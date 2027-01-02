## ADDED Requirements

### Requirement: Appointment backends are reached through one seam

Integriq MUST offer one appointment seam, and a REST provider behind it, so that an app which reads timeslots, books or cancels an appointment holds no HTTP client for the backend. A call that fails MUST answer an empty list, an error payload or false, and MUST log the failure under the vendor's name.

#### Scenario: A REST appointment backend is an integriq provider

- GIVEN an appointment booked against a REST backend
- WHEN an app books, cancels or reads timeslots through the appointment seam
- THEN integriq's REST provider sends the request with the backend's base address and auth headers, and answers the decoded body
- @e2e exclude covered by tests/Unit/Appointment/RestAppointmentProviderTest.php (phpunit); the provider has no screen of its own

#### Scenario: A failing backend is logged under its vendor

- GIVEN a backend that does not answer
- WHEN an app calls the seam
- THEN the call answers an empty list, an error payload or false, and the log line starts with the vendor's name
- @e2e exclude covered by tests/Unit/Appointment/RestAppointmentProviderTest.php (phpunit); the provider has no screen of its own
