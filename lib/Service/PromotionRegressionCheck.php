<?php

/**
 * Integriq Promotion Regression Check
 *
 * Runs the test cases of every mapping and synchronization in a configuration
 * that is about to be promoted, and answers which of them fail. Nothing is
 * recorded: it reads the exported document and replays the cases.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-automation-integration-regression-tests/specs/integration-regression-tests/spec.md#requirement-the-promotion-preview-shows-failing-cases-before-a-change-goes-live-req-irt-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * The failing test cases of an exported configuration.
 *
 * @spec openspec/changes/archive/2026-11-24-automation-integration-regression-tests/specs/integration-regression-tests/spec.md#requirement-the-promotion-preview-shows-failing-cases-before-a-change-goes-live-req-irt-005
 */
class PromotionRegressionCheck {

	/**
	 * The export's component groups that carry test cases, and the subject type each is.
	 *
	 * @var array<string,string>
	 */
	private const GROUPS = ['mappings' => 'mapping', 'synchronizations' => 'synchronization'];

	/**
	 * Constructor.
	 *
	 * @param RegressionSuiteService $suites Replays a subject's cases.
	 */
	public function __construct(
		private readonly RegressionSuiteService $suites,
	) {
	}//end __construct()

	/**
	 * Every failing case of the document's mappings and synchronizations.
	 *
	 * A case names its subject by uuid or by slug, so each subject is asked
	 * under every identifier it carries; a case is listed once.
	 *
	 * @param array<string,mixed> $document The exported OAS document.
	 *
	 * @return list<array{subjectType:string,subjectId:string,caseId:string,caseName:string}>
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-integration-regression-tests/specs/integration-regression-tests/spec.md#requirement-the-promotion-preview-shows-failing-cases-before-a-change-goes-live-req-irt-005
	 */
	public function failingCases(array $document): array {
		$failing = [];
		foreach (self::GROUPS as $group => $subjectType) {
			$entities = ($document['components'][$group] ?? []);
			if (is_array($entities) === false) {
				continue;
			}

			foreach (self::subjects(entities: $entities) as [$key, $entity]) {
				foreach (self::identifiers(key: $key, entity: $entity) as $subjectId) {
					$found   = $this->suites->failures(subjectType: $subjectType, subjectId: $subjectId);
					$failing = self::merged(failing: $failing, subject: ['subjectType' => $subjectType, 'subjectId' => $subjectId], found: $found);
				}
			}
		}

		return array_values($failing);
	}//end failingCases()

	/**
	 * The entities of one component group, each with the key it is listed under.
	 *
	 * ConfigurationService::exportConfiguration() groups a component's entities by
	 * kind (`mappings.mapping`, `synchronizations.<source>/<target>`), each kind a list,
	 * while a hand-written or older document keys them by slug. Both are read: a list
	 * under a key is unpacked, so its entities are asked by their own slug and id and
	 * the kind's name is never taken for a subject.
	 *
	 * @param array<int|string,mixed> $entities The component group.
	 *
	 * @return list<array{0: int|string, 1: mixed}>
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-integration-regression-tests/specs/integration-regression-tests/spec.md#requirement-the-promotion-preview-shows-failing-cases-before-a-change-goes-live-req-irt-005
	 */
	private static function subjects(array $entities): array {
		$subjects = [];
		foreach ($entities as $key => $entity) {
			if (is_array($entity) === true && $entity !== [] && array_is_list($entity) === true) {
				foreach ($entity as $index => $member) {
					$subjects[] = [$index, $member];
				}

				continue;
			}

			$subjects[] = [$key, $entity];
		}

		return $subjects;
	}//end subjects()

	/**
	 * The identifiers a case may name an exported entity by: its slug key, slug, id and uuid.
	 *
	 * @param int|string $key    The entity's key in its group.
	 * @param mixed      $entity The entity.
	 *
	 * @return list<string>
	 */
	private static function identifiers(int|string $key, mixed $entity): array {
		$found = [];
		if (is_string($key) === true) {
			$found[] = $key;
		}

		if (is_array($entity) === true) {
			foreach (['slug', 'id', 'uuid'] as $field) {
				if (is_string($entity[$field] ?? null) === true) {
					$found[] = $entity[$field];
				}
			}
		}

		return array_values(array_unique(array_filter($found, static fn (string $value): bool => $value !== '')));
	}//end identifiers()

	/**
	 * Add a subject's failures, each case once.
	 *
	 * @param array<string,array<string,string>> $failing     The failures so far, by case id.
	 * @param array{subjectType: string, subjectId: string} $subject The subject type and the identifier asked.
	 * @param list<array<string,mixed>>          $found       The subject's failures.
	 *
	 * @return array<string,array<string,string>>
	 */
	private static function merged(array $failing, array $subject, array $found): array {
		foreach ($found as $failure) {
			$caseId = (string)($failure['caseId'] ?? '');
			$failing[$caseId] ??= [
				'subjectType' => $subject['subjectType'],
				'subjectId' => $subject['subjectId'],
				'caseId' => $caseId,
				'caseName' => (string)($failure['caseName'] ?? ''),
			];
		}

		return $failing;
	}//end merged()
}//end class
