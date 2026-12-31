<?php

/**
 * What one detector pattern looks for: the pattern, the finding type, the group and a check.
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

use Closure;

/**
 * A value object, so a detector names its pattern once and RegexHits takes one argument
 * besides the text.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class MatchRule {
	/**
	 * A rule.
	 *
	 * @param string       $pattern The PCRE pattern.
	 * @param string       $type    The finding type of every hit.
	 * @param integer      $group   The group whose span is the hit.
	 * @param Closure|null $accept  Keeps a match when it returns true for its Candidate.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function __construct(
		public readonly string $pattern,
		public readonly string $type,
		public readonly int $group=0,
		public readonly ?Closure $accept=null,
	) {
	}//end __construct()

	/**
	 * Whether a match is kept.
	 *
	 * @param Candidate $candidate The match.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function keeps(Candidate $candidate): bool {
		return $this->accept === null || ($this->accept)($candidate) === true;
	}//end keeps()
}//end class
