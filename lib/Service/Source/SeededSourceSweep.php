<?php

/**
 * Integriq SeededSourceSweep.
 *
 * Finds the sources an earlier register import seeded that nobody touched since,
 * and removes them unless it is asked for a dry run.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Source
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Source;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * The engine behind SeededSourceCleanup: reads the sources, the call log and the objects that can name a source, and applies SeededSourceCleanupRule.
 *
 * Any read that fails keeps every source: the clean-up stops before it removes anything.
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */
class SeededSourceSweep {

	/**
	 * Integriq's register.
	 */
	private const REGISTER = 'integriq';

	/**
	 * The schemas whose objects can name a source by id, uuid or slug.
	 *
	 * @var list<string>
	 */
	private const REFERRING_SCHEMAS = ['synchronization', 'flow', 'endpoint', 'mapping'];

	/**
	 * The most objects read per schema.
	 */
	private const LIMIT = 10000;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container The container, to reach OpenRegister when it is installed.
	 * @param SeededSourceSlugs  $seeded    The slugs a fragment once seeded.
	 * @param LoggerInterface    $logger    The logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly SeededSourceSlugs $seeded,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Find the untouched seeded sources and remove them, unless this is a dry run.
	 *
	 * @param bool $apply True to remove the candidates; false only lists them.
	 *
	 * @return array{
	 *     complete: bool,
	 *     candidates: list<array{uuid: string, slug: string, name: string}>,
	 *     kept: list<array{slug: string, reason: string}>,
	 *     removed: int,
	 *     failed: int
	 * }
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	public function run(bool $apply): array {
		try {
			$objects = $this->container->get(OrObjectService::class);
			$report  = $this->judgeAll(objects: $objects);
		} catch (Throwable $exception) {
			$this->logger->warning('[integriq] seeded source clean-up stopped, nothing removed: ' . $exception->getMessage());
			return ['complete' => false, 'candidates' => [], 'kept' => [], 'removed' => 0, 'failed' => 0];
		}

		if ($apply === true) {
			$report = $this->remove(objects: $objects, report: $report);
		}

		return $report;
	}//end run()

	/**
	 * Judge every seeded source: the complete report of candidates and kept sources, nothing removed yet.
	 *
	 * @param OrObjectService $objects OpenRegister's object service.
	 *
	 * @return array<string,mixed> The report.
	 */
	private function judgeAll(OrObjectService $objects): array {
		$report = ['complete' => true, 'candidates' => [], 'kept' => [], 'removed' => 0, 'failed' => 0];
		$slugs  = $this->seeded->slugs();
		$rule   = new SeededSourceCleanupRule(seededSlugs: $slugs, references: $this->references(objects: $objects));
		foreach ($this->seededSources(objects: $objects, slugs: $slugs) as $source) {
			$reason = $rule->keepReason(source: $source, wasCalled: $this->wasCalled(objects: $objects, source: $source));
			[$list, $entry] = $this->entry(source: $source, reason: $reason);
			$report[$list][] = $entry;
		}

		return $report;
	}//end judgeAll()

	/**
	 * Where one source goes in the report: kept with its reason, or a candidate.
	 *
	 * @param array<string,mixed> $source The source.
	 * @param string|null         $reason Why it stays, or null when it may be removed.
	 *
	 * @return array{0: string, 1: array<string,string>} The report list and the entry.
	 */
	private function entry(array $source, ?string $reason): array {
		$slug = (string)($source['slug'] ?? '');
		if ($reason !== null) {
			return ['kept', ['slug' => $slug, 'reason' => $reason]];
		}

		return ['candidates', ['uuid' => $this->uuid(source: $source), 'slug' => $slug, 'name' => (string)($source['name'] ?? '')]];
	}//end entry()

	/**
	 * Delete every candidate, logging each removal and each failure.
	 *
	 * @param OrObjectService     $objects OpenRegister's object service.
	 * @param array<string,mixed> $report  The report with its candidates.
	 *
	 * @return array<string,mixed> The report with the removed and failed counts.
	 */
	private function remove(OrObjectService $objects, array $report): array {
		foreach ($report['candidates'] as $candidate) {
			if ($this->removeOne(objects: $objects, candidate: $candidate) === true) {
				$report['removed']++;
				continue;
			}

			$report['failed']++;
		}

		return $report;
	}//end remove()

	/**
	 * Delete one candidate and log the outcome.
	 *
	 * @param OrObjectService                                 $objects   OpenRegister's object service.
	 * @param array{uuid: string, slug: string, name: string} $candidate The candidate.
	 *
	 * @return bool True when it was removed.
	 */
	private function removeOne(OrObjectService $objects, array $candidate): bool {
		$target = new ObjectFindTarget(register: self::REGISTER, schema: 'source');
		try {
			$objects->deleteObject(deletion: new ObjectDeletion(uuid: $candidate['uuid'], target: $target), _rbac: false, _multitenancy: false);
		} catch (Throwable $exception) {
			$this->logger->warning('[integriq] could not remove seeded source ' . $candidate['slug'] . ': ' . $exception->getMessage());
			return false;
		}

		$this->logger->info('[integriq] removed untouched seeded source ' . $candidate['slug'] . ' (' . $candidate['uuid'] . ')');
		return true;
	}//end removeOne()

