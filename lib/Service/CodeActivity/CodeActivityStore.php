<?php

/**
 * Stores code-activity events in integriq's register.
 *
 * @category Service
 * @package  OCA\Integriq\Service\CodeActivity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\CodeActivity;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Saves each event as a `codeActivity` object under an id derived from what it
 * is, so the same commit or action delivered twice (a webhook retry, then the
 * poll) is one object, not two.
 *
 * The write runs without RBAC: integriq records an event on behalf of the
 * person it belongs to, who is not the caller of a webhook. Who may READ it
 * is the schema's rule, which matches `userId` against the caller.
 *
 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-readable-only-by-its-own-user
 */
final class CodeActivityStore {

	public const REGISTER = 'integriq';

	public const SCHEMA = 'codeActivity';

	/**
	 * The fields an event is stored with; the issue keys are not stored.
	 *
	 * @var list<string>
	 */
	private const STORED = ['userId', 'occurredAt', 'kind', 'repository', 'title', 'url', 'caseUuid'];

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
	 * Save the events.
	 *
	 * @param list<array<string, mixed>> $events Linked events from {@see CodeActivityCaseLinker}.
	 *
	 * @return list<string> The ids written, in order.
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-readable-only-by-its-own-user
	 */
	public function record(array $events): array {
		$ids = [];
		foreach ($events as $event) {
			$object = array_intersect_key($event, array_flip(self::STORED));
			if (trim((string) ($object['userId'] ?? '')) === '') {
				continue;
			}

			$id      = self::idOf(event: $object);
			$options = new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA), uuid: $id);
			$this->objectService->saveObject(object: $object, options: $options, _rbac: false, _multitenancy: false);
			$ids[] = $id;
		}

		return $ids;
	}//end record()

	/**
	 * Remove events that happened before the cutoff, at most `$limit` per call.
	 *
	 * @param string  $cutoff An ISO 8601 moment; older events are removed.
	 * @param integer $limit  The most events removed in one call.
	 *
	 * @return integer The number removed.
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-readable-only-by-its-own-user
	 */
	public function removeOlderThan(string $cutoff, int $limit=500): int {
		$target  = new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA);
		$filters = ['register' => self::REGISTER, 'schema' => self::SCHEMA, 'occurredAt' => ['lt' => $cutoff]];
		$found   = $this->objectService->findAll(config: ['filters' => $filters, 'limit' => $limit], _rbac: false, _multitenancy: false);
		$removed = 0;
		foreach ((array) ($found['results'] ?? $found) as $row) {
			$uuid = self::uuidOf(row: $row);
			if ($uuid === '') {
				continue;
			}

			$this->objectService->deleteObject(deletion: new ObjectDeletion(uuid: $uuid, target: $target), _rbac: false, _multitenancy: false);
			$removed++;
		}

		return $removed;
	}//end removeOlderThan()

	/**
	 * The uuid of a found row, an entity or an array.
	 *
	 * @param mixed $row The row.
	 *
	 * @return string The uuid, or ''.
	 */
	private static function uuidOf(mixed $row): string {
		if (is_object($row) === true && method_exists($row, 'getUuid') === true) {
			return (string) $row->getUuid();
		}

		if (is_array($row) === true) {
			return (string) ($row['id'] ?? ($row['@self']['id'] ?? ''));
		}

		return '';
	}//end uuidOf()

	/**
	 * A stable uuid for an event: the same person, kind, link and moment give
	 * the same id.
	 *
	 * @param array<string, mixed> $event The event.
	 *
	 * @return string A version-5-shaped uuid.
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-a-mapped-author-s-commits-and-pull-requests-become-events
	 */
	public static function idOf(array $event): string {
		$hash = sha1(
			string: implode(
				separator: '|',
				array: [
					(string) ($event['userId'] ?? ''),
					(string) ($event['kind'] ?? ''),
					(string) ($event['url'] ?? ''),
					(string) ($event['occurredAt'] ?? ''),
				]
			)
		);

		return sprintf(
			'%s-%s-5%s-%x%s-%s',
			substr(string: $hash, offset: 0, length: 8),
			substr(string: $hash, offset: 8, length: 4),
			substr(string: $hash, offset: 13, length: 3),
			(hexdec(hex_string: $hash[16]) & 0x3) | 0x8,
			substr(string: $hash, offset: 17, length: 3),
			substr(string: $hash, offset: 20, length: 12)
		);
	}//end idOf()
}//end class
