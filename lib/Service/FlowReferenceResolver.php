<?php

/**
 * Flow reference resolver.
 *
 * Turns the flow a source or configuration names (a uuid, or a slug that
 * survives export and import) into the uuid of that flow on this instance.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Resolves a flow reference through OpenRegister's FlowReferences, in an organisation, preferring integriq's flows.
 *
 * Used for a source's `webhook.flow` (and any other place a configuration
 * names a flow), so a configuration package can name the flow by slug and
 * still reach it after the flow is re-imported or gets a new version.
 *
 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-a-configuration-names-flows-by-slug
 */
class FlowReferenceResolver {

	public const REFERENCES_CLASS = 'OCA\\OpenRegister\\Service\\Flow\\FlowReferences';

	/**
	 * The app whose flow wins when several apps' flows hold a slug.
	 */
	private const PREFERRED_APP = 'integriq';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's FlowReferences when OpenRegister is installed.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The uuid the reference names, or null when no single flow of the organisation answers to it.
	 *
	 * A uuid is answered as it is, also without OpenRegister; a slug needs OpenRegister and an organisation.
	 *
	 * @param string      $reference    A flow uuid or slug.
	 * @param string|null $organisation The organisation the referring source or configuration belongs to.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-a-configuration-names-flows-by-slug
	 */
	public function resolve(string $reference, ?string $organisation): ?string {
		$reference = trim($reference);
		if ($reference === '') {
			return null;
		}

		$references = $this->references();
		if ($references === null) {
			return $this->uuidOrNull(reference: $reference);
		}

		$resolved = $references->resolve($reference, $organisation, self::PREFERRED_APP);
		if (is_string($resolved) === false || $resolved === '') {
			return null;
		}

		return $resolved;
	}//end resolve()

	/**
	 * The reference when it is a uuid, else null.
	 *
	 * @param string $reference The reference.
	 *
	 * @return string|null
	 */
	private function uuidOrNull(string $reference): ?string {
		if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $reference) !== 1) {
			return null;
		}

		return strtolower($reference);
	}//end uuidOrNull()

	/**
	 * OpenRegister's FlowReferences, or null when it is not installed.
	 *
	 * @return object|null
	 */
	private function references(): ?object {
		try {
			$service = $this->container->get(self::REFERENCES_CLASS);
		} catch (Throwable) {
			return null;
		}

		if (is_object($service) === false) {
			return null;
		}

		return $service;
	}//end references()
}//end class
