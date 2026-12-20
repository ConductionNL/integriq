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

use OCA\OpenRegister\Kernel\Contracts\Core\LifecycleStatesKeeperInterface;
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
 * A create keeps the state it carries (a closed issue, an approved leave):
 * the sync mirrors history that already happened in Jira and Tempo, so it is
 * created through OpenRegister's historic-import scope instead of starting in
 * the lifecycle's initial state, which refuses it. Permissions, guards and
 * validation still apply. Without that contract (an older OpenRegister) the
 * create runs as before.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class OpenRegisterObjectUpserter implements ObjectUpserter {
	/**
	 * Constructor.
	 *
	 * @param ObjectService                       $objectService OpenRegister's object service.
	 * @param LifecycleStatesKeeperInterface|null $keeper        Lets a create keep the state it carries.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LifecycleStatesKeeperInterface|null $keeper=null,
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

		$this->save(target: $target, write: ['uuid' => $uuid, 'object' => array_replace(($stored ?? []), $fields), 'create' => ($stored === null)]);

		return $change;
	}//end upsert()

	/**
	 * Save one object; a create keeps the state it carries when the keeper is there.
	 *
	 * @param array<string, mixed> $target `register` and `schema` (slugs).
	 * @param array<string, mixed> $write  `uuid`, `object` and `create` (no stored object yet).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	private function save(array $target, array $write): void {
		$where   = new ObjectFindTarget(register: (string)($target['register'] ?? ''), schema: (string)($target['schema'] ?? ''));
		$options = new ObjectSaveOptions(target: $where, uuid: (string)$write['uuid']);
		$save    = fn (): mixed => $this->objectService->saveObject(object: (array)$write['object'], options: $options, _rbac: false, _multitenancy: false);
		if ($write['create'] === true && $this->keeper !== null) {
			$this->keeper->keepingStates(operation: $save);
			return;
		}

		$save();
	}//end save()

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
