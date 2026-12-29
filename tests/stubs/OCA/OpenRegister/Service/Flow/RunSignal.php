<?php

/**
 * Stub for OCA\OpenRegister\Service\Flow\RunSignal.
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

final class RunSignal {
	public function __construct(
		public readonly array $payload,
		public readonly ?string $actorUid,
		public readonly ?string $nodeId = null,
	) {
	}//end __construct()

	public function actor(): ?string {
		if ($this->actorUid === null || trim($this->actorUid) === '') {
			return null;
		}

		return trim($this->actorUid);
	}//end actor()
}//end class
