## ADDED Requirements

### Requirement: Jira attachments are stored with their cases (REQ-JTS-036)

Every attachment of a synced Jira issue SHALL be stored as a file of the issue's case, streamed through the `jira-cloud` source, once.

#### Scenario: An attachment is stored with its case
- GIVEN a Jira issue with attachments
- WHEN the issue sync writes its case
- THEN each attachment is downloaded through the `jira-cloud` source and stored as a file of the case in Nextcloud under its Jira file name
- AND a contract on the `jira-attachments` synchronization links its Jira attachment id to the case and keeps its file name, address, author and date
- AND neither the case nor the file holds a Jira id

#### Scenario: An attachment is stored once
- GIVEN an attachment already stored
- WHEN the issue is synced again
- THEN the file is not downloaded or written again

#### Scenario: A failed download is tried again
- GIVEN an attachment whose download saved no file
- WHEN the issue is synced again
- THEN the attachment is fetched again, because its contract records the error instead of being committed

#### Scenario: Inline media survive Jira
- GIVEN a description or comment with an inline image or file (an ADF media node)
- WHEN the case or note is written
- THEN the reference names the stored file of the case (`[attachment: <file name>]`), not a Jira media id

#### Scenario: Existing cases get their files
- GIVEN a case written before the attachment flow, whose Jira issue has attachments
- WHEN the `jira-attachments-backfill` flow runs
- THEN each attachment is stored as a file of the case and has a committed `jira-attachments` contract
- AND an issue Jira restricts, or whose case was never written, is skipped

#### Scenario: A second backfill downloads nothing
- GIVEN the backfill has finished
- WHEN it runs again
- THEN every attachment decides `skip` and no file is fetched

#### Scenario: A large backfill fits in 512 MB
- GIVEN the full history with all attachments
- WHEN the backfill runs on cloud.conduction.nl
- THEN files are streamed, not held in memory, and peak memory stays flat across slices

#### Scenario: HR stays out
- GIVEN the issue sync leaves out the HR project
- THEN no HR attachment is fetched

#### Scenario: Files people added stay
- GIVEN a case with a file that was not an attachment in Jira
- WHEN the issue's attachments are stored
- THEN that file is kept
