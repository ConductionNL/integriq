# Tasks: markdown-to-adf

- [x] 1. `MarkdownToAdf` converter with its inline and table helpers, registered for `markdown` to `adf` (REQ-FSS-002). Verify: `MarkdownToAdfTest`.
- [x] 2. `FormatConverter::convert()` may return a document as well as a string. Verify: `FormatConverterRegistryTest`.
- [x] 3. Round-trip test on the converter fixture. Verify: `MarkdownToAdfTest`.
- [x] 4. Empty paragraph in an empty or list-first `listItem` (integriq#5280). Verify: `MarkdownToAdfTest`.
- [x] 5. Blocks inside a quote limited to what ADF allows (integriq#5280). Verify: `MarkdownToAdfTest`.
- [x] 6. `startsBlock` recognises a rule line (integriq#5280). Verify: `MarkdownToAdfTest`.
- [x] 7. Link href allow-list and balanced parentheses (integriq#5280). Verify: `MarkdownToAdfTest`.
- [x] 8. The two closing comments in `MarkdownTable` name `starts()` and `read()` (integriq#5280).
