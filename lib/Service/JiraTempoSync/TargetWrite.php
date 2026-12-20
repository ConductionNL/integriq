<?php

/**
 * Upserts one payload into a register target, a failure counted instead of thrown.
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

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The one write the polled run and both webhook receivers share.
 *
 * The target carries the register, the schema and whether this is a dry run.
 * A write that throws is logged under the caller's event name with the
 * exception's class only (never a value) and answers `failed`, so one bad
 * object never stops a run or a delivery.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class TargetWrite {
	/**
	 * Constructor.
	 *
	 * @param ObjectUpserter  $upserter The upserter.
	 * @param LoggerInterface $logger   Logs a failed write, never values.
	 * @param string          $event    The log event of a failed write.
	 */
	public function __construct(
		private readonly ObjectUpserter $upserter,
		private readonly LoggerInterface $logger,
		private readonly string $event,
	) {
	}//end __construct()

	/**
	 * Upsert one payload.
	 *
	 * @param array<string, mixed> $target  `{register, schema, dryRun}`.
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return string The change (created / updated / unchanged), or `failed`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function write(array $target, array $payload): string {
		try {
			return $this->upserter->upsert(
				register: (string) ($target['register'] ?? ''),
				schema: (string) ($target['schema'] ?? ''),
				payload: $payload,
				dryRun: ($target['dryRun'] ?? false) === true
			);
		} catch (Throwable $e) {
			$this->logger->warning($this->event, ['exception' => get_class($e)]);
			return 'failed';
		}
	}//end write()
}//end class
