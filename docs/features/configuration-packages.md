# Configuration packages

A configuration package is an integration you import instead of install. It holds sources, synchronizations, mappings and OpenRegister flows in one directory under `configurations/`. Every run is a flow run you can open, with the input, output and error of each step.

## The packages

| Package | What it syncs |
|---|---|
| `atlassian-jira-tempo` | Jira issues, comments and watchers to dossiq cases; Tempo worklogs and leave to humaniq; CRM issues to pipelinq; prepaid hour cards to shillinq. |
| `github-issues` | GitHub issues and dossiq cases, both ways, with publishing of a case as a new issue. |
| `github-app` | A GitHub App this instance creates and connects itself. `github-issues` can use it. |

Each package directory has a README with its flows and setup.

## Import a package

1. Open Integriq, Configurations, Import, and choose the package directory or its export file.
2. Check the preview: it lists every source, mapping, synchronization and flow, and whether it is new or updates one you have.
3. Confirm. Flows arrive disabled, so nothing runs yet.

The same import works through the API: `POST /api/configurations/import` with the package as `document`.

## Your own values

A package holds no value of one organisation. Your values sit in the package's settings mapping (`jira-tempo-settings`, `github-issues-settings`). Every flow reads it in its first step, under `settings`.

Keep your values in an overlay: a directory with a mapping of the same slug, and the synchronizations whose query names your projects. Import it after the package. The overlay replaces those objects as a whole, so re-importing a newer package never loses your values: import the overlay again after it.

## Dry run first

Run the package's poll flow as a dry run from the flow screen. Open the run. Each step reports what it would create, update or leave unchanged. Sources are read; nothing is written, and no note, follow or contract is made.

## Moving from a hand-written sync

An older integriq kept the Jira, Tempo and GitHub settings in app config. A package may ship an `app-config-migration.json` that says where those values go. After you import the package, run `occ maintenance:repair`: the values move once. The old keys are removed after the flow the plan names has run successfully. Secrets never move; register them in the credential broker.

## Make your own

Export a configuration to a directory with `occ integriq:config:export <configuration> <directory>`, edit it in git and import it again. Keep each flow's name equal to its file name: the import matches a flow by app and name.

Next: open the README of the package you need and follow its setup.
