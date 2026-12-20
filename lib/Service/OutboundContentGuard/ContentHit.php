<?php

/**
 * One match of the outbound content guard: a type and a span, never the value.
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
 * A span over the checked text. The matched value is not kept: the guard turns the span
 * into `[REDACTED:<type>]` and a fingerprint.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class ContentHit {
	/**
	 * A hit of one type over [start, end).
	 *
	 * @param string  $type  The finding type, e.g. `bsn` or `private_key`.
	 * @param integer $start The byte offset where the match starts.
	 * @param integer $end   The byte offset just after the match.
	 */
	public function __construct(
		public readonly string $type,
		public readonly int $start,
		public readonly int $end,
	) {
	}//end __construct()
}//end class
