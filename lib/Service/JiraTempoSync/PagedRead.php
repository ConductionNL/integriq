<?php

/**
 * The outcome of one incremental read of Jira or Tempo.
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
 * What a pager read: the objects, whether the read finished, and the next cursor.
 *
 * The cursor may only advance when `complete` is true (design D4): a read that
 * stopped on an error, a `Retry-After` or the page cap leaves the stored cursor
 * where it was, and the next run reads the same window again.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class PagedRead {
	/**
	 * Constructor.
	 *
	 * @param list<array<string, mixed>> $items      The objects read, oldest change first.
	 * @param bool                       $complete   Whether every page was read.
	 * @param string|null                $cursor     The latest change seen, or the old cursor when none.
	 * @param int                        $calls      Calls made.
	 * @param int|null                   $retryAfter Seconds the source asked to wait, when it did.
	 * @param string                     $error      Why the read stopped early; empty when complete.
	 */
	public function __construct(
		public readonly array $items,
		public readonly bool $complete,
		public readonly string|null $cursor,
		public readonly int $calls,
		public readonly int|null $retryAfter=null,
		public readonly string $error='',
	) {
	}//end __construct()

	/**
	 * The read as counts only, for the run log.
	 *
	 * @return array{items: int, complete: bool, calls: int, retryAfter: int|null, error: string} Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function counts(): array {
		return [
			'items'      => count($this->items),
			'complete'   => $this->complete,
			'calls'      => $this->calls,
			'retryAfter' => $this->retryAfter,
			'error'      => $this->error,
		];
	}//end counts()
}//end class
