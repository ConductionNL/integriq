<?php

/**
 * Follows the pages of one source-call response: offset, page number, body token, Link header or next link.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-source-call-reads-every-page-of-its-answer-req-fng-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use Closure;
use OCA\Integriq\Service\Call\SourceRelativeUrl;
use OCA\Integriq\Service\Synchronization\PageNavigation;
use OCP\IL10N;
use UnexpectedValueException;

/**
 * The `paginate` block of a source-call step.
 *
 * The first page is the step's own call; every next page is asked for the
 * same way, through the same source, and checked against the source location
 * before it is sent. The entries of every page (at `resultsPath`) are joined
 * into the first page's body at the same place, so the steps after it read
 * one list whether the answer had one page or fifty. A failed page fails the
 * step like a failed first call; a read cut off by `maxPages` or by a next
 * link on another origin is marked incomplete in `pagination`.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) PageNavigation, SourceRelativeUrl, FlowTemplate and FlowConfigGuard are the
 *   stateless paging and guard helpers the synchronization engine uses too.
 */
final class SourceCallPager {

	/**
	 * The paging modes.
	 *
	 * @var list<string>
	 */
	public const MODES = ['offset', 'page', 'bodyToken', 'linkHeader', 'nextLink'];

	/**
	 * The most pages one call follows unless the step says otherwise.
	 *
	 * @var int
	 */
	public const DEFAULT_MAX_PAGES = 100;

	/**
	 * Describe the pager.
	 *
	 * @param IL10N $l10n Translations.
	 */
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Refuse a `paginate` block this pager cannot follow.
	 *
	 * @param mixed $paginate The step's `paginate` value.
	 * @param IL10N $l10n     Translations.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the block is unusable.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-source-call-reads-every-page-of-its-answer-req-fng-003
	 */
	public static function assertConfig(mixed $paginate, IL10N $l10n): void {
		if (is_array($paginate) === false || in_array(($paginate['mode'] ?? null), self::MODES, true) === false) {
			throw new UnexpectedValueException(
				$l10n->t('The "paginate" field needs a "mode": offset, page, bodyToken, linkHeader or nextLink.')
			);
		}

		self::assertSizes(paginate: $paginate, l10n: $l10n);
	}//end assertConfig()

	/**
	 * Refuse a `maxPages` or `pageSize` that is not a whole number of at least 1.
	 *
	 * @param array<string, mixed> $paginate The step's `paginate` block.
	 * @param IL10N                $l10n     Translations.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When a size is unusable.
	 */
	private static function assertSizes(array $paginate, IL10N $l10n): void {
		foreach (['maxPages', 'pageSize'] as $key) {
			if (array_key_exists($key, $paginate) === true && (is_int($paginate[$key]) === false || $paginate[$key] < 1)) {
				throw new UnexpectedValueException($l10n->t('The paginate "%1$s" must be a whole number of at least 1.', [$key]));
			}
		}
	}//end assertSizes()

	/**
	 * Follow the pages after the first and join their entries into the first page's body.
	 *
	 * @param array<string, mixed> $paginate The step's `paginate` block.
	 * @param array<string, mixed> $first    The first call's result (status, headers, body...).
	 * @param array<string, mixed> $request  The first call's endpoint, request config and the source location.
	 * @param Closure              $fetch    fn (string $endpoint, array $config): array, one more call's result.
	 *
	 * @return array<string, mixed> The first result, its body holding every page's entries, with `pagination`.
	 *
	 * @throws FlowNodeException When a next page fails.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-source-call-reads-every-page-of-its-answer-req-fng-003
	 */
	public function follow(array $paginate, array $first, array $request, Closure $fetch): array {
		$maxPages = (int)($paginate['maxPages'] ?? self::DEFAULT_MAX_PAGES);
		$resultsPath = trim((string)($paginate['resultsPath'] ?? ''));
		$entries = $this->entriesOf(body: ($first['body'] ?? null), resultsPath: $resultsPath);
		$state = ['pages' => 1, 'complete' => true, 'failureReason' => null, 'seen' => [$this->fingerprint(request: $request)]];

		$page = $first;
		$pageEntries = $entries;
		while (($next = $this->nextRequest(paginate: $paginate, page: $page, entries: $pageEntries, request: $request)) !== null) {

			$stop = $this->stopReason(next: $next, state: $state, maxPages: $maxPages);
			if ($stop !== null) {
				$state = array_merge($state, ['complete' => false, 'failureReason' => $stop]);
				break;
			}

			FlowConfigGuard::assertEndpointContained(endpoint: $next['endpoint'], l10n: $this->l10n, rendered: true);
			$page = $fetch($next['endpoint'], $next['config']);
			$pageEntries = $this->entriesOf(body: ($page['body'] ?? null), resultsPath: $resultsPath);
			$entries = array_merge($entries, $pageEntries);
			$state['pages']++;
			$state['seen'][] = $this->fingerprint(request: $next);
			$request = $next + ['location' => $request['location']];
		}//end while

		return $this->joined(first: $first, resultsPath: $resultsPath, entries: $entries, state: $state);
	}//end follow()

