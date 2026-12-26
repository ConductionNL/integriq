# Delta for flow-sync-steps

## MODIFIED Requirements

### Requirement: Mappings convert between document formats (REQ-FSS-002)

The Twig function `convertFormat(value, from, to)` MUST convert a value between named document formats. It MUST support `adf` to `markdown`, `adf` to `text` and `markdown` to `adf`. `markdown` to `adf` MUST return an ADF document (not a string) that keeps headings, bullet and numbered lists (nested too), fenced code with its language, quotes, rules, pipe tables and the inline marks strong, em, strike, code and link, and MUST keep a line break inside a paragraph as a hard break. The ADF it writes MUST be a document Jira accepts: every list item MUST start with a paragraph, a quote MUST hold only blocks ADF allows there, a line of `---` MUST end the paragraph above it, and a link mark MUST be written only for an http, https or mailto href. An unknown pair MUST fail the mapping with an error naming the pair. A scalar input MUST pass through as text. The same format on both sides MUST return the value as it is. Another format MUST be able to join by registering a converter.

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

#### Scenario: An empty list item is still valid ADF
@e2e exclude pure function; covered by MarkdownToAdfTest
- **GIVEN** Markdown with a bullet that holds nothing (`- ` on its own line), or an item that opens with a nested list
- **WHEN** it converts to `adf`
- **THEN** every `listItem` starts with a paragraph, empty where the item had no text

#### Scenario: A quote holds only blocks ADF allows there
@e2e exclude pure function; covered by MarkdownToAdfTest
- **GIVEN** a `>` quote that contains a heading, a rule or a table
- **WHEN** it converts to `adf`
- **THEN** the `blockquote` holds only blocks Jira's ADF schema allows in it, and the disallowed ones are written as paragraphs

#### Scenario: A setext underline is not glued to the paragraph
@e2e exclude pure function; covered by MarkdownToAdfTest
- **GIVEN** a paragraph line followed by a line of `---`
- **WHEN** it converts to `adf`
- **THEN** the paragraph ends before the `---` line, which is read as a rule

#### Scenario: Only safe links become links
@e2e exclude pure function; covered by MarkdownToAdfTest
- **GIVEN** `[text](href)` with an href that is not http, https or mailto, or a URL that contains parentheses
- **WHEN** it converts to `adf`
- **THEN** a link mark is written only for http, https and mailto, other hrefs stay text, and a URL with balanced parentheses is kept whole

#### Scenario: An unknown pair names itself
@e2e exclude pure function
- **WHEN** `convertFormat(value, 'text', 'adf')` runs
- **THEN** the mapping fails with an error naming `text` to `adf`
