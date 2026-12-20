<?php

/**
 * A scripted source for the pager tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\SourceReader;
use OCA\Integriq\Service\JiraTempoSync\SourceWriter;

/**
 * Answers each GET with the next scripted answer and records the queries.
 */
final class ScriptedSourceReader implements SourceReader, SourceWriter {
	/**
	 * The calls made: slug, endpoint and query.
	 *
	 * @var list<array{slug: string, endpoint: string, query: array<string, mixed>}>
	 */
	public array $calls = [];

	/**
	 * Constructor.
	 *
	 * @param list<array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string}> $answers The answers, in order.
	 */
	public function __construct(private array $answers) {
	}//end __construct()

	/**
	 * An OK answer.
	 *
	 * @param array<string, mixed> $body The body.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 */
	public static function ok(array $body): array {
		return ['status' => 200, 'body' => $body, 'retryAfter' => null, 'error' => ''];
	}//end ok()

	/**
	 * Return the next answer.
	 *
	 * @param string               $slug    The source slug (jira-cloud, tempo-cloud).
	 * @param array<string, mixed> $request `endpoint` (the path on the source) and optionally `query` (the query parameters).
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 */
	public function get(string $slug, array $request): array {
		$this->calls[] = ['slug' => $slug, 'endpoint' => $request['endpoint'], 'query' => ($request['query'] ?? [])];

		return (array_shift($this->answers) ?? self::ok(body: []));
	}//end get()

	/**
	 * Record one write and answer the next scripted answer.
	 *
	 * @param string               $slug    The source slug (jira-cloud).
	 * @param array<string, mixed> $request `endpoint` (the path on the source), `method` (POST, GET, PATCH or DELETE)
	 *                                      and optionally `body` (the JSON body; empty sends none).
	 *
	 * @return array<string, mixed> The answer.
	 */
	public function send(string $slug, array $request): array {
		$this->calls[] = ['slug' => $slug, 'endpoint' => $request['endpoint'], 'method' => $request['method'], 'body' => ($request['body'] ?? [])];

		return (array_shift($this->answers) ?? self::ok(body: []));
	}//end send()
}//end class
