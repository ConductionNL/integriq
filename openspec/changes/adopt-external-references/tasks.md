# Tasks: adopt-external-references

- [x] 1. Write `openspec/changes/adopt-external-references/` in integriq
- [x] 2. `occ integriq:contracts:adopt-external-refs` that fills contracts from the old fields, then empties them, idempotent
- [ ] 3. Schema PRs in dossiq and humaniq that mark the properties deprecated
- [ ] 4. Run on cloud (Ruben or coordinator, not a worker)
- [ ] 5. Add the note migration of integriq#5744 to the command once it lands
