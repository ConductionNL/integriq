# Keeping a configuration in git

An integriq configuration (its sources, mappings, rules, endpoints, synchronizations and jobs)
can be kept as files in a git repository. You review a change as a pull request, and another
instance imports the reviewed files after a preview. Integriq reads and writes the files; git,
the remote and the review stay in your own pipeline.

## The directory

`occ integriq:config:export` writes one index file and one JSON file per entity:

```text
integriq-configuration.json
sources/brp-haalcentraal.json
mappings/woo-index-publication.json
synchronizations/woo-publications.json
```

Each file has sorted keys and ends with a newline. Fields that differ per instance or per run
(`id`, `uuid`, `created`, `updated`, `dateModified`, `lastRun`, `nextRun`) are left out, so
exporting an unchanged configuration twice writes the same bytes, and editing one mapping
changes one file.

No secret is written. Passwords, keys and tokens are replaced by `***REDACTED***`. A source that
uses a `credentialRef` keeps the reference, not the credential. Entities are named by their slug;
one without a slug is written under its uuid and the export warns about it, because that file
name changes on another instance. Give it a slug.

## Export, commit, review, import

1. Export into a git working tree:

   ```bash
   occ integriq:config:export <configuration-id> ./integriq-config
   ```

   The command prints how many files changed and which.

2. Commit and push the change, and open a pull request:

   ```bash
   cd integriq-config
   git add -A
   git commit -m "Map the Woo publication subject"
   git push
   ```

3. Review the pull request. Each changed file is one entity.

4. On the receiving instance, check out the reviewed files and preview the import:

   ```bash
   occ integriq:config:import ./integriq-config --user=admin
   ```

   `--user` is required: it names the account the preview and the import run as, and that
   account's rights decide what may be read and written. occ has no logged-in user of its own,
   and integriq never falls back to a system account.

   The preview lists what would be created and updated, collisions, references that do not
   resolve, and sources whose credentials have to be entered again. Nothing is written.

5. Import when the preview is what you expect:

   ```bash
   occ integriq:config:import ./integriq-config --user=admin --confirm
   ```

   The import goes through the same path as the import on the configuration screen. Enter the
   credentials the preview listed afterwards.

## Flows travel through the screen and the API, not through occ

The flows that drive a configuration's synchronizations are not written by
`integriq:config:export` and are skipped by `integriq:config:import`; both commands say so.
occ has no signed-in user and no organisation, and a flow is always read and written as a user
in an organisation. Move a configuration with its flows through the configuration screen or
the API instead:

- `POST /api/configurations/{id}/export` writes the configuration with its flows. A flow
  belongs to the configuration when it is a member of it (OpenRegister stores the
  configuration's id on the flow as `configuration`); nothing is inferred from what its steps
  reference. Each flow keeps its uuid, slug and configuration, and its step references to
  sources, mappings and synchronizations are written as slugs.
- `POST /api/configurations/import/preview` shows per flow whether it is new, changed or
  unchanged, and which version it ends up on. `POST /api/configurations/import` then imports it.

On import a flow is matched by uuid, then by app and slug, in your active organisation. A new
flow arrives disabled, as a draft. A flow that is published and whose steps changed gets a new
draft version next to the published one, which keeps running until you publish the draft on the
flow's page. Nothing is published by an import.

Flows alone move through OpenRegister's flow list (Import flows, and Export on selected flows)
or its API (`GET /api/flows/export`, `POST /api/flows/import/preview`, `POST /api/flows/import`).

Import accepts `--output=json` for scripts. Export exits with 0 when it wrote the
directory, 1 when it failed and 2 when the configuration holds nothing; import exits with 0 after
a preview or an import and 1 when `--user` is missing or names no account, the directory cannot
be read or the import failed.

## Running and testing from the shell

The same objects can be listed, run and tested with `occ`, by uuid or slug:

| Command | Does |
| --- | --- |
| `integriq:source:list`, `integriq:source:test <source>` | List sources, test one the way the Test connection button does |
| `integriq:synchronization:list`, `integriq:synchronization:run <synchronization> [--test]` | List synchronizations, run one; `--test` writes nothing |
| `integriq:job:list`, `integriq:job:run <job>` | List jobs, run one |

Each exits with 0 on success, 1 on a failed run or test and 2 when the object is not found.
