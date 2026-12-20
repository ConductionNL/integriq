<?php

/**
 * Reads the Jira and Tempo sources through the call engine.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

namespace OCA\Integriq\Service\JiraTempoSync;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use Throwable;

/**
 * A {@see SourceReader} over the call engine.
 *
 * The call engine brings the broker credential, the pace, the retry policy and
 * the circuit breaker. Every call withholds its bodies from the call log, so a
 * sync run records counts and outcomes, never Jira or Tempo field values.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class CallServiceSourceReader implements SourceReader, SourceWriter {
	/**
	 * Constructor.
	 *
	 * @param ConnectionStoreInterface $connectionStore Source lookup by slug.
	 * @param CallServiceInterface     $callService     The call engine.
	 */
	public function __construct(
		private readonly ConnectionStoreInterface $connectionStore,
		private readonly CallServiceInterface $callService,
	) {
	}//end __construct()

	/**
	 * GET one endpoint of a source.
	 *
	 * @param string               $slug     The source slug.
	 * @param string               $endpoint The path on the source.
	 * @param array<string, mixed> $query    The query parameters.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function get(string $slug, string $endpoint, array $query=[]): array {
		$source = $this->connectionStore->findSourceBySlug(slug: $slug);
		if ($source instanceof ObjectEntity === false) {
			return self::failed(error: sprintf('No source is configured under "%s".', $slug));
		}

		try {
			$callLog = $this->callService->call(
				source: $source,
				endpoint: $endpoint,
				method: 'GET',
				config: ['query' => $query],
				withholdBodies: true
			);
		} catch (Throwable $e) {
			return self::failed(error: $e->getMessage());
		}

		return self::answer(data: $callLog->getObject());
	}//end get()

	/**
	 * Send one call with a JSON body (the webhook registration only).
	 *
	 * @param string               $slug     The source slug.
	 * @param string               $endpoint The path on the source.
	 * @param string               $method   POST or DELETE.
	 * @param array<string, mixed> $body     The JSON body; empty sends none.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function send(string $slug, string $endpoint, string $method, array $body=[]): array {
		$source = $this->connectionStore->findSourceBySlug(slug: $slug);
		if ($source instanceof ObjectEntity === false) {
			return self::failed(error: sprintf('No source is configured under "%s".', $slug));
		}

		$config = [];
		if ($body !== []) {
			$config['json'] = $body;
		}

		try {
			$callLog = $this->callService->call(
				source: $source,
				endpoint: $endpoint,
				method: $method,
				config: $config,
				withholdBodies: true
			);
		} catch (Throwable $e) {
			return self::failed(error: $e->getMessage());
		}

		return self::answer(data: $callLog->getObject());
	}//end send()

	/**
	 * An answer for a call that was not made or did not finish.
	 *
	 * @param string $error What went wrong.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 */
	private static function failed(string $error): array {
		return ['status' => 0, 'body' => [], 'retryAfter' => null, 'error' => $error];
	}//end failed()

	/**
	 * The answer a call log holds.
	 *
	 * @param array<string, mixed> $data The call log's object.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public static function answer(array $data): array {
		$status = (int)($data['statusCode'] ?? 0);
		$body   = ($data['response']['body'] ?? null);
		if (is_string($body) === true) {
			$body = json_decode($body, true);
		}

		if (is_array($body) === false) {
			$body = [];
		}

		$error = '';
		if ($status < 200 || $status > 299) {
			$error = sprintf('The source answered HTTP %d.', $status);
		}

		return [
			'status'     => $status,
			'body'       => $body,
			'retryAfter' => self::retryAfter(headers: (array)($data['response']['headers'] ?? [])),
			'error'      => $error,
		];
	}//end answer()

	/**
	 * Seconds the source asked to wait, from a `Retry-After` header.
	 *
	 * @param array<string, mixed> $headers The response headers.
	 *
	 * @return integer|null Seconds, or null when the header is absent or a date.
	 */
	private static function retryAfter(array $headers): int|null {
		foreach ($headers as $name => $value) {
			if (strtolower((string)$name) !== 'retry-after') {
				continue;
			}

			if (is_array($value) === true) {
				$value = reset($value);
			}

			if (is_numeric($value) === true) {
				return max(0, (int)$value);
			}
		}

		return null;
	}//end retryAfter()
}//end class
