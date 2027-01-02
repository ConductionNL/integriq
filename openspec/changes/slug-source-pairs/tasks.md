# Tasks: slug-source-pairs

- [x] Confirm the id form of the object's register and schema in the events: `ObjectEntity::getRegister()` and `getSchema()` return the stored column as a string, the form the id lookups are built from
- [x] Resolve the slug pair once per request and match direct synchronizations and related-object triggers in both forms
- [x] Tests for both scenarios (`tests/Unit/Service/SynchronizationServiceObjectEventTest.php`)
