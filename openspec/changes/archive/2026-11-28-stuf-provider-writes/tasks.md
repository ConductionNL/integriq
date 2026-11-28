# Tasks: stuf-provider-writes

- [x] 1. Tests for the mapping, the refusals, the forwarded write and the delivered HTTP status.
- [x] 2. `StufProviderOperationMapper` maps zakLk01 and edcLk01 onto generic operations.
- [x] 3. The mutation events carry the operation; `refuse()` takes a kind.
- [x] 4. The receiver answers a kennisgeving with a Bv03 or Fo03 and maps each kind to its status.
- [x] 5. The receiver refuses a forwarded write.
- [x] 6. Live pass: a creeerZaak, an updateZaak and a voegZaakdocumentToe against an instance with
  the case app installed, plus one refused write read from the caller's side.
  - Done 28 Nov 2026 on a sandbox (NC 34.0.6, MariaDB, OpenRegister main, integriq and dossiq
    development): a `stuf-zkn` source with `acceptsProviderRequests`, `owningApp: dossiq` and a
    WS-Security UsernameToken (encrypted password; envelopes sent with Nonce and Created), a dossiq
    `stufEndpoint` naming it with `acceptsWrites`. FIRST RED: every request answered "not answered by
    any app", HTTP 500: dossiq read its endpoint with RBAC while nobody is signed in on a provider
    request; fixed in dossiq#7106. Then, on `POST /api/stuf-zkn/provider/{sourceId}/cases`:
    creeerZaak Bv03 HTTP 200 (the case opened as dossiq's service account), updateZaak Bv03 HTTP 200
    (title changed), voegZaakdocumentToe Bv03 HTTP 200 (`besluit.pdf` on the case). Refused, read
    from the caller's side: an unmapped zaaktype Fo03 HTTP 400 with dossiq's reason "Het zaaktype is
    niet gekoppeld aan een zaaktype in dossiq."; a document classified less strictly than its type
    Fo03 HTTP 400; a wrong password HTTP 401. Every request has its `[StUF audit]` line.
