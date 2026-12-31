<?php

/**
 * One regular-expression match, in the text it was found in, for a context check.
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
 * The matched value, where it starts, and the whole text, with the context windows the
 * detectors' checks read. The value stays in memory; nothing here logs or stores it.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class Candidate {
	/**
	 * A candidate.
	 *
	 * @param string  $value The matched text.
	 * @param integer $at    The byte offset where it starts.
	 * @param string  $text  The whole outbound text.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function __construct(
		public readonly string $value,
		public readonly int $at,
		public readonly string $text,
	) {
	}//end __construct()

	/**
	 * The byte offset just after the match.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function end(): int {
		return ($this->at + strlen($this->value));
	}//end end()

	/**
	 * Up to `$length` characters before the match, lower-cased.
	 *
	 * @param integer $length How far back to read.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function before(int $length): string {
		return strtolower(substr($this->text, max(0, ($this->at - $length)), min($length, $this->at)));
	}//end before()

	/**
	 * Up to `$length` characters after the match, as written.
	 *
	 * @param integer $length How far ahead to read.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function after(int $length): string {
		return substr($this->text, $this->end(), $length);
	}//end after()

	/**
	 * The whitespace-delimited token the match sits in.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function token(): string {
		$before = substr($this->text, 0, $this->at);
		$left   = (max((int) strrpos($before, ' '), (int) strrpos($before, "\n")) + 1);
		if (strrpos($before, ' ') === false && strrpos($before, "\n") === false) {
			$left = 0;
		}

		$right = strcspn($this->text, " \n", $this->end());

		return substr($this->text, $left, ($this->end() + $right - $left));
	}//end token()
}//end class