	/**
	 * The first result with every page's entries in its body and the paging outcome.
	 *
	 * @param array<string, mixed> $first       The first call's result.
	 * @param string               $resultsPath The path of the entries inside the body.
	 * @param array<int, mixed>    $entries     Every followed page's entries.
	 * @param array<string, mixed> $state       The paging state: pages, complete, failureReason.
	 *
	 * @return array<string, mixed> The joined result, with `pagination`.
	 */
	private function joined(array $first, string $resultsPath, array $entries, array $state): array {
		$first['body'] = $this->withEntries(body: ($first['body'] ?? null), resultsPath: $resultsPath, entries: $entries);
		$first['pagination'] = [
			'pages' => $state['pages'],
			'entries' => count($entries),
			'complete' => $state['complete'],
			'failureReason' => $state['failureReason'],
		];

		return $first;
	}//end joined()

	/**
	 * Why the next page is not followed: a refusal, a repeated request or the page cap.
	 *
	 * @param array<string, mixed>|string $next     The next request, or the reason it is not followed.
	 * @param array<string, mixed>        $state    The paging state: pages and the fingerprints seen.
	 * @param int                         $maxPages The page cap.
	 *
	 * @return string|null The failure reason, or null when the page is followed.
	 */
	private function stopReason(array|string $next, array $state, int $maxPages): ?string {
		if (is_string($next) === true) {
			return $next;
		}

		if (in_array($this->fingerprint(request: $next), $state['seen'], true) === true) {
			return 'repeated_page';
		}

		if ($state['pages'] >= $maxPages) {
			return 'max_pages_reached';
		}

		return null;
	}//end stopReason()

	/**
	 * The request of the page after this one, null after the last page, or why a next page is not followed.
	 *
	 * @param array<string, mixed> $paginate The step's `paginate` block.
	 * @param array<string, mixed> $page     This page's result.
	 * @param array<int, mixed>    $entries  This page's entries.
	 * @param array<string, mixed> $request  This page's endpoint, request config and the source location.
	 *
	 * @return array{endpoint: string, config: array<string, mixed>}|string|null
	 */
	private function nextRequest(array $paginate, array $page, array $entries, array $request): array|string|null {
		if ($entries === [] && in_array($paginate['mode'], ['offset', 'page'], true) === true) {
			return null;
		}

		$body = $page['body'] ?? null;
		if (is_array($body) === false) {
			$body = [];
		}

		return match ($paginate['mode']) {
			'offset' => $this->nextOffset(paginate: $paginate, body: $body, entries: $entries, request: $request),
			'page' => $this->nextPageNumber(paginate: $paginate, entries: $entries, request: $request),
			'bodyToken' => $this->nextToken(paginate: $paginate, body: $body, request: $request),
			'linkHeader' => $this->nextLink(link: PageNavigation::linkHeaderNext(headers: (array)($page['headers'] ?? [])), request: $request),
			default => $this->nextLink(link: PageNavigation::nextLinkInBody(body: $body, sourceConfig: $paginate), request: $request),
		};
	}//end nextRequest()

	/**
	 * Offset paging: the offset moves on by the entries read, until a short page or the announced total.
	 *
	 * @param array<string, mixed> $paginate `offsetParam` (default `offset`), `pageSize`, `totalPath`.
	 * @param array<string, mixed> $body     This page's body.
	 * @param array<int, mixed>    $entries  This page's entries.
	 * @param array<string, mixed> $request  This page's request.
	 *
	 * @return array{endpoint: string, config: array<string, mixed>}|null
	 */
	private function nextOffset(array $paginate, array $body, array $entries, array $request): ?array {
		$param = trim((string)($paginate['offsetParam'] ?? 'offset'));
		$offset = ((int)(((array)($request['config']['query'] ?? []))[$param] ?? 0) + count($entries));
		if ($this->isShortPage(paginate: $paginate, entries: $entries) === true) {
			return null;
		}

		$totalPath = trim((string)($paginate['totalPath'] ?? ''));
		$total = FlowTemplate::lookup(path: $totalPath, json: $body);
		if ($totalPath !== '' && is_numeric($total) === true && $offset >= (int)$total) {
			return null;
		}

		return $this->withQuery(request: $request, param: $param, value: $offset);
	}//end nextOffset()

