<?php

/**
 * Integriq MappingService.
 *
 * Mapping lookup for Integriq's stored mappings; evaluation is OpenRegister's
 * MappingService (one mapping engine).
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
 */

/**
 * MappingService.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Twig-driven mapping service that transforms inbound payloads against
 * configured Mapping objects + runtime authentication helpers.
 *
 * Post chain-C cutover (services-direct-or-usage) this service consumes the
 * OpenRegister-owned mapping value object directly via
 * {@see \OCA\OpenRegister\Service\ObjectService}: no more references to the
 * legacy `OCA\Integriq\Db\Mapping*` types.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

namespace OCA\Integriq\Service;

use InvalidArgumentException;
use OCA\OpenRegister\Db\Mapping as OrMapping;
use OCA\Integriq\Service\Helper\OrganisationBoundary;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\MappingServiceInterface as OrMappingEngine;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use RuntimeException;
use Twig\Loader\ArrayLoader;

/**
 * MappingService — Twig-driven payload transformer.
 *
 * Consumes either a fully hydrated OpenRegister Mapping value object, a raw
 * ObjectEntity, or a plain array describing a mapping configuration. The
 * normalisation helper resolves any of those into an OrMapping internally,
 * and hands it to OpenRegister's engine to evaluate.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/mapping-and-search/spec.md
 */
class MappingService implements MappingServiceInterface {
	use OrganisationBoundary;

	/**
	 * The OpenRegister register slug mappings live in.
	 *
	 * @var string
	 */
	private const REGISTER = 'integriq';

	/**
	 * The OpenRegister schema slug for mapping objects.
	 *
	 * @var string
	 */
	private const SCHEMA = 'mapping';

	/**
	 * Setting up the base class with required services.
	 *
	 * Evaluation is OpenRegister's (one mapping engine, flow-parity task 1.5). The
	 * Twig functions that need Integriq's services (callSource, uuidFor, the file
	 * reads, the contract id lookups, lookup) reach that engine through
	 * {@see \OCA\Integriq\Twig\MappingFunctionRegistrationListener}, so the
	 * loader, call, file, object and contract services are no longer used here.
	 * They stay in the signature so existing wiring keeps constructing it.
	 *
	 * @param ArrayLoader $loader Unused since evaluation moved to OpenRegister.
	 * @param CallService $callService Unused since evaluation moved to OpenRegister.
	 * @param FileService $fileService Unused since evaluation moved to OpenRegister.
	 * @param ObjectService $objectService Unused since evaluation moved to OpenRegister.
	 * @param OrObjectService $orObjectService The OpenRegister object service (mapping lookup).
	 * @param SynchronizationContractService $synchronizationContractService Unused since evaluation moved to OpenRegister.
	 * @param MappingLookup|null $lookup Unused since evaluation moved to OpenRegister.
	 * @param OrMappingEngine|null $engine OpenRegister's mapping engine; null only where OpenRegister is absent, and then every evaluation fails naming it.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Kept for existing wiring, see above.
	 */
	public function __construct(
		ArrayLoader $loader,
		CallService $callService,
		FileService $fileService,
		ObjectService $objectService,
		private readonly OrObjectService $orObjectService,
		SynchronizationContractService $synchronizationContractService,
		?MappingLookup $lookup = null,
		private readonly ?OrMappingEngine $engine = null,
	) {

	}//end __construct()

	/**
	 * OpenRegister's mapping engine.
	 *
	 * @return OrMappingEngine The engine.
	 *
	 * @throws RuntimeException When OpenRegister's engine is not available.
	 */
	private function engine(): OrMappingEngine {
		if ($this->engine === null) {
			throw new RuntimeException('OpenRegister\'s mapping engine is not available: mappings are evaluated by OpenRegister.');
		}

		return $this->engine;
	}//end engine()

