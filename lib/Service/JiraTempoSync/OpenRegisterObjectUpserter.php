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
use OCA\OpenRegister\Kernel\Contracts\Processes\LifecycleOffEdgeMoveInterface;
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
 * An update whose state the lifecycle refuses (a Jira status that moved back,
 * In Progress to To Do) is mirrored as well: the state is moved through
 * OpenRegister's off-edge move on behalf of integriq, which records the app and
 * the reason, and the other fields are saved after it. Without that contract,
 * or when the state did not change, the refusal stands.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class OpenRegisterObjectUpserter implements ObjectUpserter {
	/**
	 * Why a state is moved off the lifecycle's transitions, as OpenRegister records it.
	 */
	private const MOVE_REASON = 'The issue or time tracker moved this status; the sync mirrors it.';

	/**
	 * Constructor.
	 *
	 * @param ObjectService                       $objectService OpenRegister's object service.
	 * @param LifecycleStatesKeeperInterface|null $keeper        Lets a create keep the state it carries.
	 * @param LifecycleOffEdgeMoveInterface|null  $offEdge       Moves a state the tracker set off the lifecycle's transitions.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LifecycleStatesKeeperInterface|null $keeper=null,
		private readonly LifecycleOffEdgeMoveInterface|null $offEdge=null,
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

		$write = ['uuid' => $uuid, 'object' => array_replace(($stored ?? []), $fields), 'create' => ($stored === null)];
		$this->save(target: $target, write: $write + ['fields' => $fields, 'from' => ($stored['status'] ?? null)]);

		return $change;
	}//end upsert()

	/**
	 * Save one object; a create keeps the state it carries when the keeper is there.
	 *
	 * @param array<string, mixed> $target `register` and `schema` (slugs).
	 * @param array<string, mixed> $write  `uuid`, `object`, `create` (no stored object yet), `fields` (the payload's) and
	 *                                     `from` (the stored status).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	private function save(array $target, array $write): void {
		$save = fn (): mixed => $this->saveObject(target: $target, write: $write);
		if ($write['create'] === true && $this->keeper !== null) {
			$this->keeper->keepingStates(operation: $save);
			return;
		}

		try {
			$save();
		} catch (Throwable $refused) {
			$this->moveState(write: $write, refused: $refused);
			// The move rewrote fields the lifecycle derives (readOnly ones too), so merge onto what is stored now.
			$fresh = array_replace(($this->stored(uuid: (string)$write['uuid']) ?? []), (array)$write['fields']);
			$this->saveObject(target: $target, write: ['object' => $fresh] + $write);
		}
	}//end save()

	/**
	 * Hand one object to OpenRegister.
	 *
	 * @param array<string, mixed> $target `register` and `schema` (slugs).
	 * @param array<string, mixed> $write  `uuid` and `object`.
	 *
	 * @return mixed What OpenRegister returned.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	private function saveObject(array $target, array $write): mixed {
		$where   = new ObjectFindTarget(register: (string)($target['register'] ?? ''), schema: (string)($target['schema'] ?? ''));
		$options = new ObjectSaveOptions(target: $where, uuid: (string)$write['uuid']);

		return $this->objectService->saveObject(object: (array)$write['object'], options: $options, _rbac: false, _multitenancy: false);
	}//end saveObject()

	/**
	 * Move the state the tracker set off the lifecycle's transitions, or rethrow the refusal.
	 *
	 * Only an update whose status changed, and only when OpenRegister offers the
	 * off-edge move; that move records integriq and the reason.
	 *
	 * @param array<string, mixed> $write   `uuid`, `object`, `create` and `from`.
	 * @param Throwable            $refused The refusal of the plain save.
	 *
	 * @return void
	 *
	 * @throws Throwable The refusal, when the state cannot be moved.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	private function moveState(array $write, Throwable $refused): void {
		$to = $write['object']['status'] ?? null;
		if ($this->offEdge === null || $write['create'] === true || is_string($to) === false || $to === $write['from']) {
			throw $refused;
		}

		$this->offEdge->moveOffTheEdges(objectId: (string)$write['uuid'], toState: $to, app: 'integriq', reason: self::MOVE_REASON);
	}//end moveState()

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
