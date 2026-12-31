<?php

/**
 * Turns a URL a source handed back (a next link, a Link header) into an endpoint relative to the source's location.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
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

namespace OCA\Integriq\Service\Call;

/**
 * A call's URL is the source location followed by the endpoint, so an endpoint
 * must not repeat the location's own path. A link the source returns may be
 * absolute (`https://api.example.org/4/items?offset=50`), host-relative
 * (`/4/items?offset=50`) or already relative to the location (`/items?...`).
 * The first two carry the location's base path (`/4`), which joined onto the
 * location again would ask for `/4/4/items`.
 *
 * Scheme and host compare case-insensitively and a default port counts as no
 * port. A link on another origin is not followed: it answers null.
 *
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-synchronizations-page-by-body-token-and-by-link-header-req-src-page
 */
final class SourceRelativeUrl {

	private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

	/**
	 * The endpoint relative to the location, or null when the link is on another origin.
	 *
	 * @param string $link     The link the source returned.
	 * @param string $location The source location.
	 *
	 * @return string|null
	 */
	public static function endpoint(string $link, string $location): ?string {
		$base = parse_url($location);
		$parts = parse_url(self::withScheme(link: trim($link), base: (array)$base));
		if (trim($link) === '' || is_array($base) === false || is_array($parts) === false) {
			return null;
		}

		$path = self::relativePath(parts: $parts, base: $base);
		if ($path === null) {
			return null;
		}

		if (($parts['query'] ?? '') !== '') {
			$path .= '?' . $parts['query'];
		}

		return $path;
	}//end endpoint()

	/**
	 * A protocol-relative link (`//host/path`) with the location's scheme.
	 *
	 * @param string               $link The link.
	 * @param array<string, mixed> $base The parsed location.
	 *
	 * @return string
	 */
	private static function withScheme(string $link, array $base): string {
		if (str_starts_with($link, '//') === false) {
			return $link;
		}

		return (string)($base['scheme'] ?? 'https') . ':' . $link;
	}//end withScheme()

	/**
	 * The link's path relative to the location, or null when the location cannot reach it.
	 *
	 * @param array<string, mixed> $parts The parsed link.
	 * @param array<string, mixed> $base  The parsed location.
	 *
	 * @return string|null
	 */
	private static function relativePath(array $parts, array $base): ?string {
		$basePath = rtrim((string)($base['path'] ?? ''), '/');
		$path = (string)($parts['path'] ?? '');

		if (isset($parts['host']) === true) {
			if (self::sameOrigin(link: $parts, base: $base) === false || self::underBasePath(path: $path, basePath: $basePath) === false) {
				return null;
			}

			return self::withoutBasePath(path: $path, basePath: $basePath);
		}

		if (str_starts_with($path, '/') === true) {
			return self::withoutBasePath(path: $path, basePath: $basePath);
		}

		if ($path === '') {
			return '';
		}

		return '/' . $path;
	}//end relativePath()

	/**
	 * Whether the link has the location's scheme, host and port.
	 *
	 * @param array<string, mixed> $link The parsed link.
	 * @param array<string, mixed> $base The parsed location.
	 *
	 * @return bool
	 */
	private static function sameOrigin(array $link, array $base): bool {
		$scheme = strtolower((string)($link['scheme'] ?? ''));
		$baseScheme = strtolower((string)($base['scheme'] ?? ''));

		return $scheme === $baseScheme
			&& strtolower((string)$link['host']) === strtolower((string)($base['host'] ?? ''))
			&& self::port(parts: $link, scheme: $scheme) === self::port(parts: $base, scheme: $baseScheme);
	}//end sameOrigin()

	/**
	 * The port, with the scheme's default when none is given.
	 *
	 * @param array<string, mixed> $parts  The parsed URL.
	 * @param string               $scheme The lowercased scheme.
	 *
	 * @return int|null
	 */
	private static function port(array $parts, string $scheme): ?int {
		if (isset($parts['port']) === true) {
			return (int)$parts['port'];
		}

		return (self::DEFAULT_PORTS[$scheme] ?? null);
	}//end port()

	/**
	 * Whether an absolute link's path lies under the location's path, so the location can reach it.
	 *
	 * @param string $path     The link's path.
	 * @param string $basePath The location's path, without a trailing slash.
	 *
	 * @return bool
	 */
	private static function underBasePath(string $path, string $basePath): bool {
		return $basePath === '' || $path === $basePath || str_starts_with($path, $basePath . '/') === true;
	}//end underBasePath()

	/**
	 * The path with the location's base path taken off its front.
	 *
	 * @param string $path     The link's path.
	 * @param string $basePath The location's path, without a trailing slash.
	 *
	 * @return string
	 */
	private static function withoutBasePath(string $path, string $basePath): string {
		if ($basePath === '') {
			return $path;
		}

		if ($path === $basePath) {
			return '';
		}

		if (str_starts_with($path, $basePath . '/') === true) {
			return substr($path, strlen($basePath));
		}

		return $path;
	}//end withoutBasePath()
}//end class
