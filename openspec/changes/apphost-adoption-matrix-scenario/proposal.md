# The apphost-adoption matrix scenario says what the repair step does

The scenario "Admin-customised action matrix survives upgrade" said the generic `InitializeActions` step "only seeds an empty matrix". OpenRegister's `GenericInitializeActionsTest::testAnExistingMatrixGainsASeededActionItLacks` shows it also adds seeded actions a stored matrix lacks, and `testAnEntryAlreadyStoredIsNeverOverwritten` shows a stored entry is never overwritten. The scenario now says both, and its exclude line names both tests and no longer needs the "not matched by the scenario text" note.

Source: review of ConductionNL/integriq#6105, story ConductionNL/integriq#6106.
