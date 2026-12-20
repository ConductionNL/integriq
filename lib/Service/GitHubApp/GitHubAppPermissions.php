<?php

/**
 * The GitHub App permissions each integriq consumer needs, and what a connection lacks for them.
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

/**
 * GitHub grants each permission at `read`, `write` or `admin`; a higher level covers a lower one.
 * A consumer is listed here with the permissions and webhook events it needs, so the connection
 * test can warn before the consumer fails on its first call (REQ-GHA-003).
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003
 */
final class GitHubAppPermissions {
	/**
	 * Per consumer: the permissions it needs (name => level) and the webhook events it reads.
	 */
	public const CONSUMERS = [
		'issue-tracker-sync' => [
			'permissions' => ['issues' => 'write', 'metadata' => 'read'],
			'events'      => ['issues', 'issue_comment', 'label'],
		],
	];

	/**
	 * Rank of each access level.
	 */
	private const LEVELS = ['read' => 1, 'write' => 2, 'admin' => 3];

	/**
	 * The permissions a consumer needs that the grant lacks or holds at too low a level.
	 *
	 * @param array<string, mixed>  $granted  The installation's permissions, as GitHub reports them.
	 * @param array<string, string> $required The permissions needed, name => level.
	 *
	 * @return array<string, array{needed: string, granted: string|null}>
	 *
	 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003
	 */
	public static function missing(array $granted, array $required): array {
		$missing = [];
		foreach ($required as $name => $level) {
			$has = $granted[$name] ?? null;
			if (is_string($has) === false) {
				$has = null;
			}

			if (self::rank(level: $has) < self::rank(level: $level)) {
				$missing[$name] = ['needed' => $level, 'granted' => $has];
			}
		}

		return $missing;
	}//end missing()

	/**
	 * Per known consumer, what the grant lacks: missing permissions and webhook events not subscribed.
	 *
	 * @param array<string, mixed> $granted The installation's permissions.
	 * @param array<int, mixed>    $events  The webhook events the installation receives.
	 *
	 * @return array<string, array{permissions: array<string, array{needed: string, granted: string|null}>, events: list<string>}>
	 *         Only consumers that lack something.
	 *
	 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003
	 */
	public function warnings(array $granted, array $events): array {
		$warnings = [];
		foreach (self::CONSUMERS as $consumer => $needs) {
			$permissions = self::missing(granted: $granted, required: $needs['permissions']);
			$lackEvents  = array_values(array_diff($needs['events'], $events));
			if ($permissions !== [] || $lackEvents !== []) {
				$warnings[$consumer] = ['permissions' => $permissions, 'events' => $lackEvents];
			}
		}

		return $warnings;
	}//end warnings()

	/**
	 * The rank of a level; unknown or absent ranks 0.
	 *
	 * @param string|null $level The level.
	 *
	 * @return integer
	 */
	private static function rank(?string $level): int {
		return self::LEVELS[$level ?? ''] ?? 0;
	}//end rank()
}//end class
