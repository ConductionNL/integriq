# Delta for flow-sync-steps

## MODIFIED Requirements

### Requirement: Mappings convert between document formats (REQ-FSS-002)

The Twig function `convertFormat(value, from, to)` MUST convert a value between named document formats. It MUST support `adf` to `markdown`, `adf` to `text` and `markdown` to `adf`. `markdown` to `adf` MUST return an ADF document (not a string) that keeps headings, bullet and numbered lists (nested too), fenced code with its language, quotes, rules, pipe tables and the inline marks strong, em, strike, code and link, and MUST keep a line break inside a paragraph as a hard break. An unknown pair MUST fail the mapping with an error naming the pair. A scalar input MUST pass through as text. The same format on both sides MUST return the value as it is. Another format MUST be able to join by registering a converter.

#### Scenario: A rich description becomes markdown
@e2e exclude pure function; covered by the converter fixtures
- **GIVEN** an ADF document with a heading, a nested list, a code block and a link
- **WHEN** `convertFormat(doc, 'adf', 'markdown')` runs
- **THEN** the markdown equals the fixture's expected output

#### Scenario: Markdown goes back to ADF without drift
@e2e exclude pure function; covered by MarkdownToAdfTest
- **GIVEN** the fixture's expected Markdown
- **WHEN** `convertFormat(markdown, 'markdown', 'adf')` runs and the result is converted back with `convertFormat(doc, 'adf', 'markdown')`
- **THEN** the Markdown equals the fixture's expected output

#### Scenario: An unknown pair names itself
@e2e exclude pure function
- **WHEN** `convertFormat(value, 'text', 'adf')` runs
- **THEN** the mapping fails with an error naming `text` to `adf`
