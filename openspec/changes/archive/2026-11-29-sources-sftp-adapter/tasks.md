# Tasks: sources-sftp-adapter

Kind: code. Size M. Row `integriq:src-sftp`.

## Implementation tasks

### Task 1: Settle the library
- **spec_ref**: `openspec/changes/sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-a-partners-sftp-or-ftps-server-is-a-source-req-sftp-001`
- **files**: `composer.json`, `composer.lock`
- **acceptance_criteria**:
  - GIVEN the supported Nextcloud versions WHEN the bundled phpseclib major is checked THEN the decision (use core's or add phpseclib 3) is recorded in the PR with the version found
- [x] Implement
  - Checked 27 Nov 2026 against `composer.lock` of nextcloud/3rdparty for the range in `appinfo/info.xml` (32 to 35): stable32, stable33 and stable34 bundle phpseclib 2.0.55 (namespace `phpseclib\`, no `phpseclib3\Net\SFTP`), stable35 bundles 3.0.57. Core cannot be used on 32 to 34, so integriq ships phpseclib 3 itself. It already did, but only transitively (robrichards/xmlseclibs, through onelogin/php-saml, locked 3.0.59); `composer.json` now requires `phpseclib/phpseclib: ^3.0.57` directly, so the SFTP session does not depend on the SAML stack keeping it. It is not in `extra.nextcloud-core-provided` and must not be: pruning it would break SFTP on 32 to 34. On 35, core's 3.0.57 and integriq's copy share the major, so whichever loads first serves the same API. `RemoteFileLibraryAndSchedulingTest` pins the direct requirement, the absence from the prune list, a 3.x runtime lock entry and the `phpseclib3\` classes the factory loads.
- [x] Test (`composer audit`, the licence gate, and an app load on each supported Nextcloud version)
  > 2026-11-29. `composer audit --no-dev` found two runtime advisories, symfony/expression-language 6.4.48 (CVE-2026-133760) and symfony/http-kernel 6.4.50 (CVE-2026-133743). Both are raised in this PR (6.4.51, and 6.4.52 with core-provided http-foundation 7.4.25), and the audit is now clean. Licences of the 77 runtime packages: MIT 73, Apache-2.0 2, BSD-3-Clause 2 (phpseclib 3.0.59 MIT), all permissive. App load, with the `--no-dev` vendor (core-provided packages pruned) and OpenRegister main a55c0826, on Nextcloud 32.0.15, 33.0.11, 34.0.6 and 35.0.3 (MariaDB 10.11): `app:enable openregister integriq` succeeds, the server boots with both apps loaded, `SftpAdapter` and `FtpsAdapter` load, and `phpseclib3\Net\SFTP` resolves from integriq's vendor and instantiates. Core's `phpseclib\Net\SFTP` (2.x) sits alongside on 32 to 34 and is gone on 35.

### Task 2: The SFTP and FTPS adapters
- **spec_ref**: `openspec/changes/sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-a-partners-sftp-or-ftps-server-is-a-source-req-sftp-001`
- **files**: `lib/Service/Adapter/DataInfra/SftpAdapter.php`, `lib/Service/Adapter/DataInfra/FtpsAdapter.php`, `lib/AppInfo/Application.php`, `lib/Settings/integriq_register.json` (source `hostKeyFingerprint`, `rootPath`)
- **acceptance_criteria**:
  - GIVEN a pinned fingerprint WHEN the server presents another key THEN the connection is refused naming both fingerprints
  - GIVEN a path with .. WHEN any operation is called THEN it is refused
- [x] Implement
- [x] Test (PHPUnit against an SFTP container and an FTPS container in the dev compose)
  - Run 28 Nov 2026: `tests/Integration/RemoteFiles/RemoteFileClientLiveTest.php` against OpenSSH (SFTP) and vsftpd 3.0.5 (FTPS, explicit TLS, certificate from a CA in the system trust), sandbox servers standing in for the compose containers: 7/7. On both: a file delivered to `outbox` is listed with its size, fetched byte for byte, moved to `archive` and deleted; a path with `..` is refused; a wrong password is refused without carrying it. SFTP only: a pinned key the server does not present is refused, naming both fingerprints. The FTPS half also passes against a chrooting vsftpd with root `/exchange`. It self-skips unless `INTEGRIQ_TEST_SFTP`/`INTEGRIQ_TEST_FTPS` are set.
  - The run found one defect: FTPS addressed every path relative to the login directory, because curl reads `ftp://host/a/b` that way, while `RemotePath` hands it an absolute server path. On a server that does not chroot its users, a root such as `/home/partner/exchange` therefore failed (553 on upload), though the same root worked over SFTP. `FtpsSession::urlOf()` now marks the path absolute (`/%2F...`), pinned by `FtpsSessionTest::testAServerPathIsAddressedFromTheServerRoot`; on a chrooted server nothing changes.
  > 2026-11-26, live FTPS attempt (vsftpd 3.0.5 with explicit TLS on loopback, certificate from a CA in the system trust, password through an inject-only broker credential): the TLS login succeeds, but every test run and run fails with 'The FTPS server 127.0.0.1 refused the request for "/exchange/outbox/": RETR response: 500'. `FtpsSession::listFiles()` lists with `MLSD` (RFC 3659), which vsftpd does not implement, so a pickup against a vsftpd partner cannot list anything. A fallback to `LIST` (or `NLST` with `MDTM`/`SIZE`) when `MLSD` answers 500 is still to be built; the SFTP half passed live (task 3).

### Task 3: The pickup synchronization
- **spec_ref**: `openspec/changes/sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-new-files-are-picked-up-and-archived-after-a-safe-local-write-req-sftp-002`
- **files**: `lib/Service/SynchronizationService.php`, the synchronization editor
- **acceptance_criteria**:
  - GIVEN three new CSV files WHEN the pickup runs THEN three files are in the Nextcloud folder and moved to the remote archive, and a second run fetches nothing
  - GIVEN a failed local write WHEN the pickup runs THEN the remote file stays where it was
- [x] Implement
- [x] Test (PHPUnit; one run against the SFTP container)
  > 2026-11-26, live against a real SFTP server (OpenSSH `internal-sftp` on loopback, password sign-in through an inject-only, organisation-scope broker credential, host key pinned as `SHA256:...`, loopback allowed through `egress_allowed_hosts`). Sandbox: Nextcloud 34.0.6 + MariaDB, OpenRegister main 292aa09d.
  > - A pickup synchronization (`outbox`, `*.csv`, `target: files`, `after: move`, `archivePath: archive`) test run lists the three new CSV files and changes nothing.
  > - The first run stores all three in `Partner/inbox` and moves each to the remote `archive` (`after: moved`). The second run picks up nothing. The stored files are byte-identical to the archived ones.
  > - Found and fixed by the run: Nextcloud's `Folder::newFile()` closes the stream it is given, and `FilePickup` closed it again in `finally`. On PHP 8 that throws a TypeError after the write, so the run answered 500 with the file stored but not archived or remembered, and every run stored it again (`export-1 (2).csv`, `export-1 (3).csv`). Fixed by closing only a stream still open. Tested by `FilePickupTest::testAStoreThatClosesTheStreamStillArchivesTheFile`, which errors without the fix. `RemoteFiles` PHPUnit 60/60.
- **note on what is built**: `FilePickup` (the pickup itself) and
  `FilePickupSynchronization`, which `SynchronizationService` runs for a
  synchronization whose `sourceType` is `sftp` or `ftps`, instead of fetching
  objects. Files go to the Files of the synchronization's owner, never of a
  user the configuration names. Each picked-up file is remembered in one
  synchronization contract (`originId` the file name, `originHash` its
  modification time and size, `targetId` where it was stored), so a second run
  fetches nothing and a file sent again with new content is picked up again.
  A test run only lists. A pickup that cannot run stops the run with its
  reason on the run log. The synchronization editor offers "SFTP (file
  pickup)" and "FTPS (file pickup)" as source kinds with
  `FilePickupConfigFields` for the settings.
  `target: mapping` reads each new file into records (`PickedFileRecords`:
  CSV by header row, JSON list/object, JSON lines, XML children of the root)
  through `MappingRecordStore`; `SynchronizationService` processes them as
  fetched objects (approval gate included, no deletion pass) and only then
  `FilePickupSynchronization::complete()` archives and remembers the files.
  The editor offers the target, the file format and the CSV delimiter.
  A file none of whose records was written (every record failed in the run)
  is not archived or remembered: `complete()` reports it as failed and it
  stays on the server for the next run (coordinator decision, 28 Nov 2026,
  option (a)). Tested by `FilePickupMappingTargetTest` and
  `SynchronizationFilePickupTest::testAMappingPickupLeavesAFileWhoseRecordsAllFailedOnTheServer`.
- **left**: the PHPUnit run against an SFTP container needs the dev compose.

### Task 4: Source page, seed and documentation
- **spec_ref**: `openspec/changes/sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-a-partners-sftp-or-ftps-server-is-a-source-req-sftp-001`
- **files**: the source detail page (fingerprint confirmation on first test), `lib/Settings/integriq_seed_data.json`, `docs/`, `l10n/nl.json`, `l10n/en.json`
- **acceptance_criteria**:
  - GIVEN a new SFTP source WHEN the administrator tests it the first time THEN the server's fingerprint is shown for confirmation
- [x] Implement
- [x] Test (Playwright): run live 25 Nov 2026 on NC 34 + MariaDB, `tests/e2e/sftp-source.spec.ts` 4/4. The run found an unreachable server answered 500, not 502: phpseclib's connection exception is now a RemoteFileException.
- **note**: the seed has a dormant `example-sftp-partner` source and a
  `status: disabled` pickup `example-sftp-pickup` for `*.csv`, archiving to
  `processed`. The docs are `docs/features/sftp-ftps-file-pickup.md`. A first
  test of an unpinned source is refused with the server's fingerprint in the
  message. The source page has a "Host key" panel (`SourceHostKeyPanel`):
  "Check the host key" reads the presented fingerprint without logging in
  (`GET /api/sources/{id}/host-key`), and after the administrator ticks that
  they checked it with the partner, "Pin this host key" saves it (`POST`),
  refused with 409 when the server presents another key by then. Both
  endpoints are admin-only.

## Verification
- [x] `openspec validate sources-sftp-adapter --type change --strict` passes (openspec 2.2.0, 25 Nov 2026)
- [x] No TimedJob class added (REQ-DIC-005)
  - `RemoteFileLibraryAndSchedulingTest::testNoTimedJobRunsARemoteFileSource` scans `lib/` for a class that extends TimedJob and lives under the remote file adapter or names one of its classes; there is none.
- [x] PHPUnit and Playwright run, exit codes read
  > 2026-11-29: PHPUnit 11,213 tests, exit 0 with no warnings and no deprecations (the run that clears the four openssl warnings). Playwright `tests/e2e/sftp-source.spec.ts` 4/4 live on Nextcloud 34.0.6 + MariaDB with OpenRegister main.
