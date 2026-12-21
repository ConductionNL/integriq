<?php

/**
 * The admin-maintained denylist of the outbound content guard.
 *
 * @category Service
 * @package  OCA\Integriq\Service\OutboundContentGuard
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

namespace OCA\Integriq\Service\OutboundContentGuard;

/**
 * Client and person names that must not leave the instance. They are kept in a register,
 * maintained by an administrator, never in code.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
 */
interface DenylistSource {
	/**
	 * The denylisted names, as written by the administrator.
	 *
	 * @return list<array{name: string, type: string}> Each entry's type is `client_name` or `person_name`.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
	 */
	public function entries(): array;
}//end interface
