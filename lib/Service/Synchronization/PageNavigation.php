<?php

/**
 * Where the next page of a source lives, for the paging styles that carry it in the answer.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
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

namespace OCA\Integriq\Service\Synchronization;

use Adbar\Dot;

/**
 * The paging styles whose next page is only known from the page before it:
 *
 * - `bodyToken`: the answer carries a token (`pageTokenPath`, default
 *   `nextPageToken`) that the next request sends as `pageTokenParam` (default
 *   the last segment of `pageTokenPath`), in the query or, with
 *   `paginationIn: body`, in the JSON body. `lastPagePath` (default `isLast`)
 *   set to true ends the read, and so does a missing or repeated token.
 * - `linkHeader`: the `Link` response header's `rel="next"` URL.
 * - `nextLink`: a URL in the answer, at `nextPath` when set, else `next` or
 *   `@odata.nextLink`.
 * - `cursorHeader`: a cursor in the response header `cursorHeader` (for example
 *   `X-Next-Cursor`), sent on the next request as the query parameter
 *   `cursorParameter` (default `cursor`). With `hasMoreHeader` set (for example
 *   `X-Has-More`), reading stops when that header is absent or not true;
 *   without it, when the cursor header is absent, empty or repeated. Chosen
 *   when `cursorHeader` is set and no other mode is named.
 *
 * All four read one page at a time, so no page is fetched ahead by number.
 *
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-synchronizations-page-by-body-token-and-by-link-header-req-src-page
 */
final class PageNavigation {

	public const MODE_BODY_TOKEN = 'bodytoken';

	public const MODE_LINK_HEADER = 'linkheader';

	public const MODE_NEXT_LINK = 'nextlink';

	public const MODE_CURSOR_HEADER = 'cursorheader';

	private const DEFAULT_CURSOR_PARAMETER = 'cursor';

	private const DEFAULT_TOKEN_PATH = 'nextPageToken';

	private const DEFAULT_LAST_PAGE_PATH = 'isLast';

	/**
	 * The paging mode, lowercased; `nextlink` when only `nextPath` is set, `cursorheader` when only `cursorHeader` is.
	 *
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 *
	 * @return string
	 */
	public static function mode(array $sourceConfig): string {
		$mode = strtolower(trim((string)($sourceConfig['paginationMode'] ?? '')));
		if ($mode === '' && trim((string)($sourceConfig['nextPath'] ?? '')) !== '') {
			return self::MODE_NEXT_LINK;
		}

		if ($mode === '' && trim((string)($sourceConfig['cursorHeader'] ?? '')) !== '') {
			return self::MODE_CURSOR_HEADER;
		}

		return $mode;
	}//end mode()

	/**
	 * Whether the source's pages can only be read one after another.
	 *
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 *
	 * @return bool
	 */
	public static function isSequential(array $sourceConfig): bool {
		$sequential = [self::MODE_BODY_TOKEN, self::MODE_LINK_HEADER, self::MODE_NEXT_LINK, self::MODE_CURSOR_HEADER];

		return in_array(self::mode(sourceConfig: $sourceConfig), $sequential, true);
	}//end isSequential()

	/**
	 * The request config of the page after a body-token page, or null when that page was the last.
	 *
	 * @param array<string, mixed> $result       The decoded answer.
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 * @param array<string, mixed> $config       The request config of the page just read.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function bodyTokenConfig(array $result, array $sourceConfig, array $config): ?array {
		$token = self::nextBodyToken(result: $result, sourceConfig: $sourceConfig);
		if ($token === null) {
			return null;
		}

		return self::withToken(config: $config, sourceConfig: $sourceConfig, token: $token);
	}//end bodyTokenConfig()

	/**
	 * The token a body-token answer names for its next page, or null when this page was the last.
	 *
	 * @param array<string, mixed> $result       The decoded answer.
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
	 */
	public static function nextBodyToken(array $result, array $sourceConfig): ?string {
		$answer = new Dot($result);
		$lastPagePath = trim((string)($sourceConfig['lastPagePath'] ?? self::DEFAULT_LAST_PAGE_PATH));
		if ($lastPagePath !== '' && $answer->get($lastPagePath) === true) {
			return null;
		}

		$tokenPath = trim((string)($sourceConfig['pageTokenPath'] ?? self::DEFAULT_TOKEN_PATH));
		$token = $answer->get($tokenPath);
		if (is_scalar($token) === false || (string)$token === '') {
			return null;
		}

		return (string)$token;
	}//end nextBodyToken()

	/**
	 * The request config with a page token written in, or null when the request already carries that token.
	 *
	 * @param array<string, mixed> $config       The request config.
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 * @param string               $token        The token.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
	 */
	public static function withToken(array $config, array $sourceConfig, string $token): ?array {
		if (self::mode(sourceConfig: $sourceConfig) === self::MODE_CURSOR_HEADER) {
			return self::withCursor(config: $config, sourceConfig: $sourceConfig, cursor: $token);
		}

		$tokenPath = trim((string)($sourceConfig['pageTokenPath'] ?? self::DEFAULT_TOKEN_PATH));
		$param = trim((string)($sourceConfig['pageTokenParam'] ?? ''));
		if ($param === '') {
			$segments = explode('.', $tokenPath);
			$param = (string)end($segments);
		}

		if (strtolower((string)($sourceConfig['paginationIn'] ?? 'query')) === 'body') {
			return self::withBodyToken(config: $config, param: $param, token: $token);
		}

		$query = (array)($config['query'] ?? []);
		if ((string)($query[$param] ?? '') === $token) {
			return null;
		}

		$query[$param] = $token;
		$config['query'] = $query;

		return $config;
	}//end withToken()