	/**
	 * Replaces strings in array keys, helpful for characters like . in array keys.
	 *
	 * @param array $array The array to encode the array keys for.
	 * @param string $toReplace The character to encode.
	 * @param string $replacement The encoded character.
	 *
	 * @return array The array with encoded array keys
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	public function encodeArrayKeys(array $array, string $toReplace, string $replacement): array {
		$result = [];
		foreach ($array as $key => $value) {
			$newKey = str_replace($toReplace, $replacement, $key);

			if (\is_array($value) === true && $value !== []) {
				$result[$newKey] = $this->encodeArrayKeys(array: $value, toReplace: $toReplace, replacement: $replacement);
				continue;
			}

			$result[$newKey] = $value;
		}

		return $result;
	}//end encodeArrayKeys()

	/**
	 * Renders a Twig template string using the mapping Twig environment.
	 *
	 * @param string $template The Twig template to render.
	 * @param array $context The context available inside the template.
	 *
	 * @return string The rendered template result.
	 * @throws \Twig\Error\Error When the template does not parse or render.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	public function renderTemplateString(string $template, array $context = []): string {
		return $this->engine()->renderTemplateString(template: $template, context: $context);
	}//end renderTemplateString()

	/**
	 * Normalise the polymorphic $mapping input to a concrete OR Mapping value object.
	 *
	 * Accepts:
	 *  - {@see OrMapping}: returned as-is.
	 *  - {@see ObjectEntity}: hydrates a fresh OrMapping from `getObject()`.
	 *  - array: hydrates a fresh OrMapping from the raw array shape.
	 *  - string|int: resolved through {@see OrObjectService::find()} as an
	 *    `openconnector/mapping` lookup.
	 *
	 * @param OrMapping|ObjectEntity|array|string|int $mapping The polymorphic mapping reference.
	 *
	 * @return OrMapping The normalised value object.
	 *
	 * @throws \InvalidArgumentException When the reference cannot be resolved.
	 */
	private function normaliseMapping(OrMapping|ObjectEntity|array|string|int $mapping): OrMapping {
		if ($mapping instanceof OrMapping) {
			return $mapping;
		}

		if ($mapping instanceof ObjectEntity) {
			return (new OrMapping())->hydrate($mapping->getObject());
		}

		if (is_array($mapping) === true) {
			return (new OrMapping())->hydrate($mapping);
		}

		$object = $this->findMapping(reference: (string)$mapping);
		if ($object === null) {
			throw new InvalidArgumentException(
				sprintf('Mapping "%s" could not be resolved through OpenRegister.', (string)$mapping)
			);
		}

		return (new OrMapping())->hydrate($object->getObject());
	}//end normaliseMapping()

	/**
	 * Resolve a mapping by uuid, id or slug, then by imported identifiers.
	 *
	 * OpenRegister's find() throws DoesNotExistException for an identifier it
	 * cannot resolve. That used to end the lookup before the `slug`/`reference`
	 * fallback could run, so a mapping known only by its imported reference
	 * never resolved (mapping-woo-index-field-mapping D4).
	 *
	 * Unscoped (`$scoped` false) for a sibling app's MappingExecutionRequestedEvent:
	 * its `callableBy` decides who may run the mapping, and the caller may be
	 * anonymous (the Woo-index harvester reading opencatalogi's sitemap).
	 *
	 * @param string $reference The uuid, id, slug or reference.
	 * @param bool   $scoped    Whether the caller's read rule and organisation narrow the lookup.
	 *
	 * @return ObjectEntity|null The mapping object, or null when nothing matches.
	 *
	 * @spec openspec/specs/woo-index-mapping/spec.md#requirement-a-sibling-app-runs-a-mapping-by-slug-through-a-typed-event-req-woom-001
	 */
	public function findMapping(string $reference, bool $scoped=true): ?ObjectEntity {
		return (new MappingFinder(objects: $this->orObjectService))->find(reference: $reference, scoped: $scoped);
	}//end findMapping()

	/**
	 * Maps (transforms) an array (input) to a different array (output).
	 *
	 * @param OrMapping|ObjectEntity|array|string|int $mapping The mapping recipe (polymorphic).
	 * @param array $input The array to be mapped.
	 * @param bool $list Whether we want a list instead of a single item.
	 *
	 * @return array The result (output) of the mapping process.
	 *
	 * @throws \Exception When a rule fails to render (OpenRegister names the mapping and key).
	 *
	 * @spec openspec/specs/openconnector-direct-or-usage/spec.md
	 */
	public function executeMapping(OrMapping|ObjectEntity|array|string|int $mapping, array $input, bool $list = false): array {
		$mapping = $this->normaliseMapping(mapping: $mapping);

		if ($list === true) {
			return $this->engine()->executeListMapping(mapping: $mapping, input: $input);
		}

		return $this->engine()->executeMapping(mapping: $mapping, input: $input);
	}//end executeMapping()

