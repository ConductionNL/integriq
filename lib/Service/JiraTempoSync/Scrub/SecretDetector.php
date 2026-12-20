<?php

/**
 * Generic secret detector of the private-mode scrub stage.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync\Scrub
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync\Scrub;

/**
 * A port of jira-migration `scrubber/detectors.py` `find_generic_secrets`.
 *
 * Connection strings (URL and key=value form), basic-auth URLs, JWTs, password
 * and token assignments ("wachtwoord: ...", the value is the span, placeholders
 * skipped) and high-entropy tokens (one long mixed-case run with digits, not a
 * hex digest, entropy at least 4.2 bits). The importer's optional gitleaks pass
 * is not part of this port. Returns spans only, as byte offsets.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class SecretDetector {
	/**
	 * Whole-match patterns and the span type they give.
	 */
	private const PATTERNS = [
		'connection_string' => [
			'~\b(?:mysql|mariadb|postgres(?:ql)?|mongodb(?:\+srv)?|redis|rediss|amqps?|mssql|sqlserver|oracle|'
				. 'jdbc:[a-z]+|ldaps?|smtps?|ftps?|sftp)://[^\s"\'<>]+~i',
			'~\b(?:server|host|data source)\s*=[^;\n]{1,100};(?:[^;\n]{0,100};){0,6}?\s*(?:password|pwd)\s*=[^;\n]{1,100};?~i',
		],
		'basic_auth_url'    => ['~\bhttps?://[^\s/:@"\'<>]{1,64}:[^\s/@"\'<>]{1,128}@[^\s"\'<>]+~i'],
		'jwt'               => ['~\beyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}~'],
	];

	/**
	 * A secret word, an optional "is", a colon or equals sign, and the value.
	 */
	private const ASSIGNMENT = '~\b(?:password|passwd|passwort|pwd|wachtwoord|ww|pass|secret|client[_ -]?secret|'
		. 'api[_ -]?key|apikey|access[_ -]?key|auth[_ -]?token|token|pincode|pin)\b\s*(?:is\s*)?[:=]\s*["\'`]?([^\s"\'`<>,;]{4,200})~i';

	/**
	 * Values that are not a secret.
	 */
	private const PLACEHOLDER = '~^(?:\*+|x+|\.+|<.*>|\{.*\}|\$\{?\w+\}?|%\w+%|null|none|true|false|'
		. 'changeme|password|wachtwoord|secret|example|voorbeeld|redacted|\[redacted.*)$~i';

	/**
	 * Every secret span in a text.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function find(string $text): array {
		return [...$this->patterned(text: $text), ...$this->assignments(text: $text), ...$this->tokens(text: $text)];
	}//end find()

	/**
	 * The spans of the known secret patterns.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 */
	private function patterned(string $text): array {
		$hits = [];
		foreach (self::PATTERNS as $type => $patterns) {
			foreach ($patterns as $pattern) {
				array_push($hits, ...$this->spans(rule: [$type, $pattern], text: $text));
			}
		}

		return $hits;
	}//end patterned()

	/**
	 * The values of password assignments that are not placeholders.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 */
	private function assignments(string $text): array {
		preg_match_all(self::ASSIGNMENT, $text, $found, PREG_OFFSET_CAPTURE);
		$hits = [];
		foreach ($found[1] as [$value, $start]) {
			if (preg_match(self::PLACEHOLDER, $value) !== 1) {
				$hits[] = ['type' => 'password', 'start' => $start, 'end' => ($start + strlen($value))];
			}
		}

		return $hits;
	}//end assignments()

	/**
	 * The long runs that look like a high-entropy token.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 */
	private function tokens(string $text): array {
		$tokens = '~(?<![A-Za-z0-9+/_=-])[A-Za-z0-9+/_=-]{32,}(?![A-Za-z0-9+/_=-])~';

		return array_values(
			array_filter(
				$this->spans(rule: ['high_entropy_token', $tokens], text: $text),
				fn (array $hit): bool => $this->looksLikeToken(token: substr($text, $hit['start'], ($hit['end'] - $hit['start'])))
			)
		);
	}//end tokens()

	/**
	 * Shannon entropy in bits per character.
	 *
	 * @param string $value The value.
	 *
	 * @return float The entropy.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function entropy(string $value): float {
		$length = strlen($value);
		$bits   = 0.0;
		foreach (count_chars($value, 1) as $count) {
			$share = ($count / $length);
			$bits -= ($share * log($share, 2));
		}

		return $bits;
	}//end entropy()

	/**
	 * The importer's `_looks_like_token`.
	 *
	 * @param string $token The candidate.
	 *
	 * @return bool A token.
	 */
	private function looksLikeToken(string $token): bool {
		$core = trim($token, '=');
		if (strlen($core) < 32 || preg_match('/^[0-9a-fA-F-]+$/', $core) === 1) {
			return false;
		}

		$longest = max(array_map('strlen', (array)preg_split('~[/_.-]~', $core)));
		$classes = (int)(preg_match('/[a-z]/', $core) === 1) + (int)(preg_match('/[A-Z]/', $core) === 1) + (int)(preg_match('/\d/', $core) === 1);

		return $longest >= 24 && $classes === 3 && $this->entropy(value: $core) >= 4.2;
	}//end looksLikeToken()

	/**
	 * The whole-match spans of a pattern.
	 *
	 * @param array{0: string, 1: string} $rule The span type and the pattern.
	 * @param string                     $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 */
	private function spans(array $rule, string $text): array {
		preg_match_all($rule[1], $text, $found, PREG_OFFSET_CAPTURE);
		$hits = [];
		foreach ($found[0] as [$value, $start]) {
			$hits[] = ['type' => $rule[0], 'start' => $start, 'end' => ($start + strlen($value))];
		}

		return $hits;
	}//end spans()
}//end class
