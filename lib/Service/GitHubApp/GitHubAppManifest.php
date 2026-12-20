<?php

/**
 * Builds the GitHub App manifest integriq posts to GitHub.
 *
 * @category Service
 * @package  OCA\Integriq\Service\GitHubApp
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

namespace OCA\Integriq\Service\GitHubApp;

use InvalidArgumentException;

/**
 * The manifest GitHub creates an App from (REQ-GHA-005): the permissions and events every consumer
 * in GitHubAppPermissions::CONSUMERS needs, a private App, and absolute integriq URLs for the
 * redirect, setup and webhook. A webhook URL GitHub cannot reach is created inactive.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 *
 * @SuppressWarnings(PHPMD.StaticAccess) GitHubAppPermissions::missing is a pure function over two arrays.
 */
final class GitHubAppManifest {
	/**
	 * A GitHub organisation or user login: letters, digits and single hyphens, at most 39 characters.
	 */
	private const LOGIN = '/^[A-Za-z0-9](?:[A-Za-z0-9]|-(?=[A-Za-z0-9])){0,38}$/';

	/**
	 * Build the manifest.
	 *
	 * @param string $name                The App name (GitHub names are global).
	 * @param string $homepage        The instance URL.
	 * @param string $webhookUrl    The absolute issue webhook URL.
	 * @param string $redirectUrl  The absolute manifest callback URL.
	 * @param string $setupUrl        The absolute install callback URL.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws InvalidArgumentException When the name is empty or too long.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function build(string $name, string $homepage, string $webhookUrl, string $redirectUrl, string $setupUrl): array {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 34) {
			throw new InvalidArgumentException(message: 'The App name must be 1 to 34 characters.');
		}

		$permissions = [];
		$events      = [];
		foreach (GitHubAppPermissions::CONSUMERS as $needs) {
			foreach ($needs['permissions'] as $permission => $level) {
				if (GitHubAppPermissions::missing(granted: $permissions, required: [$permission => $level]) !== []) {
					$permissions[$permission] = $level;
				}
			}

			$events = array_merge($events, $needs['events']);
		}

		return [
			'name'                => $name,
			'url'                 => $homepage,
			'hook_attributes'     => ['url' => $webhookUrl, 'active' => self::isPublic(url: $webhookUrl)],
			'redirect_url'        => $redirectUrl,
			'setup_url'           => $setupUrl,
			'setup_on_update'     => true,
			'public'              => false,
			'default_permissions' => $permissions,
			'default_events'      => array_values(array_unique($events)),
		];
	}//end build()

	/**
	 * Where the browser posts the manifest: an organisation's or the personal App settings.
	 *
	 * @param string $ownerType    'organization' or 'user'.
	 * @param string $organization The organisation login (ignored for 'user').
	 * @param string $state        The nonce.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the owner is not a valid GitHub login.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function action(string $ownerType, string $organization, string $state): string {
		if ($ownerType === 'user') {
			return 'https://github.com/settings/apps/new?state='.rawurlencode($state);
		}

		if ($ownerType !== 'organization' || preg_match(self::LOGIN, $organization) !== 1) {
			throw new InvalidArgumentException(message: 'Name a GitHub organisation, or choose your personal account.');
		}

		return 'https://github.com/organizations/'.rawurlencode($organization).'/settings/apps/new?state='.rawurlencode($state);
	}//end action()

	/**
	 * Whether GitHub can reach a URL: https or http on a public host, not localhost, a private or
	 * loopback address, or a .local / .internal / .localhost / .test name.
	 *
	 * @param string $url The URL.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function isPublic(string $url): bool {
		$host = strtolower((string) parse_url($url, PHP_URL_HOST));
		$host = trim($host, '[]');
		if ($host === '' || $host === 'localhost' || preg_match('/\.(local|localhost|internal|test|lan|home)$/', $host) === 1) {
			return false;
		}

		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
		}

		return str_contains($host, '.');
	}//end isPublic()
}//end class
