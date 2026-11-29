<?php

/**
 * Integriq OneRosterClassRoster
 *
 * Maps a OneRoster REST read of `classes` and `enrollments` to the
 * `class-roster` records learniq's ClassRosterSync lands: one record per
 * class with its current pupils and teachers (integriq#3888).
 *
 * @category Service
 * @package  OCA\Integriq\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-an-import-job-may-hand-a-schools-classes-to-learniq-as-class-roster-records
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Exchange;

/**
 * OneRoster 1.1/1.2 `classes` + `enrollments` to `class-roster` records.
 *
 * A class becomes `{externalId, externalSource, name, academicYear,
 * programmeYear, learnerIds, teacherIds}`. Only `active` classes and
 * enrollments count; a `tobedeleted` one is left out, so learniq withdraws a
 * leaver. Members are named by the user's `username` when the read carries
 * it (the Nextcloud user id at a school that signs in with the same
 * account), else by their `sourcedId`; learniq refuses a pupil it does not
 * know with ROSTER-UNKNOWN-PUPIL, naming the field.
 *
 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-an-import-job-may-hand-a-schools-classes-to-learniq-as-class-roster-records
 */
class OneRosterClassRoster {

	/**
	 * The enrollment roles that make a pupil.
	 *
	 * @var array<int, string>
	 */
	private const LEARNER_ROLES = ['student'];

	/**
	 * The enrollment roles that make a teacher.
	 *
	 * @var array<int, string>
	 */
	private const TEACHER_ROLES = ['teacher'];

	/**
	 * The class-roster records of one OneRoster read.
	 *
	 * @param array<int, array<string, mixed>> $classes     The `classes` the source answered.
	 * @param array<int, array<string, mixed>> $enrollments The `enrollments` the source answered.
	 * @param string                           $source      The student administration, e.g. `magister`.
	 * @param array<string, string>            $usernames   User `sourcedId` to `username`, from the source's `users`.
	 *
	 * @return array<int, array<string, mixed>> One record per active class, in the source's order.
	 *
	 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-an-import-job-may-hand-a-schools-classes-to-learniq-as-class-roster-records
	 */
	public function records(array $classes, array $enrollments, string $source, array $usernames=[]): array {
		$members = $this->membersByClass(enrollments: $enrollments, usernames: $usernames);
		$records = [];
		foreach ($classes as $class) {
			$id = (string) ($class['sourcedId'] ?? '');
			if ($id === '' || $this->isActive(row: $class) === false) {
				continue;
			}

			$records[] = [
				'externalId'     => $id,
				'externalSource' => $source,
				'name'           => (string) ($class['title'] ?? ($class['classCode'] ?? '')),
				'academicYear'   => $this->academicYear(class: $class),
				'programmeYear'  => $this->programmeYear(class: $class),
				'learnerIds'     => ($members[$id]['learners'] ?? []),
				'teacherIds'     => ($members[$id]['teachers'] ?? []),
			];
		}

		return $records;
	}//end records()

	/**
	 * The active pupils and teachers per class id.
	 *
	 * @param array<int, array<string, mixed>> $enrollments The enrollments.
	 * @param array<string, string>            $usernames   User `sourcedId` to `username`.
	 *
	 * @return array<string, array{learners: array<int, string>, teachers: array<int, string>}>
	 */
	private function membersByClass(array $enrollments, array $usernames): array {
		$members = [];
		foreach ($enrollments as $enrollment) {
			$class = (string) ($enrollment['class']['sourcedId'] ?? '');
			$user  = (string) ($enrollment['user']['sourcedId'] ?? '');
			if ($class === '' || $user === '' || $this->isActive(row: $enrollment) === false) {
				continue;
			}

			$kind = $this->kindOf(role: (string) ($enrollment['role'] ?? ''));
			if ($kind === '') {
				continue;
			}

			$members[$class] ??= ['learners' => [], 'teachers' => []];
			$name = ($usernames[$user] ?? $user);
			if (in_array($name, $members[$class][$kind], true) === false) {
				$members[$class][$kind][] = $name;
			}
		}

		return $members;
	}//end membersByClass()

	/**
	 * Which list an enrollment role belongs to, or '' for another role (an aide, a guardian).
	 *
	 * @param string $role The OneRoster role.
	 *
	 * @return string `learners`, `teachers` or ''.
	 */
	private function kindOf(string $role): string {
		if (in_array($role, self::LEARNER_ROLES, true) === true) {
			return 'learners';
		}

		if (in_array($role, self::TEACHER_ROLES, true) === true) {
			return 'teachers';
		}

		return '';
	}//end kindOf()

	/**
	 * Whether a row is active: OneRoster marks a removed one `tobedeleted`.
	 *
	 * @param array<string, mixed> $row The class or enrollment.
	 *
	 * @return bool
	 */
	private function isActive(array $row): bool {
		return (string) ($row['status'] ?? 'active') !== 'tobedeleted';
	}//end isActive()

	/**
	 * The school year (`2026-2027`) from the class's first term's `schoolYear`
	 * (the year the school year ends, OneRoster's convention), else ''.
	 *
	 * @param array<string, mixed> $class The class.
	 *
	 * @return string
	 */
	private function academicYear(array $class): string {
		$year = (int) ($class['terms'][0]['schoolYear'] ?? 0);
		if ($year < 1000) {
			return '';
		}

		return ($year - 1).'-'.$year;
	}//end academicYear()

	/**
	 * The programme year (leerjaar) from the class's first grade (`"09"` reads 9), else null.
	 *
	 * @param array<string, mixed> $class The class.
	 *
	 * @return int|null
	 */
	private function programmeYear(array $class): ?int {
		$grade = (string) ($class['grades'][0] ?? '');
		if (ctype_digit($grade) === false) {
			return null;
		}

		return (int) $grade;
	}//end programmeYear()
}//end class
