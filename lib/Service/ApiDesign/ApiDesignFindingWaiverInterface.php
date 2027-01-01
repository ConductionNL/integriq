<?php

/**
 * Contract of the ApiDesignFindingStore's waiver.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Integriq\Service\ApiDesign
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V. <info@conduction.nl>
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\ApiDesign;

use InvalidArgumentException;

/**
 * Waives an open API design finding, the one operation of {@see ApiDesignFindingStore} other components call.
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-api-design-rules-check/specs/api-design-rules/spec.md#requirement-a-product-with-an-open-error-is-not-published-req-adrc-003
 */
interface ApiDesignFindingWaiverInterface {

	/**
	 * Waive an open finding with a reason.
	 *
	 * @param string $findingId The finding uuid.
	 * @param string $reason    Why the finding is accepted; required.
	 * @param string $userId    The administrator who waives it.
	 * @param string $waivedAt  When (ISO 8601).
	 *
	 * @return array<string, mixed> The waived finding.
	 *
	 * @throws InvalidArgumentException When the reason is empty, or the finding is unknown or not open.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-api-design-rules-check/specs/api-design-rules/spec.md#requirement-a-product-with-an-open-error-is-not-published-req-adrc-003
	 */
	public function waive(string $findingId, string $reason, string $userId, string $waivedAt): array;
}//end interface
