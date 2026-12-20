<?php

/**
 * What follows the write of a synced case: its notes and its followers.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;


/**
 * Starts the follow-ups of one polled pass: the issue's new comments become
 * notes on its case (`CaseNotes`) and its Jira watchers follow it
 * (`CaseWatchers`, unless the `watchers` setting is off).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
 */
final class CaseFollowUps {
	/**
	 * Constructor.
	 *
	 * @param NoteSink   $notes   Posts comments as case notes.
	 * @param FollowSink $follows Makes Jira watchers follow their case.
	 */
	public function __construct(
		private readonly NoteSink $notes,
		private readonly FollowSink $follows,
	) {
	}//end __construct()

	/**
	 * The follow-ups of one pass.
	 *
	 * @param SourceReader         $reader   Reads Jira.
	 * @param array<string, mixed> $settings The sync settings (`dryRun`, `userMap`, `watchers`, `cases`), plus `after`
	 *                                       (DateTimeImmutable: comments created after it are new; absent or null
	 *                                       for a webhook delivery).
	 *
	 * @return CaseFollowUpPass The pass.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function pass(SourceReader $reader, array $settings): CaseFollowUpPass {
		$after    = ($settings['after'] ?? null);
		$dryRun   = (($settings['dryRun'] ?? true) !== false);
		$watchers = null;
		if (($settings['watchers'] ?? true) !== false) {
			$watchers = new CaseWatchers(reader: $reader, follows: $this->follows, userMap: (array) ($settings['userMap'] ?? []), dryRun: $dryRun);
		}

		return new CaseFollowUpPass(
			notes: new CaseNotes(reader: $reader, sink: $this->notes),
			watchers: $watchers,
			after: $after,
			settings: $settings
		);
	}//end pass()
}//end class
