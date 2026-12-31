# Tasks

- [x] 1. Verify deliveries through `CredentialBrokerHmacInterface::verifyHmac()` as the credential owner.
- [x] 2. Resolve background secrets through `CredentialBrokerInjectionInterface::resolveInjectable()` as the credential owner.
- [x] 3. Read the acting owner from the credential object (`CredentialOwner`), refusing a missing, deleted or disabled owner.
- [x] 4. Keep the signature header, prefix, signed suffix and secret selectors per scheme as data (`WebhookSignatureProfile`).
- [x] 5. Detect the contracts with `interface_exists`; drop the `SystemOperationCredentials` path.
- [x] 6. Add the beta.7 contract files to the OpenRegister test stubs.
- [x] 7. Unit tests with synthetic fixtures: verify true and false, contract absent, session present, background resolve, owner refusal.
