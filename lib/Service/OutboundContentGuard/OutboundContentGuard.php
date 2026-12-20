<?php

/**
 * The outbound content guard: every text integriq publishes outside the instance passes it.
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

use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Runs the secret, key-material, personal-data and denylist detectors, merges overlapping
 * hits, replaces each with `[REDACTED:<type>]` and fingerprints it with an HMAC keyed on the
 * instance secret. The log line names types and fingerprints only, never a value.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
class OutboundContentGuard {
	/**
	 * The hex length of a fingerprint.
	 */
	private const FINGERPRINT_LENGTH = 16;

	/**
	 * The detectors, in order.
	 *
	 * @var list<ContentDetector>
	 */
	private readonly array $detectors;

	/**
	 * A guard with the standard detectors and the register's denylist.
	 *
	 * @param DenylistSource  $denylist The administrator's denylist.
	 * @param IConfig         $config   For the instance secret that keys the fingerprints.
	 * @param LoggerInterface $logger   Where a blocked check is logged, by type and fingerprint.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
	 */
	public function __construct(
		DenylistSource $denylist,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
	) {
		$this->detectors = [new KeyMaterialDetector(), new SecretDetector(), new PersonalDataDetector(), new DenylistDetector(source: $denylist)];
	}//end __construct()

	/**
	 * Check one outbound text.
	 *
	 * @param string $text    The text that would leave the instance.
	 * @param string $context What it is, for the log line (e.g. `case <uuid> body`); never content.
	 *
	 * @return GuardVerdict
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
	 */
	public function check(string $text, string $context=''): GuardVerdict {
		$hits = [];
		foreach ($this->detectors as $detector) {
			$hits[] = $detector->find($text);
		}

		$verdict = $this->redact(text: $text, hits: self::merge(hits: array_merge(...$hits)));
		if ($verdict->blocked() === true) {
			$fingerprints = array_column($verdict->findings, 'fingerprint');
			$this->logger->warning(
				'Outbound content guard blocked {context}: {counts}',
				['app' => 'integriq', 'context' => $context, 'counts' => json_encode($verdict->countsByType()), 'fingerprints' => $fingerprints]
			);
		}

		return $verdict;
	}//end check()

	/**
	 * Overlapping hits merged into one span; the first-starting (then the longest) names it.
	 *
	 * @param list<ContentHit> $hits The hits of all detectors.
	 *
	 * @return list<ContentHit>
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
	 */
	public static function merge(array $hits): array {
		usort($hits, static fn (ContentHit $a, ContentHit $b): int => [$a->start, $b->end] <=> [$b->start, $a->end]);
		$merged = [];
		foreach ($hits as $hit) {
			$last = end($merged);
			if ($last instanceof ContentHit && $hit->start < $last->end) {
				$merged[(count($merged) - 1)] = new ContentHit(type: $last->type, start: $last->start, end: max($last->end, $hit->end));
				continue;
			}

			$merged[] = $hit;
		}

		return $merged;
	}//end merge()

	/**
	 * The text with the spans replaced, back to front so offsets hold.
	 *
	 * @param string           $text The text.
	 * @param list<ContentHit> $hits Merged, sorted hits.
	 *
	 * @return GuardVerdict
	 */
	private function redact(string $text, array $hits): GuardVerdict {
		$findings = [];
		foreach (array_reverse($hits) as $hit) {
			$value      = substr($text, $hit->start, ($hit->end - $hit->start));
			$findings[] = ['type' => $hit->type, 'fingerprint' => $this->fingerprint(value: $value)];
			$text       = substr_replace($text, '[REDACTED:'.$hit->type.']', $hit->start, ($hit->end - $hit->start));
		}

		return new GuardVerdict(redacted: $text, findings: array_reverse($findings));
	}//end redact()

	/**
	 * A stable, instance-keyed fingerprint: the same value gives the same fingerprint here
	 * and an unrelated one on another instance.
	 *
	 * @param string $value The matched value.
	 *
	 * @return string
	 */
	private function fingerprint(string $value): string {
		$key = $this->config->getSystemValueString('secret', 'integriq-outbound-content-guard');

		return substr(hash_hmac('sha256', $value, $key), 0, self::FINGERPRINT_LENGTH);
	}//end fingerprint()
}//end class
