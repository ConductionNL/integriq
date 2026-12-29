<?php

/**
 * Records the code activity of one GitHub delivery.
 *
 * @category Service
 * @package  OCA\Integriq\Service\CodeActivity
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

namespace OCA\Integriq\Service\CodeActivity;

use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;

/**
 * Push and pull request deliveries of a synced repository become stored,
 * case-linked events for the mapped people in them.
 *
 * It uses the issue sync's configuration as it stands: the same repositories
 * in scope and the same `userMap`, so there is no second list to keep in step.
 *
 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-a-mapped-author-s-commits-and-pull-requests-become-events
 */
final class CodeActivityRecorder {

	/**
	 * The GitHub events that carry code activity.
	 *
	 * @var list<string>
	 */
	public const EVENTS = ['push', 'pull_request', 'pull_request_review'];

	/**
	 * Constructor.
	 *
	 * @param CodeActivityCaseLinker $linker Links events to their case.
	 * @param CodeActivityStore      $store  Stores them.
	 */
	public function __construct(
		private readonly CodeActivityCaseLinker $linker,
		private readonly CodeActivityStore $store,
	) {
	}//end __construct()

	/**
	 * Whether a delivery's event type carries code activity.
	 *
	 * @param array<string, string> $headers The delivery headers, lower-case keys.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-a-mapped-author-s-commits-and-pull-requests-become-events
	 */
	public static function handles(array $headers): bool {
		return in_array(($headers['x-github-event'] ?? ''), self::EVENTS, true);
	}//end handles()

	/**
	 * Record a delivery's events; nothing for a repository out of scope.
	 *
	 * @param IssueSyncConfig       $config  The issue sync configuration.
	 * @param array<string, string> $headers The delivery headers, lower-case keys.
	 * @param string                $body    The raw body.
	 *
	 * @return integer The number of events stored.
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-a-mapped-author-s-commits-and-pull-requests-become-events
	 */
	public function record(IssueSyncConfig $config, array $headers, string $body): int {
		$payload = json_decode(json: $body, associative: true);
		if (is_array($payload) === false || self::handles(headers: $headers) === false) {
			return 0;
		}

		if ($config->inScope(repository: (string) ($payload['repository']['full_name'] ?? '')) === false) {
			return 0;
		}

		$mapper = new CodeActivityEventMapper(userFor: static fn (string $login): ?string => $config->userFor(login: $login));
		$events = $mapper->events(event: (string) $headers['x-github-event'], payload: $payload);
		if ($events === []) {
			return 0;
		}

		return count($this->store->record(events: $this->linker->link(config: $config, events: $events)));
	}//end record()
}//end class
