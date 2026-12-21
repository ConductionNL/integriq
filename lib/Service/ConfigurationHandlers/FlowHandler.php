<?php

/**
 * Flow configuration handler.
 *
 * Exports the OpenRegister flows that drive a configuration's synchronizations,
 * and imports them again, so a configuration export is complete.
 *
 * @category Service
 * @package  OCA\Integriq\Service\ConfigurationHandlers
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

namespace OCA\Integriq\Service\ConfigurationHandlers;

use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * A flow belongs to a configuration when one of its nodes names one of the
 * configuration's sources, mappings, rules, endpoints or synchronizations in
 * its config (keys such as `synchronization`, `source`, `mapping`). Those
 * references are written as slugs on export and resolved to the importing
 * instance's ids on import, like every other component.
 *
 * Only the definition travels: name, description, app, trigger, schedule,
 * nodes, edges and limits. Owner, organisation, sharing, run state and uuid
 * stay on the instance. A flow is matched on import by app and name. A new
 * flow is created disabled, so an import never starts a timer or a webhook;
 * an existing flow keeps its enabled state.
 *
 * The flows are read and written through OpenRegister's flow service, as the
 * acting user, so its ownership and lifecycle rules apply.
 *
 * @spec openspec/changes/source-sync-generics/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-flows-req-cei-flows
 */
class FlowHandler {

	public const FLOW_SERVICE_CLASS = 'OCA\\OpenRegister\\Service\\Flow\\FlowService';

	/**
	 * The node config keys that reference a configuration entity, and the entity type each names.
	 *
	 * @var array<string, string>
	 */
	public const REFERENCE_KEYS = [
		'synchronization' => 'synchronization',
		'synchronizationId' => 'synchronization',
		'source' => 'source',
		'sourceId' => 'source',
		'mapping' => 'mapping',
		'mappingId' => 'mapping',
		'rule' => 'rule',
		'endpoint' => 'endpoint',
	];

	/**
	 * The flow fields an export carries.
	 *
	 * @var list<string>
	 */
	private const DEFINITION_FIELDS = [
		'name',
		'description',
		'app',
		'applicationSlug',
		'enabled',
		'trigger',
		'triggerRegister',
		'triggerSchema',
		'cron',
		'executionMode',
		'notes',
		'nodes',
		'edges',
		'limits',
		'retentionDays',
		'auditEnabled',
	];

	private const PAGE_SIZE = 100;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's flow service when OpenRegister is installed.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The definitions of the flows that reference the configuration's entities, keyed by slug.
	 *
	 * @param array<string, array<string, string>> $idToSlug Per entity type, the configuration's ids mapped to their slugs.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function export(array $idToSlug): array {
		$flows = $this->flowService();
		if ($flows === null) {
			return [];
		}

		$exported = [];
		foreach ($this->allFlows(flows: $flows) as $flow) {
			if ($this->belongsTo(flow: $flow, idToSlug: $idToSlug) === false) {
				continue;
			}

			$definition = array_intersect_key($flow, array_flip(self::DEFINITION_FIELDS));
			$definition['nodes'] = $this->translateNodes(nodes: (array)($flow['nodes'] ?? []), lookup: $idToSlug);
			$definition['slug'] = $this->slugFor(name: (string)($flow['name'] ?? ''), uuid: (string)($flow['uuid'] ?? ''));
			$exported[$definition['slug']] = $definition;
		}

		ksort($exported, SORT_STRING);

