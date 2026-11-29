## ADDED Requirements

### Requirement: An import job may hand a school's classes to learniq as class-roster records

The exchange target catalogue MUST know `class-roster` with the direction `import`, and an import job of that target MUST hand its records to the owning app through `ExchangeRecordsReceivedEvent`, as the other landed imports do. A OneRoster read of `classes` and `enrollments` MUST map to one record per class that is not `tobedeleted`, holding `externalId` (the class's `sourcedId`), `externalSource`, `name`, `academicYear`, `programmeYear`, and the active `student` and `teacher` enrollments as `learnerIds` and `teacherIds`, each named by the user's `username` when the read carries it, else by its `sourcedId`. Other roles and `tobedeleted` enrollments MUST be left out.

#### Scenario: A class with a leaver
- GIVEN a OneRoster read with class 3H1 (school year ending 2027, grade 09), two active pupils, one pupil `tobedeleted`, a teacher and an aide
- WHEN integriq maps it for source `magister`
- THEN one record for 3H1 holds the two pupils and the teacher, academic year 2026-2027 and programme year 9, and no aide or leaver

#### Scenario: The records reach learniq
- GIVEN an import job of target `class-roster` owned by learniq
- WHEN the job runs
- THEN its records are handed to learniq through `ExchangeRecordsReceivedEvent`, and learniq's answer is the job's result
