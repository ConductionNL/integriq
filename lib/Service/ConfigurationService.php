<?php

/**
 * Integriq configuration service.
 *
 * Service class for managing configurations and their associated entities.
 * Coordinates import/export of openconnector-scoped configuration objects
 * (endpoints, synchronizations, mappings, jobs, sources, rules) via the
 * matching ConfigurationHandlers and bidirectional id/slug maps.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service;

use OCA\Integriq\Service\Call\ReadOnlyImportGuard;
use OCA\Integriq\Service\Call\SourceGuardSchema;
use OCA\Integriq\Service\ConfigurationHandlers\ConfigurationHandlerInterface;
use OCA\Integriq\Service\ConfigurationHandlers\EndpointHandler;
use OCA\Integriq\Service\ConfigurationHandlers\JobHandler;
use OCA\Integriq\Service\ConfigurationHandlers\FlowHandler;
use OCA\Integriq\Service\ConfigurationHandlers\MappingHandler;
use OCA\Integriq\Service\ConfigurationHandlers\RuleHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SourceHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SynchronizationHandler;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaListing\SchemaPage;
use OCA\OpenRegister\Db\SchemaListing\SchemaSearchConditions;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\ListQuery;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;

/**
 * Service class for managing configurations and their associated entities.
 *
 * @spec openspec/specs/configuration-export-import/spec.md
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.NPathComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 * @SuppressWarnings(PHPMD.LongVariable)
 * @SuppressWarnings(PHPMD.MissingImport)
 * @SuppressWarnings(PHPMD.TooManyMethods)
 */
class ConfigurationService implements ConfigurationServiceInterface {

	/**
	 * The components of a configuration export and the schema each is read from, in export order.
	 *
	 * @var array<string, string>
	 */
	private const CONFIGURATION_COMPONENTS = [
		'sources' => 'source',
		'endpoints' => 'endpoint',
		'mappings' => 'mapping',
		'rules' => 'rule',
		'jobs' => 'job',
		'synchronizations' => 'synchronization',
	];

	/**
	 * The components of a configuration import and the handler of each, in
	 * dependency order: every component only references components before it.
	 *
	 * @var array<string, string>
	 */
	private const IMPORT_COMPONENTS = [
		'sources' => 'source',
		'mappings' => 'mapping',
		'rules' => 'rule',
		'endpoints' => 'endpoint',
		'synchronizations' => 'synchronization',
		'jobs' => 'job',
	];

	/**
	 * How an exported entity's component is recognised, first match wins: the
	 * keys it must have set, and either the component or the field that holds it.
	 *
	 * @var list<array{keys: list<string>, component?: string, field?: string}>
	 */
	private const ENTITY_COMPONENT_RULES = [
		['keys' => ['type', 'authorizationHeader'], 'field' => 'type'],
		['keys' => ['targetType'], 'field' => 'targetType'],
		['keys' => ['mapping'], 'component' => 'mapping'],
		['keys' => ['type', 'configuration'], 'field' => 'type'],
		['keys' => ['jobClass'], 'component' => 'job'],
	];

	/**
	 * The job arguments that reference another entity, and that entity's kind.
	 *
	 * @var array<string, string>
	 */
	private const JOB_ARGUMENT_REFERENCES = [
		'synchronizationId' => 'synchronization',
		'endpointId' => 'endpoint',
		'sourceId' => 'source',
	];

	/**
	 * Register mapper used to enumerate registers during export/import.
	 *
	 * @var RegisterMapper
	 */
	private RegisterMapper $registerMapper;

	/**
	 * Schema mapper used to enumerate schemas during export/import.
	 *
	 * @var SchemaMapper
	 */
	private SchemaMapper $schemaMapper;

	/**
	 * Per-entity-type configuration handlers keyed by schema slug.
	 *
	 * @var array<string,ConfigurationHandlerInterface>
	 */
	private array $handlers = [];

	/**
	 * Global mapping structure for entity ID and slug relationships.
	 * This structure is used during export/import operations to maintain consistent
	 * references between entities.
	 *
	 * Structure:
	 * [
	 *     'endpoint' => [
	 *         'idToSlug' => ['id1' => 'slug1', 'id2' => 'slug2', ...],
	 *         'slugToId' => ['slug1' => 'id1', 'slug2' => 'id2', ...]
	 *     ],
	 *     'synchronization' => [
	 *         'idToSlug' => ['id1' => 'slug1', 'id2' => 'slug2', ...],
	 *         'slugToId' => ['slug1' => 'id1', 'slug2' => 'id2', ...]
	 *     ],
	 *     'mapping' => [...],
	 *     'rule' => [...],
	 *     'source' => [...],
	 *     'register' => [...],
	 *     'schema' => [...],
	 *     'job' => [...]
	 * ]
	 *
	 * Purpose:
	 * - During export: Used to replace entity IDs with their corresponding slugs
	 * - During import: Used to replace entity slugs with their corresponding IDs
	 * - Maintains bidirectional mapping for efficient lookups
	 * - Ensures consistent references between related entities
	 *
	 * Usage:
	 * - Access ID to slug: $this->mappings['entityType']['idToSlug'][$id]
	 * - Access slug to ID: $this->mappings['entityType']['slugToId'][$slug]
	 *
	 * @var array<string,array{idToSlug:array<string,string>,slugToId:array<string,string>}>
	 */
	private array $mappings = [];

