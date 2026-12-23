<?php

/**
 * Whether the stored source schema can hold the read-only switch.
 *
 * @category Service
 * @package  OCA\Integriq\Service\\Call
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

namespace OCA\Integriq\Service\Call;

use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Reads which read-only guard properties the stored `source` schema lacks.
 *
 * The properties `readOnly` and `readOnlyAllow` arrive with a register
 * fragment that is loaded on an app upgrade or a repair. An instance whose
 * stored schema predates it would drop them from an imported source as
 * undeclared properties, so the import and the setup check ask this first.
 *
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
 */
class SourceGuardSchema {

	/**
	 * The source properties that carry the read-only switch.
	 */
	public const GUARD_PROPERTIES = ['readOnly', 'readOnlyAllow'];

	private const REGISTER_MAPPER = 'OCA\OpenRegister\Db\RegisterMapper';

	private const SCHEMA_MAPPER = 'OCA\OpenRegister\Db\SchemaMapper';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's mappers, which may be absent.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {

	}//end __construct()

	/**
	 * The guard properties the stored source schema does not declare.
	 *
	 * @return array<int, string>|null Null when the schema cannot be read; callers then fail closed.
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
	 */
	public function missingProperties(): ?array {
		try {
			$properties = $this->storedProperties();
		} catch (Throwable) {
			return null;
		}

		if ($properties === null) {
			return null;
		}

		return array_values(array_diff(self::GUARD_PROPERTIES, array_keys($properties)));
	}//end missingProperties()

	/**
	 * The properties of integriq's stored `source` schema, or null when it has none.
	 *
	 * @return array<string, mixed>|null
	 */
	private function storedProperties(): ?array {
		$register = $this->container->get(self::REGISTER_MAPPER)->find(id: 'integriq', _rbac: false, _multitenancy: false);
		$schemas  = $this->container->get(self::SCHEMA_MAPPER);
		foreach ((array)$register->getSchemas() as $schemaId) {
			$schema = $schemas->find(id: $schemaId, _rbac: false, _multitenancy: false);
			if ($schema->getSlug() === 'source') {
				return (array)$schema->getProperties();
			}
		}

		return null;
	}//end storedProperties()
}//end class
