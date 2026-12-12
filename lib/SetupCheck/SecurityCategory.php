<?php

/**
 * Integriq setup checks: the security category.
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
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
 */

declare(strict_types=1);

namespace OCA\Integriq\SetupCheck;

/**
 * Files a setup check under 'security' in the administration overview.
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
 */
trait SecurityCategory {

	/**
	 * The category in the administration overview.
	 *
	 * @return string The category.
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
	 */
	public function getCategory(): string {
		return 'security';
	}//end getCategory()
}//end trait