	/**
	 * ConfigurationService constructor.
	 *
	 * @param OrObjectService $orObjectService The OR object service.
	 * @param RegisterMapper $registerMapper The register mapper used to enumerate registers.
	 * @param SchemaMapper $schemaMapper The schema mapper used to enumerate schemas.
	 * @param EndpointHandler $endpointHandler Handler for endpoint configurations.
	 * @param SynchronizationHandler $synchronizationHandler Handler for synchronization configurations.
	 * @param MappingHandler $mappingHandler Handler for mapping configurations.
	 * @param JobHandler $jobHandler Handler for job configurations.
	 * @param SourceHandler $sourceHandler Handler for source configurations.
	 * @param RuleHandler $ruleHandler Handler for rule configurations.
	 * @param FlowHandler|null $flowHandler Handler for the OpenRegister flows of a configuration; no flows without it.
	 * @param SourceGuardSchema|null $sourceGuardSchema Whether the stored source schema holds the read-only switch;
	 *                                                  without it a read-only source is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-flows-req-cei-flows
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		RegisterMapper $registerMapper,
		SchemaMapper $schemaMapper,
		EndpointHandler $endpointHandler,
		SynchronizationHandler $synchronizationHandler,
		MappingHandler $mappingHandler,
		JobHandler $jobHandler,
		SourceHandler $sourceHandler,
		RuleHandler $ruleHandler,
		private readonly ?FlowHandler $flowHandler = null,
		private readonly ?SourceGuardSchema $sourceGuardSchema = null,
	) {
		$this->registerMapper = $registerMapper;
		$this->schemaMapper = $schemaMapper;

		// Register handlers.
		$this->handlers['endpoint'] = $endpointHandler;
		$this->handlers['synchronization'] = $synchronizationHandler;
		$this->handlers['mapping'] = $mappingHandler;
		$this->handlers['job'] = $jobHandler;
		$this->handlers['source'] = $sourceHandler;
		$this->handlers['rule'] = $ruleHandler;
	}//end __construct()

	/**
	 * Build slug/id maps for a given openconnector schema using OR findAll.
	 *
	 * @param string $schema The schema slug (e.g. 'source', 'endpoint', ...).
	 *
	 * @return array{idToSlug: array<string,string>, slugToId: array<string,string>}
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function buildSchemaSlugMaps(string $schema): array {
		$result = $this->orObjectService->findAll(
			config: ['filters' => ['register' => 'integriq', 'schema' => $schema]]
		);
		$items = $result['results'] ?? $result;
		$idToSlug = [];
		$slugToId = [];
		foreach ($items as $item) {
			if ($item instanceof ObjectEntity === false) {
				continue;
			}

			$uuid  = (string)$item->getUuid();
			$slugs = $this->slugsOf(item: $item);
			if ($uuid === '') {
				continue;
			}

			$idToSlug[$uuid] = $slugs[0];
			foreach ($slugs as $slug) {
				$slugToId[$slug] = $uuid;
			}
		}

		return ['idToSlug' => $idToSlug, 'slugToId' => $slugToId];
	}//end buildSchemaSlugMaps()

	/**
	 * The slugs an existing object answers to: its data `slug`, then its `@self.slug`, else its uuid.
	 *
	 * A seeded object may carry only `@self.slug`; matching on both keeps an import from
	 * creating a second copy of it.
	 *
	 * @param ObjectEntity $item The existing object.
	 *
	 * @return non-empty-list<string> The slugs, data slug first.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function slugsOf(ObjectEntity $item): array {
		$candidates = [(string)($item->getObject()['slug'] ?? ''), (string)$item->getSlug()];
		$slugs      = array_values(array_unique(array_filter($candidates, static fn (string $slug): bool => $slug !== '')));
		if ($slugs === []) {
			return [(string)$item->getUuid()];
		}

		return $slugs;
	}//end slugsOf()

	/**
	 * Reset all mapping variables to their initial state and build new mappings.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function resetMappings(): void {
		// Reset mappings.
		$this->mappings = [
			'endpoint' => ['idToSlug' => [], 'slugToId' => []],
			'synchronization' => ['idToSlug' => [], 'slugToId' => []],
			'mapping' => ['idToSlug' => [], 'slugToId' => []],
			'rule' => ['idToSlug' => [], 'slugToId' => []],
			'source' => ['idToSlug' => [], 'slugToId' => []],
			'register' => ['idToSlug' => [], 'slugToId' => []],
			'schema' => ['idToSlug' => [], 'slugToId' => []],
			'job' => ['idToSlug' => [], 'slugToId' => []],
		];

		// Build all openconnector schema maps via OR.
		foreach (['endpoint', 'synchronization', 'mapping', 'rule', 'source', 'job'] as $schema) {
			$this->mappings[$schema] = $this->buildSchemaSlugMaps(schema: $schema);
		}

		// Build register and schema maps from OR's mappers.
		$this->mappings['register'] = self::idSlugMaps(entities: $this->registerMapper->findAll());
		$every = new SchemaPage(query: new ListQuery(limit: ListQuery::UNBOUNDED), multitenancy: true);
		$this->mappings['schema'] = self::idSlugMaps(
			entities: $this->schemaMapper->listSchemas(search: new SchemaSearchConditions(), page: $every)
		);
	}//end resetMappings()

	/**
	 * The id-to-slug and slug-to-id maps of OpenRegister entities (registers or schemas).
	 *
	 * @param iterable<object> $entities The entities, each with getId() and getSlug().
	 *
	 * @return array{idToSlug: array<string, mixed>, slugToId: array<string, string>}
	 */
	private static function idSlugMaps(iterable $entities): array {
		$maps = ['idToSlug' => [], 'slugToId' => []];
		foreach ($entities as $entity) {
			$id   = (string)$entity->getId();
			$slug = $entity->getSlug();
			$maps['idToSlug'][$id]   = $slug;
			$maps['slugToId'][$slug] = $id;
		}

		return $maps;
	}//end idSlugMaps()

