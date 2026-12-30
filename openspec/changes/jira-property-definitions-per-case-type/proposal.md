# Proposal: Jira case properties carry the definition of their own case type

## Why
dossiq's `conduction-issues` 1.3.0 (dossiq#10863) gives Taak, Bug, Wens and Vraag each their own case type with their own property definitions. `jira-tempo-settings.propertyDefinitions` is one name to uuid map, so a Bug case would carry Issue's definition ids, which Bug's form and filters do not read. `component` became an enum of app ids, and the Jira mapping writes the raw Jira component name, which the choice list does not offer.

Story: ConductionNL/integriq#5720 (epic #5716).

## What changes
- `jira-issue-to-case` looks a property's definition up under the case's case type uuid first (`propertyDefinitions[<caseType>][<name>]`, the shape GitHub uses since #5696), then in a flat name to uuid map.
- `jira-tempo-settings.components`: `values` maps a Jira component name (lower case) to the `component` value; a name it does not list becomes `unknown`; with `unknown` empty the Jira name passes through, as before.
- The README gives the Conduction overlay: `typeCaseTypes`, `propertyDefinitions` per case type and `components`.

## Out of scope
- Shipping uuids in the package (`ConfigurationPackagesTest` forbids organisation values).
- Split mode, whose profiles already carry their own definitions.