		return $exported;
	}//end export()

	/**
	 * Create or update the flows of an imported configuration.
	 *
	 * @param array<string, array<string, mixed>>  $definitions The flow definitions, keyed by slug.
	 * @param array<string, array<string, string>> $slugToId    Per entity type, slugs mapped to this instance's ids.
	 *
	 * @return array<string, string> The stored flow uuid per slug.
	 *
	 * @throws InvalidArgumentException When OpenRegister's flow engine is missing or a flow is refused.
	 */
	public function import(array $definitions, array $slugToId): array {
		if ($definitions === []) {
			return [];
		}

		$flows = $this->flowService();
		if ($flows === null) {
			throw new InvalidArgumentException('The configuration carries flows, but OpenRegister\'s flow engine is not available.');
		}

		$existing = [];
		foreach ($this->allFlows(flows: $flows) as $flow) {
			$existing[$this->matchKey(flow: $flow)] = (string)($flow['uuid'] ?? '');
		}

		$imported = [];
		foreach ($definitions as $slug => $definition) {
			if (is_array($definition) === false) {
				continue;
			}

			$data = array_intersect_key($definition, array_flip(self::DEFINITION_FIELDS));
			$data['nodes'] = $this->translateNodes(nodes: (array)($data['nodes'] ?? []), lookup: $slugToId);
			$uuid = ($existing[$this->matchKey(flow: $data)] ?? null);
			unset($data['enabled']);
			if ($uuid === null) {
				$data['enabled'] = false;
			}

			try {
				$stored = $flows->save($data, $uuid);
			} catch (Throwable $exception) {
				throw new InvalidArgumentException(
					sprintf('Flow "%s" could not be imported: %s', (string)$slug, $exception->getMessage()),
					0,
					$exception
				);
			}

			$imported[(string)$slug] = (string)($this->serialised(flow: $stored)['uuid'] ?? '');
		}//end foreach

		return $imported;
	}//end import()

	/**
	 * Whether a node of the flow references one of the configuration's entities.
	 *
	 * @param array<string, mixed>                 $flow     The flow.
	 * @param array<string, array<string, string>> $idToSlug Per entity type, ids mapped to slugs.
	 *
	 * @return bool
	 */
	public function belongsTo(array $flow, array $idToSlug): bool {
		foreach ((array)($flow['nodes'] ?? []) as $node) {
			$config = (array)(((array)$node)['config'] ?? []);
			foreach (self::REFERENCE_KEYS as $key => $type) {
				$reference = ($config[$key] ?? null);
				if (is_scalar($reference) === false || (string)$reference === '') {
					continue;
				}

				$known = ($idToSlug[$type] ?? []);
				if (isset($known[(string)$reference]) === true || in_array((string)$reference, $known, true) === true) {
					return true;
				}
			}
		}

		return false;
	}//end belongsTo()

	/**
	 * The nodes with each entity reference looked up: id to slug on export, slug to id on import.
	 *
	 * A reference the lookup does not know is kept as it is.
	 *
	 * @param array<int, mixed>                    $nodes  The flow's nodes.
	 * @param array<string, array<string, string>> $lookup Per entity type, the translation.
	 *
	 * @return array<int, mixed>
	 */
	public function translateNodes(array $nodes, array $lookup): array {
		foreach ($nodes as $position => $node) {
			if (is_array($node) === false || is_array($node['config'] ?? null) === false) {
				continue;
			}

			foreach (self::REFERENCE_KEYS as $key => $type) {
				$reference = ($node['config'][$key] ?? null);
				if (is_scalar($reference) === true && isset($lookup[$type][(string)$reference]) === true) {
					$node['config'][$key] = $lookup[$type][(string)$reference];
				}
			}

			$nodes[$position] = $node;
		}

		return $nodes;
	}//end translateNodes()

	/**
	 * Every flow the acting user can see, serialised.
	 *
	 * @param object $flows OpenRegister's flow service.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function allFlows(object $flows): array {
		$all = [];
		$offset = 0;
		do {
			$page = (array)$flows->findAll(null, null, null, self::PAGE_SIZE, $offset);
			foreach ($page as $flow) {
				$all[] = $this->serialised(flow: $flow);
			}

			$offset += self::PAGE_SIZE;
			$full = (count($page) === self::PAGE_SIZE);
		} while ($full === true);

		return $all;
	}//end allFlows()

	/**
	 * A flow as an array.
	 *
	 * @param mixed $flow A flow entity or array.
	 *
	 * @return array<string, mixed>
	 */
	private function serialised(mixed $flow): array {
		if (is_object($flow) === true && method_exists($flow, 'jsonSerialize') === true) {
			return (array)$flow->jsonSerialize();
		}

		return (array)$flow;
	}//end serialised()

	/**
	 * What identifies a flow across instances: its app and its name.
	 *
	 * @param array<string, mixed> $flow The flow.
	 *
	 * @return string
	 */
	private function matchKey(array $flow): string {
		return strtolower(trim((string)($flow['app'] ?? ''))) . '|' . strtolower(trim((string)($flow['name'] ?? '')));
	}//end matchKey()

	/**
	 * A file-safe slug from the flow's name, or from its uuid when it has none.
	 *
	 * @param string $name The flow name.
	 * @param string $uuid The flow uuid.
	 *
	 * @return string
	 */
	private function slugFor(string $name, string $uuid): string {
		$slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
		if ($slug === '') {
			return $uuid;
		}

		return $slug;
	}//end slugFor()

	/**
	 * OpenRegister's flow service, or null when OpenRegister is not installed.
	 *
	 * @return object|null
	 */
	private function flowService(): ?object {
		try {
			$service = $this->container->get(self::FLOW_SERVICE_CLASS);
		} catch (Throwable) {
			return null;
		}

		if (is_object($service) === false) {
			return null;
		}

		return $service;
	}//end flowService()
}//end class