	/**
	 * Fetch all ObjectEntity items for a given openconnector schema with optional extra filters.
	 *
	 * @param string $schema The schema slug.
	 * @param array $filters Extra filters to merge in.
	 *
	 * @return ObjectEntity[]
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function fetchBySchema(string $schema, array $filters = []): array {
		$result = $this->orObjectService->findAll(
			config: [
				'filters' => array_merge(['register' => 'integriq', 'schema' => $schema], $filters),
			]
		);
		$items = ($result['results'] ?? $result);
		return array_filter(
			$items,
			static function ($item) {
				return $item instanceof ObjectEntity;
			}
		);
	}//end fetchBySchema()

	/**
	 * Get all entities associated with a specific configuration ID, indexed by their slug.
	 *
	 * @param string $configurationId The ID of the configuration to get entities for.
	 *
	 * @return array<string,array> Array containing all entities grouped by type and indexed by slug.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	public function getEntitiesByConfiguration(string $configurationId): array {
		// Helper function to index ObjectEntities by slug.
		$indexBySlug = function (array $entities): array {
			$indexedEntities = [];
			foreach ($entities as $entity) {
				if ($entity instanceof ObjectEntity === false) {
					continue;
				}

				$data = $entity->getObject();
				$slug = ($data['slug'] ?? $entity->getUuid());
				if ($slug !== '' && $slug !== null) {
					$indexedEntities[$slug] = $data;
				}
			}

			return $indexedEntities;
		};

		// Filter entities whose 'configurations' array contains the given configurationId.
		$filterByConfiguration = function (array $entities) use ($configurationId): array {
			return array_filter(
				$entities,
				function ($entity) use ($configurationId) {
					if ($entity instanceof ObjectEntity === false) {
						return false;
					}

					$data = $entity->getObject();
					$configurations = ($data['configurations'] ?? []);
					return in_array($configurationId, (array)$configurations, true);
				}
			);
		};

		return [
			'sources' => $indexBySlug($filterByConfiguration($this->fetchBySchema(schema: 'source'))),
			'endpoints' => $indexBySlug($filterByConfiguration($this->fetchBySchema(schema: 'endpoint'))),
			'mappings' => $indexBySlug($filterByConfiguration($this->fetchBySchema(schema: 'mapping'))),
			'rules' => $indexBySlug($filterByConfiguration($this->fetchBySchema(schema: 'rule'))),
			'jobs' => $indexBySlug($filterByConfiguration($this->fetchBySchema(schema: 'job'))),
			'synchronizations' => $indexBySlug($filterByConfiguration($this->fetchBySchema(schema: 'synchronization'))),
		];
	}//end getEntitiesByConfiguration()

	/**
	 * Find entities of the given schema whose 'configurations' array contains configurationId.
	 *
	 * @param string $schema Schema slug.
	 * @param string $configurationId Configuration ID to search for.
	 *
	 * @return ObjectEntity[]
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function findByConfiguration(string $schema, string $configurationId): array {
		$all = $this->fetchBySchema(schema: $schema);
		return array_values(
			array_filter(
				$all,
				function ($entity) use ($configurationId) {
					$data = $entity->getObject();
					$configurations = ($data['configurations'] ?? []);
					return in_array($configurationId, (array)$configurations, true);
				}
			)
		);
	}//end findByConfiguration()

	/**
	 * Export all entities associated with a specific configuration ID to JSON.
	 *
	 * Entities are organized by components following OAS structure.
	 *
	 * @param string $configurationId The ID of the configuration to export.
	 *
	 * @return array<string,array> JSON-serializable array containing all entities.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	public function exportConfiguration(string $configurationId): array {
		$this->resetMappings();

		$entities = [];
		foreach (self::CONFIGURATION_COMPONENTS as $component => $schema) {
			$entities[$component] = $this->findByConfiguration(schema: $schema, configurationId: $configurationId);
		}

		$ids = $this->collectConfigurationSideIds(entities: $entities);
		$this->buildRegisterAndSchemaMappings(
			registerIds: array_filter(array_unique($ids['register'])),
			schemaIds: array_filter(array_unique($ids['schema']))
		);

		$exported = [];
		foreach ($entities as $component => $list) {
			$exported[$component] = $this->exportBySlug(entities: $list, export: $this->componentExporter(component: $component));
		}

		$components = [];
		foreach ($exported as $component => $list) {
			$components[$component] = $this->organizeEntitiesByComponent(entities: $list);
		}

		$flows = ($this->flowHandler?->export(configurationId: $configurationId, idToSlug: $this->configurationIdToSlug(entities: $entities)) ?? []);
		if ($flows !== []) {
			$components['flows'] = $flows;
		}

		return ['components' => $components];
	}//end exportConfiguration()

	/**
	 * Per entity type, the configuration's entity ids (uuid and id) mapped to their slugs.
	 *
	 * @param array<string, array> $entities The configuration's entities by component.
	 *
	 * @return array<string, array<string, string>>
	 *
	 * @spec openspec/changes/source-sync-generics/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-flows-req-cei-flows
	 */
	private function configurationIdToSlug(array $entities): array {
		$idToSlug = [];
		foreach (self::CONFIGURATION_COMPONENTS as $component => $type) {
			$idToSlug[$type] = [];
			foreach (($entities[$component] ?? []) as $entity) {
				if ($entity instanceof ObjectEntity === false) {
					continue;
				}

				$uuid = (string)$entity->getUuid();
				$slug = (string)($entity->getObject()['slug'] ?? $uuid);
				foreach ([$uuid, (string)$entity->getId()] as $identifier) {
					if ($identifier !== '' && $slug !== '') {
						$idToSlug[$type][$identifier] = $slug;
					}
				}
			}
		}

		return $idToSlug;
	}//end configurationIdToSlug()

