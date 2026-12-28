<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->
<!-- SPDX-License-Identifier: EUPL-1.2 -->

# Configuration package fixture

`package/` is a configuration package folder as `occ integriq:config:export` writes it. `joined.json` is the
import document it joins into. The browser join (`src/configurationFolder.js`, test
`tests/vitest/configurationFolderParity.spec.js`) and the server join (`ConfigurationDirectoryCodec::join()`,
test `tests/Unit/Command/Integration/ConfigurationDirectoryCodecParityTest.php`) are both checked against
`joined.json`, so the two joins cannot drift apart without one of the tests failing.

Every component holds at least one entity: an empty component is `[]` in PHP and `{}` in the browser, which is
the same document once posted but not the same value in a test.
