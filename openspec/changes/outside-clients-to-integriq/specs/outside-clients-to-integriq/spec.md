## ADDED Requirements

### Requirement: Appointment backends are reached through one seam

Integriq MUST offer one appointment seam, and a REST provider behind it, so that an app which books, moves or cancels an appointment holds no HTTP client for the backend. A call that fails MUST answer an empty list, an error payload or false, and MUST log the failure under the vendor's name.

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

### Requirement: JCC appointments go through integriq's JCC provider

The appointment seam MUST have a JCC provider. It MUST add the bearer header from the API key it is given and MUST log failures under the name JCC, so an app that books through JCC holds no JCC client and no JCC header logic.

#### Scenario: A JCC appointment goes through integriq

- GIVEN an appointment booked against JCC
- WHEN an app books, cancels or asks timeslots through the seam
- THEN the JCC provider calls JCC with `Authorization: Bearer <key>` and the app holds no HTTP client
- @e2e exclude covered by tests/Unit/Appointment/JccAppointmentProviderTest.php (phpunit); the provider has no screen of its own