	/**
	 * Collect the registers and schemas the endpoints and synchronizations of a
	 * configuration point at.
	 *
	 * @param array<string, array> $entities The configuration's entities by component.
	 *
	 * @return array The ids by kind: `register`, `schema` and `source`.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function collectConfigurationSideIds(array $entities): array {
		$ids = ['register' => [], 'schema' => [], 'source' => []];
		foreach ($entities['endpoints'] as $endpoint) {
			$data = $endpoint->getObject();
			$ids = $this->collectSideExportIds(ids: $ids, side: ['type' => ($data['targetType'] ?? ''), 'id' => ($data['targetId'] ?? '')]);
		}

		foreach ($entities['synchronizations'] as $synchronization) {
			$data = $synchronization->getObject();
			$ids = $this->collectSideExportIds(ids: $ids, side: ['type' => ($data['sourceType'] ?? ''), 'id' => ($data['sourceId'] ?? '')]);
			$ids = $this->collectSideExportIds(ids: $ids, side: ['type' => ($data['targetType'] ?? ''), 'id' => ($data['targetId'] ?? '')]);
		}

		return $ids;
	}//end collectConfigurationSideIds()

	/**
	 * The exporter of one component of a configuration export.
	 *
	 * @param string $component The component: a key of CONFIGURATION_COMPONENTS.
	 *
	 * @return callable Exports one entity of that component.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function componentExporter(string $component): callable {
		$exporters = [
			'sources' => fn (mixed $source): array => $this->exportSource(source: $source),
			'endpoints' => fn (mixed $endpoint): array => $this->exportEndpoint(endpoint: $endpoint),
			'mappings' => fn (mixed $mapping): array => $this->exportMapping(mapping: $mapping),
			'rules' => fn (mixed $rule): array => $this->exportRule(rule: $rule),
			'jobs' => fn (mixed $job): array => $this->exportJob(job: $job),
			'synchronizations' => fn (mixed $synchronization): array => $this->exportSynchronization(synchronization: $synchronization),
		];

		return $exporters[$component];
	}//end componentExporter()

	/**
	 * Organize entities by their component type.
	 *
	 * @param array $entities Array of entities to organize.
	 *
	 * @return array Organized entities by component.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function organizeEntitiesByComponent(array $entities): array {
		$organized = [];
		foreach ($entities as $entity) {
			$component = $this->getEntityComponent(entity: $entity);
			if (isset($organized[$component]) === false) {
				$organized[$component] = [];
			}

			$organized[$component][] = $entity;
		}

		return $organized;
	}//end organizeEntitiesByComponent()

	/**
	 * Get the component type for an entity array (exported data).
	 *
	 * @param mixed $entity The exported entity array.
	 *
	 * @return string The component type.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function getEntityComponent($entity): string {
		if (is_array($entity) === false) {
			return 'default';
		}

		return ($this->componentByKeys(entity: $entity) ?? $this->syncComponent(entity: $entity));
	}//end getEntityComponent()

	/**
	 * The component of the first ENTITY_COMPONENT_RULES rule whose keys are all set on the entity.
	 *
	 * @param array $entity The exported entity array.
	 *
	 * @return string|null The component, or null when no rule matches.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function componentByKeys(array $entity): ?string {
		foreach (self::ENTITY_COMPONENT_RULES as $rule) {
			if ($this->hasKeysSet(entity: $entity, keys: $rule['keys']) === true) {
				return ($rule['component'] ?? $entity[$rule['field']]);
			}
		}

		return null;
	}//end componentByKeys()

	/**
	 * Whether every one of the keys is set (and not null) on the entity.
	 *
	 * @param array $entity The exported entity array.
	 * @param list<string> $keys The keys.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function hasKeysSet(array $entity, array $keys): bool {
		foreach ($keys as $key) {
			if (isset($entity[$key]) === false) {
				return false;
			}
		}

		return true;
	}//end hasKeysSet()

	/**
	 * 'sync' for an entity with a sourceType or targetType key, even a null one; 'default' otherwise.
	 *
	 * @param array $entity The exported entity array.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function syncComponent(array $entity): string {
		if (array_key_exists('sourceType', $entity) === true || array_key_exists('targetType', $entity) === true) {
			return 'sync';
		}

		return 'default';
	}//end syncComponent()

	/**
	 * Export a source to OpenAPI format.
	 *
	 * @param ObjectEntity $source The source to export.
	 *
	 * @return array The OpenAPI source specification.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportSource(ObjectEntity $source): array {
		return $this->handlers['source']->export($source, $this->mappings);
	}//end exportSource()

	/**
	 * Export an endpoint to OpenAPI format.
	 *
	 * @param ObjectEntity $endpoint The endpoint to export.
	 *
	 * @return array The OpenAPI endpoint specification.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportEndpoint(ObjectEntity $endpoint): array {
		return $this->handlers['endpoint']->export($endpoint, $this->mappings);
	}//end exportEndpoint()

	/**
	 * Export a mapping to OpenAPI format.
	 *
	 * @param ObjectEntity $mapping The mapping to export.
	 * @param array $mappingIds Additional mapping IDs collected during export.
	 *
	 * @return array The OpenAPI mapping specification.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportMapping(ObjectEntity $mapping, array &$mappingIds = []): array {
		return $this->handlers['mapping']->export($mapping, $this->mappings, $mappingIds);
	}//end exportMapping()

	/**
	 * Export a rule to OpenAPI format.
	 *
	 * @param ObjectEntity $rule The rule to export.
	 * @param array $mappingIds Additional mapping IDs collected during export.
	 *
	 * @return array The OpenAPI rule specification.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportRule(ObjectEntity $rule, array &$mappingIds = []): array {
		return $this->handlers['rule']->export($rule, $this->mappings, $mappingIds);
	}//end exportRule()

	/**
	 * Export a job to OpenAPI format.
	 *
	 * @param ObjectEntity $job The job to export.
	 *
	 * @return array The OpenAPI job specification.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportJob(ObjectEntity $job): array {
		return $this->handlers['job']->export($job, $this->mappings);
	}//end exportJob()

	/**
	 * Export a synchronization to OpenAPI format.
	 *
	 * @param ObjectEntity $synchronization The synchronization to export.
	 *
	 * @return array The OpenAPI synchronization specification.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportSynchronization(ObjectEntity $synchronization): array {
		return $this->handlers['synchronization']->export($synchronization, $this->mappings);
	}//end exportSynchronization()

	/**
	 * Build mappings for registers and schemas.
	 *
	 * @param array<string> $registerIds Array of register IDs.
	 * @param array<string> $schemaIds Array of schema IDs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function buildRegisterAndSchemaMappings(array $registerIds = [], array $schemaIds = []): void {
		// Get register slugs and build mappings. Resolve each id individually:
		// OpenRegister's mappers bind an `['id' => [ids]]` filter as a single
		// scalar, so passing an array fails with "invalid input syntax for type
		// bigint: Array" and broke the whole register export.
		if (empty($registerIds) === false) {
			foreach ($registerIds as $registerId) {
				try {
					$register = $this->registerMapper->find($registerId);
				} catch (\Throwable $e) {
					continue;
				}

				$id = (string)$register->getId();
				$slug = $register->getSlug();
				$this->mappings['register']['idToSlug'][$id] = $slug;
				$this->mappings['register']['slugToId'][$slug] = $id;
			}
		}

		// Get schema slugs and build mappings (same id-array caveat as above).
		if (empty($schemaIds) === false) {
			foreach ($schemaIds as $schemaId) {
				try {
					$schema = $this->schemaMapper->find($schemaId);
				} catch (\Throwable $e) {
					continue;
				}

				$id = (string)$schema->getId();
				$slug = $schema->getSlug();
				$this->mappings['schema']['idToSlug'][$id] = $slug;
				$this->mappings['schema']['slugToId'][$slug] = $id;
			}
		}
	}//end buildRegisterAndSchemaMappings()

	/**
	 * Find endpoints connected to a given register ID by checking targetType and targetId prefix.
	 *
	 * @param string $registerId The register ID to search for.
	 *
	 * @return ObjectEntity[]
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function getEndpointsByTarget(string $registerId): array {
		$all = $this->fetchBySchema(schema: 'endpoint');
		return array_values(
			array_filter(
				$all,
				function ($entity) use ($registerId) {
					$data = $entity->getObject();
					if (($data['targetType'] ?? '') !== 'register/schema') {
						return false;
					}

					$targetId = ($data['targetId'] ?? '');
					return (str_starts_with($targetId, $registerId . '/') === true || $targetId === $registerId);
				}
			)
		);
	}//end getEndpointsByTarget()

	/**
	 * Find synchronizations connected to a given register ID.
	 *
	 * @param string $registerId The register ID to search for.
	 * @param RegisterExportOptions $options Which sides (sourceId, targetId) to check.
	 *
	 * @return ObjectEntity[]
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function getSynchronizationsByTarget(string $registerId, RegisterExportOptions $options): array {
		return array_values(
			array_filter(
				$this->fetchBySchema(schema: 'synchronization'),
				fn ($entity): bool => $options->linksRegister(data: $entity->getObject(), registerId: $registerId)
			)
		);
	}//end getSynchronizationsByTarget()

	/**
	 * Find jobs whose arguments reference any of the given synchronization, endpoint, or source IDs.
	 *
	 * @param array $ids The UUIDs by kind: `synchronization`, `endpoint` and `source`.
	 *
	 * @return ObjectEntity[]
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function findJobsByArgumentIds(array $ids): array {
		$wanted = [];
		foreach (self::JOB_ARGUMENT_REFERENCES as $argument => $kind) {
			$wanted[$argument] = array_map('strval', $ids[$kind]);
		}

		return array_values(
			array_filter(
				$this->fetchBySchema(schema: 'job'),
				fn (ObjectEntity $job): bool => $this->jobReferencesAny(arguments: $this->jobArguments(job: $job), wanted: $wanted)
			)
		);
	}//end findJobsByArgumentIds()

	/**
	 * A job's arguments, with JSON text decoded; undecodable text and no arguments are an empty array.
	 *
	 * @param ObjectEntity $job The job.
	 *
	 * @return mixed The arguments.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function jobArguments(ObjectEntity $job): mixed {
		$arguments = ($job->getObject()['arguments'] ?? []);
		if (is_string($arguments) === true) {
			return (json_decode($arguments, true) ?? []);
		}

		return $arguments;
	}//end jobArguments()

	/**
	 * Whether a job's arguments reference one of the wanted UUIDs.
	 *
	 * @param mixed $arguments The job's arguments.
	 * @param array<string, list<string>> $wanted The wanted UUIDs by argument name.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function jobReferencesAny(mixed $arguments, array $wanted): bool {
		foreach ($wanted as $argument => $uuids) {
			if (isset($arguments[$argument]) === true && in_array((string)$arguments[$argument], $uuids, true) === true) {
				return true;
			}
		}

		return false;
	}//end jobReferencesAny()

	/**
	 * Find entities of the given schema by their UUIDs.
	 *
	 * @param string $schema The schema slug.
	 * @param string[] $uuids UUIDs to find.
	 *
	 * @return ObjectEntity[]
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function findByUuids(string $schema, array $uuids): array {
		if (empty($uuids) === true) {
			return [];
		}

		$all = $this->fetchBySchema(schema: $schema);
		return array_values(
			array_filter(
				$all,
				function ($entity) use ($uuids) {
					return in_array($entity->getUuid(), $uuids, true);
				}
			)
		);
	}//end findByUuids()

	/**
	 * Export all entities (endpoints and synchronizations) connected to a specific register.
	 *
	 * Entities are organized by their type and indexed by slug.
	 * Also includes related rules, mappings, and sources.
	 *
	 * @param string $registerId The ID of the register to export entities for.
	 * @param bool $includeEndpoints Whether to include endpoints in the export (default: true).
	 * @param bool $includeSynchronizations Whether to include synchronizations in the export (default: true).
	 * @param bool $searchSource Whether to search in source fields for synchronizations (default: true).
	 * @param bool $searchTarget Whether to search in target fields for synchronizations (default: true).
	 *
	 * @return array<string,array> JSON-serializable array containing all connected entities.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	public function exportRegister(
		string $registerId,
		bool $includeEndpoints = true,
		bool $includeSynchronizations = true,
		bool $searchSource = true,
		bool $searchTarget = true,
	): array {
		$options = new RegisterExportOptions(includeEndpoints: $includeEndpoints, includeSynchronizations: $includeSynchronizations);
		$options->searchSource = $searchSource;
		$options->searchTarget = $searchTarget;

		return $this->exportRegisterWith(registerId: $registerId, options: $options);
	}//end exportRegister()

	/**
	 * Export the entities connected to a register, with the options as given.
	 *
	 * @param string $registerId The ID of the register to export entities for.
	 * @param RegisterExportOptions $options What to include and where to look.
	 *
	 * @return array<string,array> JSON-serializable array containing all connected entities.
	 */
	private function exportRegisterWith(string $registerId, RegisterExportOptions $options): array {
		$this->resetMappings();
		$ids = $this->initialExportIds(registerId: $registerId);

		$endpoints = [];
		if ($options->includeEndpoints === true) {
			$endpoints = $this->getEndpointsByTarget(registerId: $registerId);
			$ids = $this->collectEndpointExportIds(endpoints: $endpoints, ids: $ids);
		}

		$synchronizations = [];
		if ($options->includeSynchronizations === true) {
			$synchronizations = $this->getSynchronizationsByTarget(registerId: $registerId, options: $options);
			$ids = $this->collectSynchronizationExportIds(synchronizations: $synchronizations, ids: $ids);
		}

		return $this->exportCollected(collected: ['ids' => $ids, 'endpoints' => $endpoints, 'synchronizations' => $synchronizations]);
	}//end exportRegisterWith()

