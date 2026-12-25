<?php

/**
 * Integriq setup check: the stored source schema holds the read-only switch.
 *
 * The source properties readOnly and readOnlyAllow arrive with a register
 * fragment that loads on an app upgrade or a repair. When the stored schema
 * lags, an import would drop them; the import refuses such a source, and this
 * check tells the administrator before anyone tries.
 *
 * @category SetupCheck
 * @package  OCA\Integriq\SetupCheck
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
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
 */

declare(strict_types=1);

namespace OCA\Integriq\SetupCheck;

use OCA\Integriq\Service\Call\SourceGuardSchema;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Names the read-only guard properties the stored source schema lacks.
 */
class SourceReadOnlySchemaCheck implements ISetupCheck {

	use SecurityCategory;

	/**
	 * Constructor.
	 *
	 * @param SourceGuardSchema $schema Reads the stored source schema.
	 * @param IL10N             $l10n   Translates the result.
	 */
	public function __construct(
		private readonly SourceGuardSchema $schema,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The check's name.
	 *
	 * @return string
	 */
	public function getName(): string {
		return $this->l10n->t('Integriq: read-only sources');
	}//end getName()

	/**
	 * An error when the stored source schema lacks a guard property.
	 *
	 * @return SetupResult
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SetupResult's named constructors are the only way Nextcloud offers to build one.
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
	 */
	public function run(): SetupResult {
		$missing = $this->schema->missingProperties();
		if ($missing === null) {
			return SetupResult::warning($this->l10n->t('The Integriq source schema could not be read, so a read-only source cannot be imported.'));
		}

		if ($missing === []) {
			return SetupResult::success($this->l10n->t('The Integriq source schema holds the read-only switch.'));
		}

		return SetupResult::error(
			$this->l10n->t(
				'The Integriq source schema does not declare %s, so a read-only source cannot be imported. Run occ maintenance:repair or upgrade the app.',
				[implode(', ', $missing)]
			)
		);
	}//end run()
}//end class
