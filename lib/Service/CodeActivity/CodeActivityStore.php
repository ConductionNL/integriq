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
