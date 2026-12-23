<?php

/**
 * Stub for OCA\OpenRegister\Service\Flow\FlowEntityReadRequest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Flow;

/**
 * One read of one entity.
 */
final class FlowEntityReadRequest {
	/**
	 * Constructor.
	 *
	 * @param string $entityType The entity type, like `integriq.source`.
	 * @param string $reference  The entity's reference.
	 * @param string $actor      The account the run acts as.
	 */
	public function __construct(
		public readonly string $entityType,
		public readonly string $reference,
		public readonly string $actor,
	) {
	}
}
