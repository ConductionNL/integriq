<?php

/**
 * Contract of the MappingService.
 *
 * @category Contract
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\Mapping as OrMapping;
use OCA\OpenRegister\Db\ObjectEntity;
use Twig\Error\LoaderError;
use Twig\Error\SyntaxError;

/**
 * Public operations of {@see MappingService} that other components call.
 *
 * The method signatures repeat those of MappingService unchanged, so the findings
 * phpmd reports on them belong to that class and are suppressed here.
 *
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 */
interface MappingServiceInterface {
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
	public function encodeArrayKeys(array $array, string $toReplace, string $replacement): array;

	/**
	 * Renders a Twig template string using the mapping Twig environment.
	 *
	 * @param string $template The Twig template to render.
	 * @param array $context The context available inside the template.
	 *
	 * @return string The rendered template result.
	 * @throws LoaderError|SyntaxError Twig exceptions
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	public function renderTemplateString(string $template, array $context = []): string;

	/**
	 * Resolve a mapping by uuid, id or slug, then by imported identifiers.
	 *
	 * OpenRegister's find() throws DoesNotExistException for an identifier it
	 * cannot resolve. That used to end the lookup before the `slug`/`reference`
	 * fallback could run, so a mapping known only by its imported reference
	 * never resolved (mapping-woo-index-field-mapping D4).
	 *
	 * @param string $reference The uuid, id, slug or reference.
	 * @param bool   $scoped    Whether the caller's read rule and organisation narrow the lookup;
	 *                          false for a sibling app's MappingExecutionRequestedEvent.
	 *
	 * @return ObjectEntity|null The mapping object, or null when nothing matches.
	 *
	 * @contract-shift internal-only — MappingService in this app is the only implementer
	 *                  of OCA\Integriq\Service\MappingServiceInterface; OpenRegister's
	 *                  interface of the same name is a different contract.
	 *
	 * @spec openspec/specs/woo-index-mapping/spec.md#requirement-a-sibling-app-runs-a-mapping-by-slug-through-a-typed-event-req-woom-001
	 */
	public function findMapping(string $reference, bool $scoped=true): ?ObjectEntity;

	/**
	 * Maps (transforms) an array (input) to a different array (output).
	 *
	 * @param OrMapping|ObjectEntity|array|string|int $mapping The mapping recipe (polymorphic).
	 * @param array $input The array to be mapped.
	 * @param bool $list Whether we want a list instead of a single item.
	 *
	 * @return array The result (output) of the mapping process.
	 *
	 * @throws LoaderError|SyntaxError Twig Exceptions.
	 *
	 * @spec openspec/specs/openconnector-direct-or-usage/spec.md
	 */
	public function executeMapping(OrMapping|ObjectEntity|array|string|int $mapping, array $input, bool $list = false): array;

	/**
	 * Converts a coordinate string to an array of coordinates.
	 *
	 * @param string $coordinates A string containing coordinates.
	 *
	 * @return array An array of coordinates.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	public function coordinateStringToArray(string $coordinates): array;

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
	public function getMapping(string $mappingId): OrMapping;

	/**
	 * The mapping a rule names, read as the gateway's own configuration.
	 *
	 * Read unscoped, so a public endpoint's anonymous caller is served, and
	 * bounded by the rule's organisation.
	 *
	 * @param string       $mappingId The mapping's id or uuid.
	 * @param ObjectEntity $rule      The rule that names the mapping.
	 *
	 * @return OrMapping The hydrated mapping value object.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the mapping does not exist or belongs to another organisation.
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/ori-public-serving/spec.md
	 */
	public function getRuleMapping(string $mappingId, ObjectEntity $rule): OrMapping;

	/**
	 * Retrieves all available mappings.
	 *
	 * Routes directly through OpenRegister's ObjectService.
	 *
	 * @return array<OrMapping> An array containing all hydrated mapping value objects.
	 *
	 * @spec openspec/specs/openconnector-direct-or-usage/spec.md
	 */
	public function getMappings(): array;

	/**
	 * A mapping result in the output format the mapping declares.
	 *
	 * @param OrMapping|ObjectEntity|array $mapping The mapping.
	 * @param array                        $result  The mapping result.
	 *
	 * @return array{format: string, contentType: string, body: string|null}
	 *
	 * @spec openspec/changes/archive/2026-11-24-mapping-formats-and-lookups/specs/mapping-and-search/spec.md#requirement-a-mapping-declares-its-output-format-req-mfl-002
	 */
	public function renderOutput(OrMapping|ObjectEntity|array $mapping, array $result): array;
}
