<?php

/**
 * Marks the case writes the inbound sync makes, so the write-back listener does not answer them.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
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

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * Design D3 of issue-tracker-sync, first guard: a case saved from an issue is not written back to
 * that issue. The save and the object event it fires run in the same request, so a request-wide
 * marker is enough (held statically, so every instance sees it); the stored hashes of task 4.2 cover the writes that come back later.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
 */
final class InboundWriteGuard {
	/**
	 * How many inbound writes are running in this request.
	 *
	 * @var integer
	 */
	private static int $depth = 0;

	/**
	 * Run an inbound write with the marker set.
	 *
	 * @param callable(): T $write The write.
	 *
	 * @return T What the write returns.
	 *
	 * @template T
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function during(callable $write): mixed {
		self::$depth++;
		try {
			return $write();
		} finally {
			self::$depth--;
		}
	}//end during()

	/**
	 * Whether an inbound write is running.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function active(): bool {
		return self::$depth > 0;
	}//end active()
}//end class