	/**
	 * The `rel="next"` URL of a `Link` header, or null.
	 *
	 * @param array<string, mixed> $headers The response headers; names in any case, values a string or a list.
	 *
	 * @return string|null
	 */
	public static function linkHeaderNext(array $headers): ?string {
		foreach ($headers as $name => $value) {
			if (strtolower((string)$name) !== 'link') {
				continue;
			}

			$link = $value;
			if (is_array($value) === true) {
				$link = implode(', ', array_map('strval', $value));
			}

			foreach (explode(',', (string)$link) as $part) {
				if (preg_match('/<([^>]+)>\s*;(.*)$/', trim($part), $matches) !== 1) {
					continue;
				}

				if (preg_match('/\brel\s*=\s*"?([^";]+)"?/i', $matches[2], $rel) === 1
					&& in_array('next', preg_split('/\s+/', strtolower(trim($rel[1]))), true) === true
				) {
					return $matches[1];
				}
			}
		}//end foreach

		return null;
	}//end linkHeaderNext()

	/**
	 * The next-page URL in an answer: at `nextPath` when set, else `next` or `@odata.nextLink`.
	 *
	 * @param array<string, mixed> $body         The decoded answer.
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 *
	 * @return string|null
	 */
	public static function nextLinkInBody(array $body, array $sourceConfig): ?string {
		$nextPath = trim((string)($sourceConfig['nextPath'] ?? ''));
		$link = ($body['next'] ?? $body['@odata.nextLink'] ?? null);
		if ($nextPath !== '') {
			$link = (new Dot($body))->get($nextPath);
		}

		if (is_string($link) === false || $link === '') {
			return null;
		}

		return $link;
	}//end nextLinkInBody()

	/**
	 * The cursor a cursor-header answer names for its next page, or null when this page was the last.
	 *
	 * With `hasMoreHeader` set, the page is the last unless that header reads true
	 * (`true`, `1` or `yes`); the cursor header must then also carry a value.
	 *
	 * @param array<string, mixed> $headers      The response headers; names in any case, values a string or a list.
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public static function nextHeaderCursor(array $headers, array $sourceConfig): ?string {
		$hasMoreHeader = trim((string)($sourceConfig['hasMoreHeader'] ?? ''));
		if ($hasMoreHeader !== '') {
			$hasMore = strtolower(trim((string)self::header(headers: $headers, name: $hasMoreHeader)));
			if (in_array($hasMore, ['true', '1', 'yes'], true) === false) {
				return null;
			}
		}

		$cursorHeader = trim((string)($sourceConfig['cursorHeader'] ?? ''));
		if ($cursorHeader === '') {
			return null;
		}

		$cursor = trim((string)self::header(headers: $headers, name: $cursorHeader));
		if ($cursor === '') {
			return null;
		}

		return $cursor;
	}//end nextHeaderCursor()

	/**
	 * The request config with a cursor in its `cursorParameter` query parameter, or null when it already carries that cursor.
	 *
	 * @param array<string, mixed> $config       The request config.
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 * @param string               $cursor       The cursor.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public static function withCursor(array $config, array $sourceConfig, string $cursor): ?array {
		$param = trim((string)($sourceConfig['cursorParameter'] ?? ''));
		if ($param === '') {
			$param = self::DEFAULT_CURSOR_PARAMETER;
		}

		$query = (array)($config['query'] ?? []);
		if ((string)($query[$param] ?? '') === $cursor) {
			return null;
		}

		$query[$param] = $cursor;
		$config['query'] = $query;

		return $config;
	}//end withCursor()

	/**
	 * The first value of a response header, matched case-insensitively, or null.
	 *
	 * @param array<string, mixed> $headers The response headers; values a string or a list.
	 * @param string               $name    The header name.
	 *
	 * @return string|null
	 */
	private static function header(array $headers, string $name): ?string {
		$wanted = strtolower($name);
		foreach ($headers as $key => $value) {
			if (strtolower((string)$key) !== $wanted) {
				continue;
			}

			if (is_array($value) === true) {
				$value = reset($value);
			}

			if (is_scalar($value) === false) {
				return null;
			}

			return (string)$value;
		}

		return null;
	}//end header()

	/**
	 * The config with the token written into its JSON body, or null when the body already carries it.
	 *
	 * @param array<string, mixed> $config The request config.
	 * @param string               $param  The dot-path of the token in the body.
	 * @param string               $token  The token.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function withBodyToken(array $config, string $param, string $token): ?array {
		$body = ($config['json'] ?? null);
		$asJson = is_array($body);
		if ($asJson === false) {
			$body = json_decode((string)($config['body'] ?? ''), true);
			if (is_array($body) === false) {
				$body = [];
			}
		}

		$dot = new Dot($body);
		if ((string)$dot->get($param, '') === $token) {
			return null;
		}

		$dot->set($param, $token);
		if ($asJson === true) {
			$config['json'] = $dot->all();
			return $config;
		}

		$config['body'] = json_encode($dot->all());

		return $config;
	}//end withBodyToken()
}//end class
