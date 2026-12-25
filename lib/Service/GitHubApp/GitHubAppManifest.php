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
 * redirect, setup and webhook. GitHub refuses a hook URL it cannot reach, even an inactive one, so for
 * such an instance the manifest carries no webhook and no events; they are added in the App settings once
 * the instance is public.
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
	 * @param string                $name The App name (GitHub names are global).
	 * @param GitHubAppManifestUrls $urls The homepage and the absolute integriq URLs.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws InvalidArgumentException When the name is empty or too long.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function build(string $name, GitHubAppManifestUrls $urls): array {
		$needs    = self::needs();
		$manifest = [
			'name'                => self::name(name: $name),
			'url'                 => $urls->homepage,
			'redirect_url'        => $urls->redirect,
			'setup_url'           => $urls->setup,
			'setup_on_update'     => true,
			'public'              => false,
			'default_permissions' => $needs['permissions'],
		];

		return $manifest + self::hook(webhook: $urls->webhook, events: $needs['events']);
	}//end build()

	/**
	 * The webhook and its events, or nothing when GitHub cannot reach the URL (GitHub refuses such a
	 * hook URL even when inactive).
	 *
	 * @param string       $webhook The webhook URL.
	 * @param list<string> $events  The events the consumers need.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	private static function hook(string $webhook, array $events): array {
		if (self::isPublic(url: $webhook) === false) {
			return [];
		}

		return ['hook_attributes' => ['url' => $webhook, 'active' => true], 'default_events' => $events];
	}//end hook()

	/**
	 * The trimmed App name.
	 *
	 * @param string $name The App name.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the name is empty or longer than 34 characters.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function name(string $name): string {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 34) {
			throw new InvalidArgumentException(message: 'The App name must be 1 to 34 characters.');
		}

		return $name;
	}//end name()

	/**
	 * The permissions and events every consumer in GitHubAppPermissions::CONSUMERS needs together.
	 *
	 * @return array{permissions: array<string, string>, events: list<string>}
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function needs(): array {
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

		return ['permissions' => $permissions, 'events' => array_values(array_unique($events))];
	}//end needs()

	/**
	 * Where the browser posts the manifest: an organisation's or the personal App settings.
	 *
	 * @param GitHubAppOwner $owner The owner ('organization' with a login, or 'user').
	 * @param string         $state The nonce.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the owner is not a valid GitHub login.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function action(GitHubAppOwner $owner, string $state): string {
		if ($owner->type === 'user') {
			return 'https://github.com/settings/apps/new?state='.rawurlencode($state);
		}

		if ($owner->type !== 'organization' || self::isLogin(login: $owner->organization) === false) {
			throw new InvalidArgumentException(message: 'Name a GitHub organisation, or choose your personal account.');
		}

		return 'https://github.com/organizations/'.rawurlencode($owner->organization).'/settings/apps/new?state='.rawurlencode($state);
	}//end action()

	/**
	 * Whether a text is a valid GitHub organisation or user login.
	 *
	 * @param string $login The login.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
	 */
	public static function isLogin(string $login): bool {
		return preg_match(self::LOGIN, $login) === 1;
	}//end isLogin()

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
