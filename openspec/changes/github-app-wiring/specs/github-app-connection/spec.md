## ADDED Requirements

### Requirement: The connection shows where the App is installed and how to install it

After the App is created, the GitHub App connection section MUST test the connection by itself and list the repositories the App is installed on. When the App is installed nowhere (no installation id is stored, the test fails at the installation step, or a working test sees no repository), the section MUST show a link to GitHub's install page for the App's slug (`https://github.com/apps/<slug>/installations/new`). It MUST NOT show the link when the App sees at least one repository, nor for a slug that is not a GitHub slug.

#### Scenario: A new App installed nowhere
- GIVEN a created App with slug `example-integriq` and no installation id
- WHEN the administrator opens the Connections tab
- THEN the section shows "Install the App on GitHub", linking to https://github.com/apps/example-integriq/installations/new

#### Scenario: An installed App
- GIVEN a connected App whose test sees two repositories
- WHEN the test answers
- THEN the section lists both repositories and shows no install link
