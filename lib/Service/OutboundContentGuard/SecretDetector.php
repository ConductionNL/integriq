<?php

/**
 * Secrets for the outbound content guard: provider tokens, password assignments,
 * connection strings, Basic-auth URLs, JWTs and high-entropy tokens.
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
 * Ported from jira-migration `scrubber/detectors.py` (`find_generic_secrets`), plus the
 * provider token shapes of gitleaks' default rule set that integriq's sources produce.
 * A password assignment redacts only its value; a placeholder value (`****`, `<pw>`,
 * `changeme`) is not a hit.
 *
 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-secrets-and-key-material-block-a-publish-req-ocg-002
 */
final class SecretDetector implements ContentDetector {
	/**
	 * Provider token shapes (gitleaks default rules), type suffix => pattern.
	 */
	private const PROVIDER_TOKENS = [
		'github'    => '/\b(?:gh[pousr]_[A-Za-z0-9]{36,255}|github_pat_[A-Za-z0-9_]{60,255})\b/',
		'gitlab'    => '/\bglpat-[A-Za-z0-9_-]{20}\b/',
		'aws'       => '/\b(?:A3T[A-Z0-9]|AKIA|ASIA|ABIA|ACCA)[A-Z0-9]{16}\b/',
		'slack'     => '/\bxox[baprs]-[A-Za-z0-9-]{10,72}\b/',
		'stripe'    => '/\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{10,99}\b/',
		'google'    => '/\bAIza[0-9A-Za-z_-]{35}\b/',
		'openai'    => '/\bsk-(?:proj-)?[A-Za-z0-9_-]{20,}T3BlbkFJ[A-Za-z0-9_-]{20,}\b/',
		'anthropic' => '/\bsk-ant-[A-Za-z0-9_-]{32,}\b/',
	];

	private const SECRET_WORDS = 'password|passwd|passwort|pwd|wachtwoord|ww|pass|secret|client[_ -]?secret|api[_ -]?key|apikey'
		.'|access[_ -]?key|auth[_ -]?token|token|pincode|pin';

	private const PLACEHOLDER = '/^(?:\*+|x+|\.+|<.*>|\{.*\}|\$\{?\w+\}?|%\w+%|null|none|true|false'
		.'|changeme|password|wachtwoord|secret|example|voorbeeld|redacted|\[redacted.*)$/i';

	private const CONNECTION_URL = '/\b(?:mysql|mariadb|postgres(?:ql)?|mongodb(?:\+srv)?|redis|rediss|amqps?|mssql|sqlserver|oracle'
		.'|jdbc:[a-z]+|ldaps?|smtps?|ftps?|sftp):\/\/[^\s"\'<>]+/i';

	private const CONNECTION_KV = '/\b(?:server|host|data source)\s*=[^;\n]{1,100};(?:[^;\n]{0,100};){0,6}?\s*(?:password|pwd)\s*=[^;\n]{1,100};?/i';

	private const BASIC_AUTH_URL = '/\bhttps?:\/\/[^\s\/:@"\'<>]{1,64}:[^\s\/@"\'<>]{1,128}@[^\s"\'<>]+/i';

	private const JWT = '/\beyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/';

	private const TOKEN = '/(?<![A-Za-z0-9+\/_=-])[A-Za-z0-9+\/_=-]{32,}(?![A-Za-z0-9+\/_=-])/';

	/**
	 * A detector.
	 *
	 * @param RegexHits $regex Turns pattern matches into hits.
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-secrets-and-key-material-block-a-publish-req-ocg-002
	 */
	public function __construct(
		private readonly RegexHits $regex=new RegexHits(),
	) {
	}//end __construct()

	/**
	 * The secrets in a text.
	 *
	 * @param string $text The outbound text.
	 *
	 * @return list<ContentHit>
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-secrets-and-key-material-block-a-publish-req-ocg-002
	 */
	public function find(string $text): array {
		$hits = [];
		foreach (self::PROVIDER_TOKENS as $provider => $pattern) {
			$hits[] = $this->regex->matches(pattern: $pattern, text: $text, type: 'secret:'.$provider);
		}

		$hits[] = $this->regex->matches(pattern: self::CONNECTION_URL, text: $text, type: 'connection_string');
		$hits[] = $this->regex->matches(pattern: self::CONNECTION_KV, text: $text, type: 'connection_string');
		$hits[] = $this->regex->matches(pattern: self::BASIC_AUTH_URL, text: $text, type: 'basic_auth_url');
		$hits[] = $this->regex->matches(pattern: self::JWT, text: $text, type: 'jwt');
		$hits[] = $this->assignments(text: $text);
		$hits[] = $this->regex->matches(pattern: self::TOKEN, text: $text, type: 'high_entropy_token', accept: self::looksLikeToken(...));

		return array_merge(...$hits);
	}//end find()

	/**
	 * `wachtwoord: hunter2`, `password=abc`: the value is the hit, a placeholder is not.
	 *
	 * @param string $text The outbound text.
	 *
	 * @return list<ContentHit>
	 */
	private function assignments(string $text): array {
		$pattern = '/\b(?:'.self::SECRET_WORDS.')\b\s*(?:is\s*)?[:=]\s*["\'`]?([^\s"\'`<>,;]{4,200})/i';

		$accept  = static fn (string $value): bool => preg_match(self::PLACEHOLDER, $value) !== 1;

		return $this->regex->matches(pattern: $pattern, text: $text, type: 'password', group: 1, accept: $accept);
	}//end assignments()

	/**
	 * A long single run of mixed case and digits with high entropy; not a hex digest,
	 * UUID, commit SHA, path or branch name.
	 *
	 * @param string $token The candidate.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-secrets-and-key-material-block-a-publish-req-ocg-002
	 */
	public static function looksLikeToken(string $token): bool {
		$core     = trim($token, '=');
		$segments = (array) preg_split('/[\/_.-]/', $core);
		if (strlen($core) < 32 || preg_match('/^[0-9a-fA-F-]+$/', $core) === 1 || max(array_map('strlen', $segments)) < 24) {
			return false;
		}

		$classes = (preg_match('/[a-z]/', $core) + preg_match('/[A-Z]/', $core) + preg_match('/\d/', $core));

		return $classes === 3 && self::entropy(value: $core) >= 4.2;
	}//end looksLikeToken()

	/**
	 * Shannon entropy in bits per character.
	 *
	 * @param string $value The string.
	 *
	 * @return float
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-secrets-and-key-material-block-a-publish-req-ocg-002
	 */
	public static function entropy(string $value): float {
		$length = strlen($value);
		$sum    = 0.0;
		if ($length === 0) {
			return $sum;
		}

		foreach (count_chars($value, 1) as $count) {
			$sum -= ($count / $length) * log(($count / $length), 2);
		}

		return $sum;
	}//end entropy()
}//end class