	/**
	 * The sources whose slug a fragment once seeded.
	 *
	 * @param OrObjectService $objects OpenRegister's object service.
	 * @param list<string>    $slugs   The seeded slugs.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function seededSources(OrObjectService $objects, array $slugs): array {
		$seeded = [];
		foreach ($this->listAll(objects: $objects, query: ['schema' => 'source']) as $source) {
			if (in_array(needle: ($source['slug'] ?? null), haystack: $slugs, strict: true) === true) {
				$seeded[] = $source;
			}
		}

		return $seeded;
	}//end seededSources()

	/**
	 * Every string value of every synchronization, flow, endpoint and mapping.
	 *
	 * Wider than the fields that name a source on purpose: a value that only looks like a reference keeps a source.
	 *
	 * @param OrObjectService $objects OpenRegister's object service.
	 *
	 * @return list<string>
	 */
	private function references(OrObjectService $objects): array {
		$values = [];
		foreach (self::REFERRING_SCHEMAS as $schema) {
			foreach ($this->listAll(objects: $objects, query: ['schema' => $schema]) as $object) {
				$values = self::scalars(object: $object, values: $values);
			}
		}

		return array_map(callback: 'strval', array: array_keys($values));
	}//end references()

	/**
	 * Add every scalar value of an object, at any depth, as a key of the set.
	 *
	 * @param array<string,mixed> $object The object.
	 * @param array<string,true>  $values The set so far.
	 *
	 * @return array<string,true> The set.
	 */
	private static function scalars(array $object, array $values): array {
		array_walk_recursive(
			$object,
			static function ($value) use (&$values): void {
				if (is_scalar($value) === true) {
					$values[(string)$value] = true;
				}
			}
		);

		return $values;
	}//end scalars()

	/**
	 * Whether the call log holds at least one call to the source; a lookup that fails counts as called.
	 *
	 * @param OrObjectService     $objects OpenRegister's object service.
	 * @param array<string,mixed> $source  The source.
	 *
	 * @return bool
	 */
	private function wasCalled(OrObjectService $objects, array $source): bool {
		$ids = array_unique(array_filter([(string)($source['id'] ?? ''), $this->uuid(source: $source)]));
		foreach ($ids as $id) {
			foreach (['sourceId', 'source'] as $field) {
				try {
					if ($this->listAll(objects: $objects, query: ['schema' => 'call_log', 'filters' => [$field => $id], 'limit' => 1]) !== []) {
						return true;
					}
				} catch (Throwable) {
					return true;
				}
			}
		}

		return false;
	}//end wasCalled()

	/**
	 * The objects of one schema in integriq's register, as arrays.
	 *
	 * @param OrObjectService                                                $objects OpenRegister's object service.
	 * @param array{schema: string, filters?: array<string,string>, limit?: int} $query   The schema slug, property filters and the most to read.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function listAll(OrObjectService $objects, array $query): array {
		$filters = array_merge(['register' => self::REGISTER, 'schema' => $query['schema']], ($query['filters'] ?? []));
		$config  = ['filters' => $filters, 'limit' => ($query['limit'] ?? self::LIMIT)];
		$found   = $objects->findAll(config: $config, _rbac: false, _multitenancy: false);
		if (is_array($found['results'] ?? null) === true) {
			$found = $found['results'];
		}

		if (isset($query['limit']) === false && count($found) >= self::LIMIT) {
			throw new RuntimeException('more than ' . self::LIMIT . ' ' . $query['schema'] . ' objects; the read is incomplete');
		}

		return self::rows(found: $found);
	}//end listAll()

	/**
	 * The found objects as arrays; anything else is dropped.
	 *
	 * @param array<int|string,mixed> $found What findAll answered.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function rows(array $found): array {
		$rows = [];
		foreach ($found as $object) {
			if ($object instanceof ObjectEntity) {
				$object = $object->jsonSerialize();
			}

			if (is_array($object) === true) {
				$rows[] = $object;
			}
		}

		return $rows;
	}//end rows()

	/**
	 * The source's uuid, from its own field or its `@self` block.
	 *
	 * @param array<string,mixed> $source The source.
	 *
	 * @return string
	 */
	private function uuid(array $source): string {
		return (string)($source['uuid'] ?? ($source['@self']['id'] ?? ($source['id'] ?? '')));
	}//end uuid()
}//end class
