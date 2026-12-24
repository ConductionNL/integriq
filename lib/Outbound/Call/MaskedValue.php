<?php

/**
 * Integriq MaskedValue.
 *
 * Tells whether a logged value still holds the personal-data mask
 * placeholder anywhere inside it, so a masked body is never replayed as if
 * it were the original request.
 *
 * @category Outbound
 * @package  OCA\Integriq\Outbound\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-20-call-log-personal-data-masking/specs/outbound-call-log/spec.md#requirement-personal-data-is-masked-before-a-body-is-logged-req-pdm-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Outbound\Call;

use OCA\Integriq\Service\Security\PersonalDataFields;

/**
 * Finds the mask placeholder in a logged value.
 *
 * @spec openspec/changes/archive/2026-11-20-call-log-personal-data-masking/specs/outbound-call-log/spec.md#requirement-personal-data-is-masked-before-a-body-is-logged-req-pdm-001
 */
final class MaskedValue {

	/**
	 * Whether a stored request carries a masked personal data value.
	 *
	 * Without `replayRequest` the stored request is what a replay sends, and a
	 * masked value in it would reach the partner as the placeholder instead of
	 * the value the call sent (REQ-PDM-001), so such a record is not replayed.
	 *
	 * @param mixed $value The stored request, or a part of it.
	 *
	 * @return bool True when a string in it holds the mask placeholder.
	 *
	 * @spec openspec/changes/archive/2026-11-20-call-log-personal-data-masking/specs/outbound-call-log/spec.md#requirement-personal-data-is-masked-before-a-body-is-logged-req-pdm-001
	 */
	public function holds(mixed $value): bool {
		if (is_string($value) === true) {
			return str_contains($value, PersonalDataFields::PLACEHOLDER);
		}

		if (is_array($value) === false) {
			return false;
		}

		foreach ($value as $item) {
			if ($this->holds(value: $item) === true) {
				return true;
			}
		}

		return false;
	}//end holds()

}//end class
