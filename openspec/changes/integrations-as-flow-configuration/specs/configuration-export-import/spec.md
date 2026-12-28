## ADDED Requirements

### Requirement: A package folder of any size imports from the browser

The import screen MUST join a chosen package folder into one import document in the browser, with the same result as `ConfigurationDirectoryCodec::join()`: the shallowest `integriq-configuration.json` is the index, only files below its folder belong to the package, every listed path MUST sit directly in its component's folder, and each entity is keyed by its slug (or its file name without one). The screen MUST send that document as one JSON request for the preview and again, with `confirmed`, for the import, and MUST NOT post one multipart part per file, because PHP drops a request with more parts than `max_file_uploads` (20 by default) before Nextcloud loads. A folder that is no package MUST show why and send nothing. A zip MUST still be uploaded as one file.

#### Scenario: A folder of 57 files imports
@e2e exclude covered by Vitest for ImportPreviewDialog and configurationFolder
- **GIVEN** the Jira/Tempo package folder with 57 files and PHP's default `max_file_uploads` of 20
- **WHEN** an admin chooses the folder on the import screen
- **THEN** the preview is fetched with one JSON request holding the joined document, and the import sends the same document with `confirmed`

#### Scenario: A folder without an index is refused in the browser
@e2e exclude covered by Vitest for ImportPreviewDialog
- **GIVEN** a chosen folder with no `integriq-configuration.json`
- **WHEN** the screen joins it
- **THEN** it shows that the folder is not a configuration package and sends no request

#### Scenario: A listed path outside its component folder is refused
@e2e exclude covered by Vitest for configurationFolder
- **GIVEN** an index that lists `../secrets.json` under `sources`
- **WHEN** the screen joins the folder
- **THEN** it refuses the folder and names the path, as the server's join does

#### Scenario: One fixture pins both joins
@e2e exclude covered by Vitest tests/vitest/configurationFolderParity.spec.js and PHPUnit tests/Unit/Command/Integration/ConfigurationDirectoryCodecParityTest.php, both against tests/fixtures/configuration-package/joined.json
- **GIVEN** the package fixture folder under `tests/fixtures/configuration-package/`
- **WHEN** the browser join (`configurationFolder.js`) and the server join (`ConfigurationDirectoryCodec::join()`) each join it
- **THEN** both produce the same import document, `joined.json`, key for key and in order

#### Scenario: A folder too large to post is refused in the browser
@e2e exclude covered by Vitest tests/vitest/configurationFolderSize.spec.js; the limit itself comes from the page's initial state `import_post_limit`
- **GIVEN** a joined folder larger than the server's request size limit
- **WHEN** the administrator chooses it on the import screen
- **THEN** the screen names the joined size and the limit, and sends nothing

### Requirement: The github-app source installs as a package

`configurations/github-app/` MUST be a configuration package with its own `integriq-configuration.json`, so the import screen and `occ integriq:config:import` accept it, and the `github-issues` package's `preferSource: github-app` resolves once it is installed.

#### Scenario: The github-app package imports
@e2e exclude covered by PHPUnit for GitHubAppPackageTest
- **GIVEN** the shipped `configurations/github-app/` folder
- **WHEN** it is joined as the import joins a package
- **THEN** it yields the `github-app` source, and its index lists every file in the folder
