<?php

/**
 * Paging by a next-page cursor that the source answers in a response header.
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
 *
 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

use OCA\Integriq\Service\Call\PaceHeaders;

/**
 * The `cursorHeader` paging rules of one synchronization's sourceConfig.
 *
 * The cursor header (for example `X-Next-Cursor`) names the next page, which is
 * asked for with the cursor in the `cursorParameter` query parameter (default
 * `cursor`). With `hasMoreHeader` set (for example `X-Has-More`), a page is the
 * last unless that header reads true; without it, unless a cursor is answered.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) PaceHeaders::header() is the shared, pure response-header reader.
 *
 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
 */
final class CursorHeaderPaging {

	private const DEFAULT_PARAMETER = 'cursor';

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function __construct(
		private readonly array $sourceConfig,
	) {
	}//end __construct()

	/**
	 * The cursor of the next page, or null when the page these headers answered was the last.
	 *
	 * @param array<string, mixed> $headers The response headers; names in any case, values a string or a list.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function next(array $headers): ?string {
		if ($this->hasMore(headers: $headers) === false) {
			return null;
		}

		return PaceHeaders::header(headers: $headers, name: (string)($this->sourceConfig['cursorHeader'] ?? ''));
	}//end next()

	/**
	 * The request config with the cursor in the query, or null when the request already carries it.
	 *
	 * @param array<string, mixed> $config The request config.
	 * @param string               $cursor The cursor.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function apply(array $config, string $cursor): ?array {
		$param = trim((string)($this->sourceConfig['cursorParameter'] ?? ''));
		if ($param === '') {
			$param = self::DEFAULT_PARAMETER;
		}

		if ((string)(($config['query'] ?? [])[$param] ?? '') === $cursor) {
			return null;
		}

		$config['query'][$param] = $cursor;

		return $config;
	}//end apply()

	/**
	 * Whether the has-more header, when one is configured, reads true.
	 *
	 * @param array<string, mixed> $headers The response headers.
	 *
	 * @return bool
	 */
	private function hasMore(array $headers): bool {
		$name = trim((string)($this->sourceConfig['hasMoreHeader'] ?? ''));
		if ($name === '') {
			return true;
		}

		$hasMore = strtolower((string)PaceHeaders::header(headers: $headers, name: $name));

		return in_array($hasMore, ['true', '1', 'yes'], true);
	}//end hasMore()
}//end class