	/**
	 * The ids a register export starts from: the register itself, nothing else yet.
	 *
	 * @param string $registerId The register ID.
	 *
	 * @return array<string,list<mixed>> The ids by kind.
	 */
	private function initialExportIds(string $registerId): array {
		return [
			'rule' => [],
			'mapping' => [],
			'source' => [],
			'endpoint' => [],
			'synchronization' => [],
			'register' => [$registerId],
			'schema' => [],
		];
	}//end initialExportIds()

	/**
	 * Export what a register export collected, once its register and schema slugs are known.
	 *
	 * @param array $collected The collected `ids` by kind, and the register's `endpoints` and `synchronizations`.
	 *
	 * @return array<string,array> The `components`.
	 */
	private function exportCollected(array $collected): array {
		// Remove duplicates and empty values.
		$collected['ids'] = array_map(static fn (array $list): array => array_filter(array_unique($list)), $collected['ids']);

		// The register and schema slugs must be known before any entity is exported.
		$this->buildRegisterAndSchemaMappings(registerIds: $collected['ids']['register'], schemaIds: $collected['ids']['schema']);

		return ['components' => $this->exportRegisterComponents(collected: $collected)];
	}//end exportCollected()

	/**
	 * Export the entities a register export collected, keyed by slug per component.
	 *
	 * Rules may reference further mappings, so the mappings are exported after them.
	 *
	 * @param array $collected The collected `ids` by kind, and the register's `endpoints` and `synchronizations`.
	 *
	 * @return array The components: mappings, sources, rules, endpoints, synchronizations and jobs.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportRegisterComponents(array $collected): array {
		$ids = $collected['ids'];
		$mappingIds = $ids['mapping'];
		$components = [
			'mappings' => [],
			'sources' => [],
			'rules' => [],
			'endpoints' => [],
			'synchronizations' => [],
			'jobs' => [],
		];
		$components['synchronizations'] = $this->exportBySlug(
			entities: $collected['synchronizations'],
			export: fn (mixed $synchronization): array => $this->exportSynchronization(synchronization: $synchronization)
		);
		$components['endpoints'] = $this->exportBySlug(
			entities: $collected['endpoints'],
			export: fn (mixed $endpoint): array => $this->exportEndpoint(endpoint: $endpoint)
		);
		$components['sources'] = $this->exportBySlug(
			entities: $this->findByUuids(schema: 'source', uuids: array_values($ids['source'])),
			export: fn (mixed $source): array => $this->exportSource(source: $source)
		);
		$components['rules'] = $this->exportBySlug(
			entities: $this->findByUuids(schema: 'rule', uuids: array_values($ids['rule'])),
			export: function (mixed $rule) use (&$mappingIds): array {
				return $this->exportRule(rule: $rule, mappingIds: $mappingIds);
			}
		);
		$components['mappings'] = $this->exportMappingsWithReferences(mappingIds: array_values(array_filter(array_unique($mappingIds))));
		$components['jobs'] = $this->exportRegisterJobs(ids: $ids);

		return $components;
	}//end exportRegisterComponents()

	/**
	 * Collect the ids an export needs from a register's endpoints.
	 *
	 * @param array $endpoints The endpoint objects.
	 * @param array $ids       The ids collected so far, by kind.
	 *
	 * @return array The ids, with the endpoints' own ids, mappings, sources, registers, schemas and rules added.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function collectEndpointExportIds(array $endpoints, array $ids): array {
		foreach ($endpoints as $endpoint) {
			$data = $endpoint->getObject();
			$ids['endpoint'][] = $endpoint->getUuid();

			if (empty($data['inputMapping']) === false) {
				$ids['mapping'][] = $data['inputMapping'];
			}

			if (empty($data['outputMapping']) === false) {
				$ids['mapping'][] = $data['outputMapping'];
			}

			$ids = $this->collectSideExportIds(ids: $ids, side: ['type' => ($data['targetType'] ?? ''), 'id' => ($data['targetId'] ?? '')]);

			$rules = ($data['rules'] ?? []);
			if (is_array($rules) === true) {
				$ids['rule'] = array_merge($ids['rule'], $rules);
			}
		}

		return $ids;
	}//end collectEndpointExportIds()

	/**
	 * Collect the ids an export needs from a register's synchronizations.
	 *
	 * @param array $synchronizations The synchronization objects.
	 * @param array $ids              The ids collected so far, by kind.
	 *
	 * @return array The ids, with the synchronizations' own ids, mappings, sources, registers, schemas and rules added.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function collectSynchronizationExportIds(array $synchronizations, array $ids): array {
		foreach ($synchronizations as $synchronization) {
			$data = $synchronization->getObject();
			$ids['synchronization'][] = $synchronization->getUuid();

			if (empty($data['sourceTargetMapping']) === false) {
				$ids['mapping'][] = $data['sourceTargetMapping'];
			}

			$ids = $this->collectSideExportIds(ids: $ids, side: ['type' => ($data['sourceType'] ?? ''), 'id' => ($data['sourceId'] ?? '')]);
			$ids = $this->collectSideExportIds(ids: $ids, side: ['type' => ($data['targetType'] ?? ''), 'id' => ($data['targetId'] ?? '')]);

			$actions = ($data['actions'] ?? []);
			if (is_array($actions) === true) {
				$ids['rule'] = array_merge($ids['rule'], $actions);
			}
		}

		return $ids;
	}//end collectSynchronizationExportIds()

	/**
	 * Collect the source, or the register and schema, one side of an endpoint or synchronization points at.
	 *
	 * An `a2a` endpoint targets a source too (gateway-a2a-agent-card).
	 *
	 * @param array $ids  The ids collected so far, by kind.
	 * @param array $side The side's `type` ('api', 'a2a' or 'register/schema') and `id` (a source id, or `{register}/{schema}`).
	 *
	 * @return array The ids with the side's source, or register and schema, added.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function collectSideExportIds(array $ids, array $side): array {
		$type = $side['type'];
		$id = $side['id'];
		if ($type === 'api' || $type === 'a2a') {
			$ids['source'][] = $id;
		}

		if ($type === 'register/schema' && str_contains($id, '/') === true) {
			[$registerId, $schemaId] = explode('/', $id);
			$ids['register'][] = $registerId;
			$ids['schema'][] = $schemaId;
		}

		return $ids;
	}//end collectSideExportIds()

	/**
	 * Export entities keyed by their slug, falling back to their uuid.
	 *
	 * @param iterable $entities The entities.
	 * @param callable $export   Exports one entity.
	 *
	 * @return array The exported entities by slug.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportBySlug(iterable $entities, callable $export): array {
		$exported = [];
		foreach ($entities as $entity) {
			$data = $entity->getObject();
			$exported[($data['slug'] ?? $entity->getUuid())] = $export($entity);
		}

		return $exported;
	}//end exportBySlug()

	/**
	 * Export mappings, and then every mapping they reference, until none are left.
	 *
	 * @param array $mappingIds The uuids of the mappings to export.
	 *
	 * @return array The exported mappings by slug.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportMappingsWithReferences(array $mappingIds): array {
		if (empty($mappingIds) === true) {
			return [];
		}

		$pending = [];
		$export = function (mixed $mapping) use (&$pending): array {
			return $this->exportMapping(mapping: $mapping, mappingIds: $pending);
		};
		$exported = $this->exportBySlug(entities: $this->findByUuids(schema: 'mapping', uuids: $mappingIds), export: $export);

		while (empty($pending) === false) {
			$uuids = array_values(array_filter(array_unique($pending)));
			$pending = [];
			$exported = array_replace(
				$exported,
				$this->exportBySlug(entities: $this->findByUuids(schema: 'mapping', uuids: $uuids), export: $export)
			);
		}

		return $exported;
	}//end exportMappingsWithReferences()

	/**
	 * Export the jobs that run the exported endpoints, synchronizations or sources.
	 *
	 * @param array $ids The collected ids, by kind.
	 *
	 * @return array The exported jobs by slug.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportRegisterJobs(array $ids): array {
		if (empty($ids['endpoint']) === true && empty($ids['synchronization']) === true && empty($ids['source']) === true) {
			return [];
		}

		return $this->exportBySlug(
			entities: $this->findJobsByArgumentIds(ids: $ids),
			export: fn (mixed $job): array => $this->exportJob(job: $job)
		);
	}//end exportRegisterJobs()

	/**
	 * Import a complete configuration from an OAS array.
	 * Components are processed in the correct order to maintain dependencies:
	 * 1. Sources (no dependencies)
	 * 2. Mappings (depends on sources)
	 * 3. Rules (depends on sources)
	 * 4. Endpoints (depends on sources and mappings)
	 * 5. Synchronizations (depends on sources, mappings, and endpoints)
	 * 6. Jobs (depends on synchronizations, endpoints, and sources)
	 *
	 * The function preserves all relationships and target types as specified in the OAS,
	 * allowing for flexible configuration imports that may target different types of entities.
	 *
	 * @param array $oas The OpenAPI Specification array containing components.
	 *
	 * @return array<string,array> Array containing all imported entities grouped by type.
	 *
	 * @throws \InvalidArgumentException If required components are missing or invalid.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 * @spec openspec/changes/archive/2026-11-25-connectors-hr-staff-sync/tasks.md#task-3
	 */
	public function importConfiguration(array $oas): array {
		$this->resetMappings();

		if (isset($oas['components']) === false) {
			throw new \InvalidArgumentException('OAS must contain a components property');
		}

		// A set marked as carrying personal data imports only with allow-list
		// mappings; it is refused before anything is written.
		$refusals = (new PersonalDataSetGuard())->refusals(document: $oas);
		// A read-only source the stored schema cannot hold would arrive writable.
		$refusals = array_merge($refusals, (new ReadOnlyImportGuard())->refusals(document: $oas, missing: $this->sourceGuardSchema?->missingProperties()));
		if ($refusals !== []) {
			throw new \InvalidArgumentException(implode(' ', $refusals));
		}

		$result = [];
		foreach (self::IMPORT_COMPONENTS as $component => $handler) {
			$result[$component] = $this->importComponent(handler: $handler, entities: ($oas['components'][$component] ?? []));
		}

		$flows = (array)($oas['components']['flows'] ?? []);
		if ($flows !== []) {
			$result['flows'] = $this->importFlows(flows: $flows, configuration: self::documentConfiguration(components: (array)$oas['components']));
		}

		return $result;
	}//end importConfiguration()

