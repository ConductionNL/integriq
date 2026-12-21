<?php

/**
 * What one read of an incremental synchronization saw, for its cursor.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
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
 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

/**
 * The cursor key, the highest cursor value read, and whether the read reached its end without failing.
 */
final class CursorRead {

	/**
	 * Describe the read.
	 *
	 * @param string      $key       The cursor key, '' for the synchronization's own cursor.
	 * @param string|null $watermark The highest `cursorField` value read, or null when none was read.
	 * @param bool        $complete  Whether the read reached the source's last page.
	 * @param bool        $failed    Whether a page of the read failed or stopped short for another reason.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function __construct(
		public readonly string $key,
		public readonly ?string $watermark,
		public readonly bool $complete,
		public readonly bool $failed,
	) {
	}//end __construct()
}//end class
