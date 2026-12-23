# http-call-engine (delta)

## ADDED Requirements

### Requirement: A source can log in with a session it opens through a login call (REQ-SLG-001)

A source with `auth: "session-login"` MUST describe its session in
`configuration.authentication`: `login` (`method`, `endpoint`, `body`, `tokenPath`), `send`
(`header`, optional `prefix`) and an optional `logout` (`method`, `endpoint`). The login body may
hold `{credentialRef: {...}}` placeholders; they MUST be resolved through the credential broker
only when the engine logs in, and the secret MUST NOT reach the call log. The engine MUST log in
before the first call, send the session token in the declared header, log in again and repeat
the call once when the answer is 401, and keep the token in memory only. A call to the declared
logout line MUST carry the token and end the session. The login and logout MUST pass the source's
read-only guard (REQ-ROG-001) like any other call: a read-only source that does not declare them
in `readOnlyAllow` refuses them. A failed login MUST answer 502 with a JSON `error` and send
nothing else. Every login the engine sends, including a failed one and a renewal, MUST be
written to the call log as an outbound row with its method, path, status and duration only:
never its body, its credential or the session token it answers with. The logout is an ordinary
call of the source and is logged like one.

#### Scenario: The first call logs in and carries the session token
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testTheFirstCallLogsInAndCarriesTheToken` (phpunit)
- GIVEN a `session-login` source whose login answers `{"token": "t1"}` at `tokenPath` `token`
- WHEN a flow calls `GET /v1/ledger`
- THEN the engine first sends the login call with the resolved credential in its body
- AND the ledger call carries the header `Authorization: t1`
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testTheFirstCallLogsInAndCarriesTheToken` (phpunit); login first, then the token on the call

#### Scenario: An expired session is renewed once
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testAnExpiredSessionIsRenewedOnce` (phpunit)
- GIVEN a logged-in `session-login` source
- WHEN a call answers 401
- THEN the engine logs in again and repeats the call once with the new token
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testAnExpiredSessionIsRenewedOnce` (phpunit); a 401 logs in again and repeats once

#### Scenario: A read-only source that does not declare its login sends nothing
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testAnUndeclaredLoginOnAReadOnlySourceSendsNothing` and `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAnUndeclaredSessionLoginSendsNothing` (phpunit)
- GIVEN a `session-login` source with `readOnly: true` and an empty `readOnlyAllow`
- WHEN a flow calls `GET /v1/ledger`
- THEN the login is refused, no request leaves the process, and the answer is 502 naming the refusal
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testAnUndeclaredLoginOnAReadOnlySourceSendsNothing` (phpunit); an undeclared login sends nothing

#### Scenario: The logout call ends the session
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testTheLogoutEndsTheSession` (phpunit)
- GIVEN a logged-in `session-login` source with `logout` `DELETE /v1/session`
- WHEN a flow calls `DELETE /v1/session`
- THEN that call carries the token and the next call logs in again
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testTheLogoutEndsTheSession` (phpunit); the logout carries the token and the next call logs in again

#### Scenario: The session login is in the call log without its secrets
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testEachLoginIsRecordedWithoutItsSecrets` and `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testAFailedTransferIsRecordedAndARecorderFailureIsHarmless` (phpunit)
- GIVEN a `session-login` source whose login body holds a credential and answers a token
- WHEN a flow calls `GET /v1/ledger`
- THEN one outbound call log row records the login's method, path, status and duration
- AND neither the credential nor the token appears anywhere in that row
- AND a login that fails to transfer is recorded too, with status 0 and the failure's class name
- @e2e exclude covered by `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testEachLoginIsRecordedWithoutItsSecrets`; `tests/Unit/Service/Call/SessionLoginSourceCallTest.php::testAFailedTransferIsRecordedAndARecorderFailureIsHarmless` (phpunit); login row without secrets, a failed transfer recorded with status 0

#### Scenario: A dry run ends the session it opened
- @e2e exclude covered by `tests/Unit/Flow/SourceCallNodeTest.php::testADryRunSendsTheDeclaredLogoutOnly` (phpunit)
- GIVEN a session-login source that declares its logout, and a flow whose step calls exactly that method and endpoint
- WHEN the flow runs as a dry run
- THEN the logout step is sent like a read (it ends the session the dry run's own login opened), and every other non-GET step is still reported as skipped and not sent
- AND a step with a templated source or endpoint, or on a source that is not session-login, is skipped as before
- @e2e exclude covered by `tests/Unit/Flow/SourceCallNodeTest.php::testADryRunSendsTheDeclaredLogoutOnly`; `tests/Unit/Flow/SourceCallNodeTest.php::testADryRunSkipsALogoutShapedCallOnAnOrdinarySource` (phpunit); a dry run sends only the declared logout
