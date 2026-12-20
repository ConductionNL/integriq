<?php

/**
 * Books Tempo hours through humaniq's typed command instead of its register.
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

use OCP\EventDispatcher\IEventDispatcher;
use RuntimeException;

/**
 * An {@see ObjectUpserter} that books a humaniq time entry by dispatching
 * humaniq's `TimeEntryRequestedEvent` (ADR-041: a sibling app never writes
 * humaniq's register) and hands every other write to OpenRegister.
 *
 * The event keeps the entry in step under the id the sync chose (humaniq
 * REQ-TEC-013..015, humaniq#1633). Until the installed humaniq has that
 * (`TimeEntryRequestExtras` exists), and in a dry run (the event has no
 * compare-only mode), the write goes to OpenRegister as before. The
 * reconcile's `sourceStatus`-only mark goes as an id-only request (humaniq
 * REQ-TEC-016); any other partial payload goes to OpenRegister.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-hours-are-booked-through-humaniqs-command-req-jts-018
 */
final class HumaniqTimeEntryUpserter implements ObjectUpserter {

	/**
	 * Humaniq's booking command.
	 */
	public const EVENT_CLASS = 'OCA\Humaniq\Event\TimeEntryRequestedEvent';

	/**
	 * A class only a humaniq that keeps entries in step by id ships.
	 */
	public const SUPPORT_CLASS = 'OCA\Humaniq\Service\TimeEntryRequestExtras';

	/**
	 * The payload keys the command carries, besides `@self.id`.
	 */
	private const KEYS = [
		'employeeId',
		'date',
		'hours',
		'description',
		'origin',
		'billable',
		'projectId',
		'allocationKey',
		'domainObjectType',
		'domainObjectRef',
		'sourceStatus',
	];

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterObjectUpserter $objects      Every other write, and dry runs.
	 * @param IEventDispatcher           $dispatcher   Dispatches the command.
	 * @param string                     $eventClass   The command's class (a test double in tests).
	 * @param string                     $supportClass The class that proves humaniq keeps entries in step.
	 */
	public function __construct(
		private readonly OpenRegisterObjectUpserter $objects,
		private readonly IEventDispatcher $dispatcher,
		private readonly string $eventClass=self::EVENT_CLASS,
		private readonly string $supportClass=self::SUPPORT_CLASS,
	) {
	}//end __construct()

	/**
	 * Upsert one payload: a humaniq time entry through the command, the rest through OpenRegister.
	 *
	 * @param string               $register The register slug.
	 * @param string               $schema   The schema slug.
	 * @param array<string, mixed> $payload  The payload, with `@self.id`.
	 * @param bool                 $dryRun   Compare only.
	 *
	 * @return string `created`, `updated` or `unchanged`.
	 *
	 * @throws RuntimeException When humaniq refuses or does not answer.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-hours-are-booked-through-humaniqs-command-req-jts-018
	 */
	public function upsert(string $register, string $schema, array $payload, bool $dryRun): string {
		if ($this->booksThroughHumaniq(register: $register, schema: $schema, payload: $payload, dryRun: $dryRun) === false) {
			return $this->objects->upsert(register: $register, schema: $schema, payload: $payload, dryRun: $dryRun);
		}

		$request = ['id' => (string) $payload['@self']['id']];
		foreach (self::KEYS as $key) {
			if (array_key_exists($key, $payload) === true && $payload[$key] !== null) {
				$request[$key] = $payload[$key];
			}
		}

		$class = $this->eventClass;
		$event = new $class('integriq', $request);
		$this->dispatcher->dispatchTyped($event);

		return $this->outcome(refusal: $event->getRefusal(), result: $event->getResult());
	}//end upsert()

	/**
	 * Whether this write is a full time entry booked through the command.
	 *
	 * @param string               $register The register slug.
	 * @param string               $schema   The schema slug.
	 * @param array<string, mixed> $payload  The payload.
	 * @param bool                 $dryRun   Compare only.
	 *
	 * @return bool True for the command.
	 */
	private function booksThroughHumaniq(string $register, string $schema, array $payload, bool $dryRun): bool {
		return $dryRun === false
			&& $register === 'humaniq'
			&& strtolower($schema) === 'timeentry'
			&& isset($payload['@self']['id']) === true
			&& (isset($payload['date']) === true || array_keys($payload) === ['@self', 'sourceStatus'])
			&& class_exists($this->eventClass) === true
			&& class_exists($this->supportClass) === true;
	}//end booksThroughHumaniq()

	/**
	 * The change humaniq answered.
	 *
	 * @param array<string, mixed>|null $refusal The refusal, if any.
	 * @param array<string, mixed>|null $result  The answer, if any.
	 *
	 * @return string `created`, `updated` or `unchanged`.
	 *
	 * @throws RuntimeException When humaniq refused or did not answer.
	 */
	private function outcome(array|null $refusal, array|null $result): string {
		if ($refusal !== null) {
			throw new RuntimeException('humaniq refused the time entry: ' . (string) ($refusal['code'] ?? 'unknown'));
		}

		if ($result === null) {
			throw new RuntimeException('humaniq did not answer the time entry request');
		}

		if (($result['created'] ?? false) === true) {
			return PayloadDiff::CREATED;
		}

		if (($result['updated'] ?? false) === true) {
			return PayloadDiff::UPDATED;
		}

		return PayloadDiff::UNCHANGED;
	}//end outcome()
}//end class
