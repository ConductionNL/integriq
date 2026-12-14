<?php

/**
 * Stub for OCA\OpenRegister\Service\MappingServiceInterface.
 *
 * Copied verbatim (body below the namespace) from openregister main a1be8ae2
 * lib/Service/MappingServiceInterface.php, so psalm reads the real contract
 * Integriq's MappingService injects as its mapping engine instead of reporting
 * it as an UndefinedClass.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service;

use Exception;
use OCA\OpenRegister\Db\Mapping;

/**
 * Runs a mapping recipe over an input array.
 */
interface MappingServiceInterface {

	/**
	 * Maps (transforms) an array (input) to a different array (output).
	 *
	 * One item; {@see executeListMapping()} maps a list.
	 *
	 * @param Mapping $mapping The mapping object that forms the recipe for the mapping
	 * @param array   $input   The array to map (transform)
	 *
	 * @return array The result (output) of the mapping process
	 *
	 * @throws Exception When mapping fails
	 *
	 * @spec openspec/specs/webhook-payload-mapping/spec.md
	 */
	public function executeMapping(Mapping $mapping, array $input): array;

	/**
	 * Map every item of a list, passing the extra values of a `listInput` wrapper down to each item.
	 *
	 * @param Mapping $mapping The mapping recipe.
	 * @param array   $input   The list, or a `listInput` wrapper with extra values.
	 *
	 * @return array The mapped items, keyed as in the list.
	 *
	 * @throws Exception When mapping an item fails
	 *
	 * @spec openspec/specs/webhook-payload-mapping/spec.md
	 */
	public function executeListMapping(Mapping $mapping, array $input): array;

	/**
	 * Render one Twig template string against a context, HTML entities decoded.
	 *
	 * The same environment (sandbox, contributed functions) a mapping rule renders in.
	 *
	 * @param string               $template The template.
	 * @param array<string, mixed> $context  The variables it renders against.
	 *
	 * @return string The rendered text.
	 *
	 * @throws \Twig\Error\Error When the template does not parse or render
	 *
	 * @spec openspec/specs/flow-mapping/spec.md#requirement-one-mapping-engine
	 */
	public function renderTemplateString(string $template, array $context = []): string;
}//end interface