	/**
	 * Converts a coordinate string to an array of coordinates.
	 *
	 * @param string $coordinates A string containing coordinates.
	 *
	 * @return array An array of coordinates.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	public function coordinateStringToArray(string $coordinates): array {
		$halves = explode(' ', $coordinates);
		$point = [];
		$coordinateArray = [];
		foreach ($halves as $half) {
			if (count($point) > 1) {
				$coordinateArray[] = $point;
				$point = [];
			}

			$point[] = $half;
		}//end foreach

		$coordinateArray[] = $point;

		if (count($coordinateArray) === 1) {
			$coordinateArray = $coordinateArray[0];
		}

		return $coordinateArray;
	}//end coordinateStringToArray()

	/**
	 * Retrieves a single mapping by its ID/UUID/slug.
	 *
	 * Post chain-C cutover this routes directly through OpenRegister's ObjectService.
	 * The returned OR Mapping value object exposes the same methods the previous
	 * `OCA\Integriq\Db\Mapping` shape did (`getMapping`, `getPassThrough`, ...).
	 *
	 * @param string $mappingId The unique identifier of the mapping to retrieve.
	 *
	 * @return OrMapping The hydrated mapping value object.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException If mapping is not found.
	 *
	 * @spec openspec/specs/openconnector-direct-or-usage/spec.md
	 */
	public function getMapping(string $mappingId): OrMapping {
		$object = $this->orObjectService->find(
			id: $mappingId,
			options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA)
		);

		if ($object === null) {
			throw new DoesNotExistException(
				sprintf('Mapping "%s" does not exist.', $mappingId)
			);
		}

		return (new OrMapping())->hydrate($object->getObject());
	}//end getMapping()

	/**
	 * The mapping a rule names, read as the gateway's own configuration.
	 *
	 * A public endpoint's caller is anonymous, and OpenRegister's tenancy shows
	 * an anonymous request no integriq object, so reading the mapping in the
	 * caller's scope failed every anonymous call with a 500. The mapping is
	 * read unscoped, as the endpoint reads its source, and bounded by the
	 * rule's organisation: a mapping of another organisation is not found.
	 *
	 * @param string       $mappingId The mapping's id or uuid.
	 * @param ObjectEntity $rule      The rule that names the mapping.
	 *
	 * @return OrMapping The hydrated mapping value object.
	 *
	 * @throws DoesNotExistException When the mapping does not exist or belongs to another organisation.
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/ori-public-serving/spec.md
	 */
	public function getRuleMapping(string $mappingId, ObjectEntity $rule): OrMapping {
		$object = $this->orObjectService->find(
			id: $mappingId,
			options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA),
			_rbac: false,
			_multitenancy: false
		);
		$ruleOrganisation = $this->organisationOf(object: $rule);
		if ($object === null || $this->sameOrganisation(first: $ruleOrganisation, second: $this->organisationOf(object: $object)) === false) {
			throw new DoesNotExistException(sprintf('Mapping "%s" does not exist.', $mappingId));
		}

		return (new OrMapping())->hydrate($object->getObject());
	}//end getRuleMapping()

	/**
	 * Retrieves all available mappings.
	 *
	 * Routes directly through OpenRegister's ObjectService.
	 *
	 * @return array<OrMapping> An array containing all hydrated mapping value objects.
	 *
	 * @spec openspec/specs/openconnector-direct-or-usage/spec.md
	 */
	public function getMappings(): array {
		$results = $this->orObjectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA,
				],
			]
		);

		$rows = ($results['results'] ?? $results);

		return array_map(
			function ($object): OrMapping {
				if ($object instanceof ObjectEntity) {
					$objectData = $object->getObject();
				} else {
					$objectData = (array)$object;
				}

				return (new OrMapping())->hydrate($objectData);
			},
			$rows
		);

	}//end getMappings()

}//end class
