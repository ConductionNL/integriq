<?php

/**
 * Integriq's reader of the `integriq.source` entity type.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version GIT: <git_id>
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/source-entity-reader/specs/source-webhooks/spec.md#requirement-a-flow-reads-a-sources-state-through-the-entity-reader-req-swh-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowEntityReadRequest;
use Throwable;

/**
 * Answers a source's state to OpenRegister's entity-read step.
 *
 * The answer is built from an allow-list, so a field added to the source later
 * never reaches a flow by accident. It lands in flow items and run logs, so it
 * holds no secret, credential reference, request configuration or webhook
 * fingerprint (a hash over the secret).
 *
 * @spec openspec/changes/source-entity-reader/specs/source-webhooks/spec.md#requirement-a-flow-reads-a-sources-state-through-the-entity-reader-req-swh-002
 */
class SourceEntityReader {

	/**
	 * The entity type this reader answers for.
	 *
	 * @var string
	 */
	public const ENTITY_TYPE = 'integriq.source';

	/**
	 * Constructor.
	 *
	 * @param ConnectionStoreInterface $store Resolves the source.
	 */
	public function __construct(
		private readonly ConnectionStoreInterface $store,
	) {
	}//end __construct()

	/**
	 * The state of the source a request names, or null when it names none.
	 *
	 * @param FlowEntityReadRequest $request The read: a source uuid or slug.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/source-entity-reader/specs/source-webhooks/spec.md#requirement-a-flow-reads-a-sources-state-through-the-entity-reader-req-swh-002
	 */
	public function __invoke(FlowEntityReadRequest $request): ?array {
		$source = $this->source(reference: trim($request->reference));
		if ($source === null) {
			return null;
		}

		return self::stateOf(data: (array) $source->getObject(), uuid: (string) $source->getUuid());
	}//end __invoke()

	/**
	 * The secret-free state of a source.
	 *
	 * @param array<string, mixed> $data The source.
	 * @param string               $uuid The source's uuid.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/source-entity-reader/specs/source-webhooks/spec.md#requirement-a-flow-reads-a-sources-state-through-the-entity-reader-req-swh-002
	 */
	public static function stateOf(array $data, string $uuid): array {
		$webhook = ($data['configuration']['webhook'] ?? null);
		if (is_array($webhook) === false) {
			$webhook = [];
		}

		$ids = ($webhook['state']['ids'] ?? []);
		if (is_array($ids) === false) {
			$ids = [];
		}

		$ids = array_filter($ids, static fn (mixed $id): bool => is_scalar($id) === true && trim((string) $id) !== '');

		return [
			'uuid'           => $uuid,
			'slug'           => ($data['slug'] ?? null),
			'name'           => ($data['name'] ?? null),
			'type'           => ($data['type'] ?? null),
			'isEnabled'      => (($data['isEnabled'] ?? true) !== false),
			'status'         => ($data['status'] ?? null),
			'lastCall'       => ($data['lastCall'] ?? null),
			'lastSync'       => ($data['lastSync'] ?? null),
			'circuitBreaker' => [
				'state'    => ($data['circuitBreakerState'] ?? null),
				'openedAt' => ($data['circuitBreakerOpenedAt'] ?? null),
			],
			'webhook'        => [
				'configured' => is_array($webhook['registration'] ?? null),
				'registered' => $ids !== [],
				'ids'        => array_map(static fn (mixed $id): string => (string) $id, $ids),
				'flow'       => ($webhook['flow'] ?? null),
			],
		];
	}//end stateOf()

	/**
	 * The source a uuid or slug names.
	 *
	 * @param string $reference The uuid or slug.
	 *
	 * @return ObjectEntity|null
	 */
	private function source(string $reference): ?ObjectEntity {
		if ($reference === '') {
			return null;
		}

		try {
			$source = $this->store->findSource(uuid: $reference);
			if ($source !== null) {
				return $source;
			}
		} catch (Throwable) {
			// Not a uuid: try the slug.
		}

		return $this->store->findSourceBySlug(slug: $reference);
	}//end source()
}//end class
