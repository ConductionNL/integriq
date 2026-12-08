<?php

/**
 * Integriq ActiveMappingDestinations.
 *
 * The destination schemas of the enabled Open Formulieren form mappings: the
 * schemas the connection's account creates objects in. Since the staging
 * schema `openformulieren_submission` is gone, these are what the account's
 * rights are checked against (open-formulieren-submits-into-its-case task 1.4,
 * option (a) of the 7 Dec 2026 decision).
 *
 * @category Service
 * @package  OCA\Integriq\Service\OpenFormulieren
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/open-formulieren-submits-into-its-case/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-account-must-hold-create-on-each-active-mappings-destination-schema
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\OpenFormulieren;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Reads the destination schemas of the enabled form mappings.
 *
 * @spec openspec/changes/open-formulieren-submits-into-its-case/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-account-must-hold-create-on-each-active-mappings-destination-schema
 */
class ActiveMappingDestinations {

	/**
	 * The most enabled mappings one read considers.
	 *
	 * @var int
	 */
	public const LIMIT = 500;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Finds the enabled form mappings.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {

	}//end __construct()

	/**
	 * The distinct destination schemas of the enabled form mappings, in the
	 * order first met. A mapping without a destination schema writes the
	 * default one, as {@see FormDestinationWrite::writeFor()} does.
	 *
	 * @return list<string> The schema slugs or ids, empty when no mapping is enabled.
	 *
	 * @spec openspec/changes/open-formulieren-submits-into-its-case/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-account-must-hold-create-on-each-active-mappings-destination-schema
	 */
	public function schemas(): array {
		// Unscoped, like the consumer read: the webhook is authenticated before
		// any user is known, and a mapping is configuration, not a submission.
		$found = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => OpenFormulierenConnection::REGISTER,
					'schema' => OpenFormulierenConnection::SCHEMA_MAPPING,
					'isEnabled' => true,
				],
				'limit' => self::LIMIT,
			],
			_rbac: false,
			_multitenancy: false
		);

		$schemas = [];
		foreach (($found['results'] ?? $found) as $mapping) {
			if ($mapping instanceof ObjectEntity === false || ($mapping->getObject()['isEnabled'] ?? false) !== true) {
				continue;
			}

			$schema = '';
			$destination = ($mapping->getObject()['destinationSchema'] ?? null);
			if (is_string($destination) === true) {
				$schema = trim($destination);
			}

			if ($schema === '') {
				$schema = FormDestinationWrite::DEFAULT_SCHEMA;
			}

			$schemas[] = $schema;
		}

		return array_values(array_unique($schemas));

	}//end schemas()
}//end class
