<?php

/**
 * The verdict of the outbound content guard on one text.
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
 * Blocked when there is at least one finding. Carries the proposed redacted text and,
 * per finding, only its type and a fingerprint: never the matched value.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
 */
final class GuardVerdict {
	/**
	 * A verdict.
	 *
	 * @param string                                          $redacted The text with every hit replaced by `[REDACTED:<type>]`.
	 * @param list<array{type: string, fingerprint: string}> $findings One entry per redacted span.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
	 */
	public function __construct(
		public readonly string $redacted,
		public readonly array $findings,
	) {
	}//end __construct()

	/**
	 * Whether the publish must stop and go to review.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
	 */
	public function blocked(): bool {
		return $this->findings !== [];
	}//end blocked()

	/**
	 * How many findings there are per type, for a log line or the review screen.
	 *
	 * @return array<string, int>
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
	 */
	public function countsByType(): array {
		return array_count_values(array_column($this->findings, 'type'));
	}//end countsByType()
}//end class
