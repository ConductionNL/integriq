---
kind: code
depends_on: []
---

# Proposal: markdown-to-adf

## Summary

`convertFormat` reads Atlassian Document Format (ADF) into Markdown and text, but cannot go the other way. This change adds `markdown` to `adf`, so a mapping can send a case's Markdown to Jira as a rich document.

## Why

The Jira write-back (integriq#5240) sends a case's description to its Jira issue. Jira's v3 API only takes ADF. Without a converter the description would arrive flattened to plain paragraphs, and every heading, list, code block and table would be lost on the first edit made in dossiq.

## What changes

- `MarkdownToAdf`, with `MarkdownInline` and `MarkdownTable`, registered in `FormatConverterRegistry` for `markdown` to `adf`. It reads what `AdfToMarkdown` writes: headings, bullet and numbered lists (nested too), fenced code with its language, quotes, rules, pipe tables, the inline marks strong, em, strike, code and link, and hard breaks.
- `FormatConverter::convert()` may return an array (a document) as well as a string.
- Delta on REQ-FSS-002 of flow-sync-steps.

## Out of scope

Wiring the converter into a Jira flow. That is a separate story.
