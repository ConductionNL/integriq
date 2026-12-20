<?php

/**
 * Upserts synced objects through OpenRegister.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use Throwable;

/**
 * An {@see ObjectUpserter} over OpenRegister's ObjectService.
 *
 * The stored object is merged with the payload, so fields the sync does not own
 * (a case's handling in dossiq, say) survive a run.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class OpenRegisterObjectUpserter implements ObjectUpserter {
	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister's object service.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * Upsert one payload.
	 *
	 * @param array<string, mixed> $target  `register` and `schema` (slugs) and `dryRun` (compare only; absent counts
	 *                                      as a dry run).
	 * @param array<string, mixed> $payload The payload, with `@self.id`.
	 *
	 * @return string `created`, `updated` or `unchanged`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function upsert(array $target, array $payload): string {
		$uuid   = (string)($payload['@self']['id'] ?? '');
		$fields = $payload;
		unset($fields['@self']);

		$stored = $this->stored(uuid: $uuid);
		$fields = (new KeptFields(keep: (array)($payload['@self']['keep'] ?? [])))->apply(stored: $stored, fields: $fields);
		$change = (new PayloadDiff())->change(stored: $stored, fields: $fields);
		if ($change === PayloadDiff::UNCHANGED || ($target['dryRun'] ?? true) !== false) {
			return $change;
		}

		$where   = new ObjectFindTarget(register: (string)($target['register'] ?? ''), schema: (string)($target['schema'] ?? ''));
		$options = new ObjectSaveOptions(target: $where, uuid: $uuid);
		$this->objectService->saveObject(object: array_replace(($stored ?? []), $fields), options: $options, _rbac: false, _multitenancy: false);

		return $change;
	}//end upsert()

	/**
	 * The stored object, or null when there is none.
	 *
	 * @param string $uuid The id.
	 *
	 * @return array<string, mixed>|null The stored fields.
	 */
	private function stored(string $uuid): array|null {
		try {
			$found = $this->objectService->find(id: $uuid, _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return null;
		}

		if ($found === null) {
			return null;
		}

		return $found->getObject();
	}//end stored()
}//end class
