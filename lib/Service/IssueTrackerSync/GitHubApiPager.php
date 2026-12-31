<?php

/**
 * Reads pages from GitHub's REST API with an installation token, following only same-origin next links.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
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

namespace OCA\Integriq\Service\IssueTrackerSync;

use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Design D4 of issue-tracker-sync: one GET per page with a fresh installation token, the next page
 * from the `Link` header, and never a next page off the API origin (REQ-ITS-002).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 */
final class GitHubApiPager {
	/**
	 * GitHub's REST API version header value.
	 */
	private const API_VERSION = '2022-11-28';

	/**
	 * The provider of an installation token, called once per request.
	 *
	 * @var callable(): string
	 */
	private $tokenProvider;

	/**
	 * Why the budget paused the run, kept for the exception of the next call.
	 *
	 * @var string|null
	 */
	private ?string $pauseReason = null;

	/**
	 * Constructor.
	 *
	 * @param ClientInterface    $client        The HTTP client.
	 * @param callable(): string $tokenProvider Returns a GitHub App installation token.
	 * @param string             $apiBase       The API root.
	 * @param RequestBudget|null $budget        The request budget; null calls without a floor.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function __construct(
		private readonly ClientInterface $client,
		callable $tokenProvider,
		private readonly string $apiBase,
		private readonly ?RequestBudget $budget=null,
	) {
		$this->tokenProvider = $tokenProvider;
	}//end __construct()

	/**
	 * GET one page and the URL of the next one.
	 *
	 * @param string $url The page URL.
	 *
	 * @return array{0: array<mixed>, 1: string|null} The decoded body and the next page's URL, or null.
	 *
	 * @throws RequestBudgetPaused When an earlier answer took the budget under its floor and the reset has not passed.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function getPage(string $url): array {
		$response = $this->call(url: $url, options: []);

		return [self::decode(response: $response), $this->nextLink(link: $response->getHeaderLine('Link'))];
	}//end getPage()

	/**
	 * Send one write (PATCH or POST) with a JSON body under the same token and budget as a read.
	 *
	 * @param string                                       $url     The API URL.
	 * @param array{method: string, json: array<mixed>}    $request The HTTP method and the JSON body.
	 *
	 * @return array<mixed> The decoded answer.
	 *
	 * @throws RequestBudgetPaused When an earlier answer took the budget under its floor and the reset has not passed.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function send(string $url, array $request): array {
		return self::decode(response: $this->call(url: $url, options: $request));
	}//end send()

	/**
	 * One request after the budget check; the answer's rate-limit headers feed the budget.
	 *
	 * @param string               $url     The API URL.
	 * @param array<string, mixed> $options Extra Guzzle options, plus `method` (default GET).
	 *
	 * @return ResponseInterface The answer.
	 *
	 * @throws RequestBudgetPaused When the budget is under its floor.
	 */
	private function call(string $url, array $options): ResponseInterface {
		if ($this->budget !== null && $this->budget->mayCall(now: time()) === false) {
			throw new RequestBudgetPaused(message: (string) $this->pauseReason);
		}

		$method = (string) ($options['method'] ?? 'GET');
		unset($options['method']);
		$response          = $this->client->request($method, $url, ['headers' => $this->headers()] + $options);
		$this->pauseReason = $this->budget?->observe(headers: $response->getHeaders()) ?? $this->pauseReason;

		return $response;
	}//end call()

	/**
	 * The JSON body as an array; anything else is an empty array.
	 *
	 * @param ResponseInterface $response The answer.
	 *
	 * @return array<mixed> The decoded body.
	 */
	private static function decode(ResponseInterface $response): array {
		$text = (string) $response->getBody();
		if ($text === '') {
			return [];
		}

		$decoded = json_decode(json: $text, associative: true, flags: JSON_THROW_ON_ERROR);
		if (is_array(value: $decoded) === false) {
			return [];
		}

		return $decoded;
	}//end decode()

	/**
	 * The request headers, with a fresh installation token.
	 *
	 * @return array<string, string> The headers.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	private function headers(): array {
		return [
			'Accept'               => 'application/vnd.github+json',
			'Authorization'        => 'Bearer '.($this->tokenProvider)(),
			'X-GitHub-Api-Version' => self::API_VERSION,
		];
	}//end headers()

	/**
	 * The next page's URL from a `Link` header, only when it stays on the API origin.
	 *
	 * @param string $link The `Link` header.
	 *
	 * @return string|null The URL, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	private function nextLink(string $link): ?string {
		$match = [];
		if (preg_match(pattern: '/<([^>]+)>;\s*rel="next"/', subject: $link, matches: $match) !== 1) {
			return null;
		}

		return $this->onApiOrigin(url: $match[1]);
	}//end nextLink()

	/**
	 * A next-page URL only when it stays on the API's own origin, so a tampered `Link` header
	 * cannot send the installation token to another host.
	 *
	 * @param string $url The URL from the `Link` header.
	 *
	 * @return string|null The URL, or null when it leaves the API origin.
	 *
	 * @psalm-taint-escape ssrf
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	private function onApiOrigin(string $url): ?string {
		$origin = $this->origin(url: $url);
		if ($origin === null || $origin !== $this->origin(url: $this->apiBase)) {
			return null;
		}

		return $url;
	}//end onApiOrigin()

	/**
	 * The https origin of a URL, or null when it is not https or carries credentials.
	 *
	 * @param string $url The URL.
	 *
	 * @return string|null scheme://host:port in lower case, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	private function origin(string $url): ?string {
		$parts = parse_url(url: $url);
		if (is_array(value: $parts) === false || isset($parts['user']) === true) {
			return null;
		}

		if (strtolower(string: (string) ($parts['scheme'] ?? '')) !== 'https') {
			return null;
		}

		return 'https://'.strtolower(string: (string) ($parts['host'] ?? '')).':'.(string) ($parts['port'] ?? '443');
	}//end origin()
}//end class
