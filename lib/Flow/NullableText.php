<?php

/**
 * Integriq NullableText.
 *
 * Turns an empty string into null, so an unset value is stored as absent rather than blank.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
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
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

/**
 * Turns an empty string into null, so an unset value is stored as absent rather than blank.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
final class NullableText {

	/**
	 * Null for an empty string, the value otherwise.
	 *
	 * @param string $value The value.
	 *
	 * @return string|null The value, or null when empty.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function nullIfEmpty(string $value): ?string {
		if ($value === '') {
			return null;
		}

		return $value;
	}//end nullIfEmpty()

}//end class
