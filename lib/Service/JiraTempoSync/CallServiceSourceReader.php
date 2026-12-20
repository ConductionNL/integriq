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
	 * @param string               $slug    The source slug (jira-cloud, tempo-cloud).
	 * @param array<string, mixed> $request `endpoint` (the path on the source) and optionally `query` (the query parameters).
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function get(string $slug, array $request): array {
		$config = ['query' => (array) ($request['query'] ?? [])];
		return $this->call(slug: $slug, request: ['endpoint' => (string) $request['endpoint'], 'method' => 'GET', 'config' => $config]);
	}//end get()

	/**
	 * Send one call with a JSON body (the webhook registration only).
	 *
	 * @param string               $slug    The source slug (jira-cloud).
	 * @param array<string, mixed> $request `endpoint` (the path on the source), `method` (POST, GET, PATCH or DELETE)
	 *                                      and optionally `body` (the JSON body; empty sends none).
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function send(string $slug, array $request): array {
		$config = [];
		if (($request['body'] ?? []) !== []) {
			$config['json'] = $request['body'];
		}

		$call = ['endpoint' => (string) $request['endpoint'], 'method' => (string) $request['method'], 'config' => $config];
		return $this->call(slug: $slug, request: $call);
	}//end send()

	/**
	 * One call on the source a slug names, its bodies withheld from the call log.
	 *
	 * @param string                                                          $slug    The source slug.
	 * @param array{endpoint: string, method: string, config: array<string, mixed>} $request The call.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 */
	private function call(string $slug, array $request): array {
		$source = $this->connectionStore->findSourceBySlug(slug: $slug);
		if ($source instanceof ObjectEntity === false) {
			return self::failed(error: sprintf('No source is configured under "%s".', $slug));
		}

		return $this->attempt(source: $source, request: $request);
	}//end call()

	/**
	 * Make the call; an exception becomes a failed answer.
	 *
	 * @param ObjectEntity                                                    $source  The source.
	 * @param array{endpoint: string, method: string, config: array<string, mixed>} $request The call.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 */
	private function attempt(ObjectEntity $source, array $request): array {
		try {
			$callLog = $this->callService->call(
				source: $source,
				endpoint: $request['endpoint'],
				method: $request['method'],
				config: $request['config'],
				withholdBodies: true
			);
		} catch (Throwable $e) {
			return self::failed(error: $e->getMessage());
		}

		return self::answer(data: $callLog->getObject());
	}//end attempt()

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
		$error  = '';
		if ($status < 200 || $status > 299) {
			$error = sprintf('The source answered HTTP %d.', $status);
		}

		return [
			'status'     => $status,
			'body'       => self::bodyOf(data: $data),
			'retryAfter' => self::retryAfter(headers: (array)($data['response']['headers'] ?? [])),
			'error'      => $error,
		];
	}//end answer()

	/**
	 * The decoded response body of a call log; [] when it holds no JSON object or list.
	 *
	 * @param array<string, mixed> $data The call log's object.
	 *
	 * @return array<mixed> The body.
	 */
	private static function bodyOf(array $data): array {
		$body = ($data['response']['body'] ?? null);
		if (is_string($body) === true) {
			$body = json_decode($body, true);
		}

		if (is_array($body) === false) {
			return [];
		}

		return $body;
	}//end bodyOf()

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