	/**
	 * The one configuration every entity of the document belongs to, or null when there is not exactly one.
	 *
	 * A flow exported before flows carried their configuration becomes a member of it on import.
	 *
	 * @param array<string, mixed> $components The document's components.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-member-flows
	 */
	public static function documentConfiguration(array $components): ?string {
		$configurations = [];
		foreach (array_keys(self::IMPORT_COMPONENTS) as $component) {
			foreach ((array)($components[$component] ?? []) as $entity) {
				foreach ((array)(((array)$entity)['configurations'] ?? []) as $configuration) {
					if (is_scalar($configuration) === true && (string)$configuration !== '') {
						$configurations[(string)$configuration] = true;
					}
				}
			}
		}

		if (count($configurations) !== 1) {
			return null;
		}

		return (string)array_key_first($configurations);
	}//end documentConfiguration()

	/**
	 * Import a configuration's flows, after the entities their nodes reference.
	 *
	 * The slug maps are read again, so a reference to an entity this import
	 * just created resolves to its new id.
	 *
	 * @param array<string, array<string, mixed>> $flows         The flow definitions by slug.
	 * @param string|null                         $configuration The configuration a flow that names none becomes a member of.
	 *
	 * @return array<string, array<string, mixed>> OpenRegister's report per slug: action, uuid and draft outcome.
	 *
	 * @throws \InvalidArgumentException When the flow engine is missing.
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-an-import-onto-a-published-flow-becomes-a-new-draft-version
	 */
	private function importFlows(array $flows, ?string $configuration): array {
		if ($this->flowHandler === null) {
			throw new \InvalidArgumentException('The configuration carries flows, but this installation cannot import them.');
		}

		$slugToId = [];
		foreach (array_unique(FlowHandler::REFERENCE_KEYS) as $type) {
			$slugToId[$type] = $this->buildSchemaSlugMaps(schema: $type)['slugToId'];
		}

		return $this->flowHandler->import(definitions: $flows, slugToId: $slugToId, configuration: $configuration);
	}//end importFlows()

	/**
	 * Import the entities of one component with its handler.
	 *
	 * @param string $handler The handler key: an IMPORT_COMPONENTS value.
	 * @param mixed $entities The entity configurations by slug.
	 *
	 * @return array The imported entities by slug.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function importComponent(string $handler, mixed $entities): array {
		$imported = [];
		foreach ($entities as $slug => $data) {
			$imported[$slug] = $this->handlers[$handler]->import($data, $this->mappings);
		}

		return $imported;
	}//end importComponent()
}//end class