	/**
	 * Page-number paging: the next number, until an empty or short page.
	 *
	 * @param array<string, mixed> $paginate `pageParam` (default `page`), `pageSize`.
	 * @param array<int, mixed>    $entries  This page's entries.
	 * @param array<string, mixed> $request  This page's request.
	 *
	 * @return array{endpoint: string, config: array<string, mixed>}|null
	 */
	private function nextPageNumber(array $paginate, array $entries, array $request): ?array {
		if ($this->isShortPage(paginate: $paginate, entries: $entries) === true) {
			return null;
		}

		$param = trim((string)($paginate['pageParam'] ?? 'page'));
		$number = ((int)(((array)($request['config']['query'] ?? []))[$param] ?? 1) + 1);

		return $this->withQuery(request: $request, param: $param, value: $number);
	}//end nextPageNumber()

	/**
	 * Body-token paging, read and written as the synchronization engine does (`pageTokenPath`, `pageTokenParam`,
	 * `lastPagePath`, `paginationIn`).
	 *
	 * @param array<string, mixed> $paginate The step's `paginate` block.
	 * @param array<string, mixed> $body     This page's body.
	 * @param array<string, mixed> $request  This page's request.
	 *
	 * @return array{endpoint: string, config: array<string, mixed>}|null
	 */
	private function nextToken(array $paginate, array $body, array $request): ?array {
		$config = PageNavigation::bodyTokenConfig(result: $body, sourceConfig: $paginate, config: (array)$request['config']);
		if ($config === null) {
			return null;
		}

		return ['endpoint' => (string)$request['endpoint'], 'config' => $config];
	}//end nextToken()

	/**
	 * Link paging: the next URL, as an endpoint on the same source, or why it is not followed.
	 *
	 * The URL carries its own query, so the configured query is not sent again.
	 *
	 * @param string|null          $link    The next URL, or null after the last page.
	 * @param array<string, mixed> $request This page's request.
	 *
	 * @return array{endpoint: string, config: array<string, mixed>}|string|null
	 */
	private function nextLink(?string $link, array $request): array|string|null {
		if ($link === null) {
			return null;
		}

		$endpoint = SourceRelativeUrl::endpoint(link: $link, location: (string)$request['location']);
		if ($endpoint === null) {
			return 'next_page_off_origin';
		}

		$config = (array)$request['config'];
		unset($config['query']);

		return ['endpoint' => $endpoint, 'config' => $config];
	}//end nextLink()

	/**
	 * Whether a page holds fewer entries than a full page: then it was the last.
	 *
	 * @param array<string, mixed> $paginate The step's `paginate` block (`pageSize`).
	 * @param array<int, mixed>    $entries  This page's entries.
	 *
	 * @return bool
	 */
	private function isShortPage(array $paginate, array $entries): bool {
		return isset($paginate['pageSize']) === true && count($entries) < (int)$paginate['pageSize'];
	}//end isShortPage()

	/**
	 * This page's request with one query value changed.
	 *
	 * @param array<string, mixed> $request This page's request.
	 * @param string               $param   The query parameter.
	 * @param int                  $value   Its next value.
	 *
	 * @return array{endpoint: string, config: array<string, mixed>}
	 */
	private function withQuery(array $request, string $param, int $value): array {
		$config = (array)$request['config'];
		$config['query'] = array_merge((array)($config['query'] ?? []), [$param => $value]);

		return ['endpoint' => (string)$request['endpoint'], 'config' => $config];
	}//end withQuery()

	/**
	 * The entries of a page body: the list at `resultsPath`, or the body itself when it is the list.
	 *
	 * @param mixed  $body        The decoded body.
	 * @param string $resultsPath The dotted path to the list, '' for the body itself.
	 *
	 * @return array<int, mixed>
	 */
	private function entriesOf(mixed $body, string $resultsPath): array {
		$list = $body;
		if ($resultsPath !== '' && is_array($body) === true) {
			$list = FlowTemplate::lookup(path: $resultsPath, json: $body);
		}

		if (is_array($list) === false || array_is_list($list) === false) {
			return [];
		}

		return $list;
	}//end entriesOf()

	/**
	 * The first page's body with every page's entries in place of its own.
	 *
	 * @param mixed             $body        The first page's decoded body.
	 * @param string            $resultsPath The dotted path to the list, '' for the body itself.
	 * @param array<int, mixed> $entries     Every page's entries.
	 *
	 * @return mixed
	 */
	private function withEntries(mixed $body, string $resultsPath, array $entries): mixed {
		if ($resultsPath === '' || is_array($body) === false) {
			return $entries;
		}

		return FlowTemplate::write(json: $body, path: $resultsPath, value: $entries);
	}//end withEntries()

	/**
	 * What makes two page requests the same request.
	 *
	 * @param array<string, mixed> $request The request.
	 *
	 * @return string
	 */
	private function fingerprint(array $request): string {
		$config = (array)($request['config'] ?? []);

		return (string)json_encode([$request['endpoint'] ?? '', $config['query'] ?? null, $config['json'] ?? null, $config['body'] ?? null]);
	}//end fingerprint()
}//end class
