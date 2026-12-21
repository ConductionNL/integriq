<?php

/**
 * Writes a case change back to its issue: title, body, state through the status map, labels.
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

use Psr\Log\LoggerInterface;

/**
 * Design D5 and D6 of issue-tracker-sync: a case's title and description become the issue's title
 * and body, its status becomes `state` and `state_reason` through the configured status map, and
 * its `labels` property becomes the label set. A status with no mapping leaves the state alone and
 * is logged. A dry run logs the planned write and calls nothing.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class OutboundIssueSync {
	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger The logger.
	 * @param IssueSyncState  $state  The last synced hashes, recorded before each write.
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly IssueSyncState $state,
	) {
	}//end __construct()

	/**
	 * Write one detected change (CaseChangeDetector) to the issue.
	 *
	 * @param OutboundTarget                                                         $target The tracker adapter and the sync configuration.
	 * @param array{repository: string, number: int, changed: array<string, mixed>} $change The change.
	 *
	 * @return array<string, mixed> The fields sent, or planned in a dry run.
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function writeBack(OutboundTarget $target, array $change): array {
		$config = $target->config;
		$fields = $this->fieldsFor(config: $config, change: $change);
		if ($fields === [] || $config->inScope(repository: $change['repository']) === false) {
			return [];
		}

		if ($config->dryRun === true) {
			$context = self::logContext(change: $change, extra: ['fields' => array_keys($fields)]);
			$this->logger->info('Issue-tracker sync dry run: planned issue write', $context);
			return $fields;
		}

		$this->send(target: $target, write: ['issue' => ['repository' => $change['repository'], 'number' => $change['number']], 'fields' => $fields]);

		return $fields;
	}//end writeBack()

	/**
	 * Record the hashes of what is about to be written, then write it (REQ-ITS-007).
	 *
	 * @param OutboundTarget       $target The tracker adapter and the sync configuration.
	 * @param array<string, mixed> $write  The issue (repository, number) and the fields.
	 *
	 * @return void
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor.
	 */
	private function send(OutboundTarget $target, array $write): void {
		$this->state->recordWrite(issue: $write['issue'] + ['adapter' => $target->config->adapter], written: $write['fields']);
		$target->adapter->update(issue: $write['issue'], fields: $write['fields']);
	}//end send()

	/**
	 * Post a case note as an issue comment; a dry run logs it and calls nothing.
	 *
	 * @param OutboundTarget                                       $target  The tracker adapter and the sync configuration.
	 * @param array{repository: string, number: int, body: string} $comment The comment.
	 *
	 * @return boolean True when the comment was posted or, in a dry run, planned.
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function postComment(OutboundTarget $target, array $comment): bool {
		if ($target->config->inScope(repository: $comment['repository']) === false) {
			return false;
		}

		if ($target->config->dryRun === true) {
			$this->logger->info('Issue-tracker sync dry run: planned issue comment', ['repository' => $comment['repository'], 'number' => $comment['number']]);
			return true;
		}

		$target->adapter->comment(issue: ['repository' => $comment['repository'], 'number' => $comment['number']], body: $comment['body']);

		return true;
	}//end postComment()

	/**
	 * GitHub's fields for the case fields that changed.
	 *
	 * @param IssueSyncConfig                                                           $config The sync configuration.
	 * @param array{repository: string, number: int, changed: array<string, mixed>} $change The change.
	 *
	 * @return array<string, mixed> The fields.
	 */
	private function fieldsFor(IssueSyncConfig $config, array $change): array {
		$changed = $change['changed'];
		$values  = ['title' => (string) ($changed['title'] ?? ''), 'body' => (string) ($changed['description'] ?? '')];
		$fields  = array_intersect_key($values, self::renamed(changed: $changed));
		if (array_key_exists('labels', $changed) === true) {
			$fields['labels'] = self::labels(json: (string) $changed['labels']);
		}

		if (array_key_exists('status', $changed) === true) {
			$fields += $this->stateFor(config: $config, change: $change);
		}

		return $fields;
	}//end fieldsFor()

	/**
	 * The changed keys under GitHub's names, title and body.
	 *
	 * @param array<string, mixed> $changed The changed case fields.
	 *
	 * @return array<string, true> The keys.
	 */
	private static function renamed(array $changed): array {
		$keys = [];
		if (array_key_exists('title', $changed) === true) {
			$keys['title'] = true;
		}

		if (array_key_exists('description', $changed) === true) {
			$keys['body'] = true;
		}

		return $keys;
	}//end renamed()

	/**
	 * The mapped state for the new status, or nothing (logged) when the status has no mapping.
	 *
	 * @param IssueSyncConfig                                                           $config The sync configuration.
	 * @param array{repository: string, number: int, changed: array<string, mixed>} $change The change.
	 *
	 * @return array<string, string> state and state_reason, or empty.
	 */
	private function stateFor(IssueSyncConfig $config, array $change): array {
		$status = (string) $change['changed']['status'];
		$state  = $config->stateFor(status: $status);
		if ($state === null) {
			$context = self::logContext(change: $change, extra: ['status' => $status]);
			$this->logger->info('Issue-tracker sync: case status has no issue state mapping; the issue state is left alone', $context);
			return [];
		}

		return $state;
	}//end stateFor()

	/**
	 * The log context of a change: the issue, plus extra keys.
	 *
	 * @param array{repository: string, number: int, changed: array<string, mixed>} $change The change.
	 * @param array<string, mixed>                                                 $extra  Extra keys.
	 *
	 * @return array<string, mixed> The context.
	 */
	private static function logContext(array $change, array $extra): array {
		return ['repository' => $change['repository'], 'number' => $change['number']] + $extra;
	}//end logContext()

	/**
	 * The label list stored on the case as JSON.
	 *
	 * @param string $json The stored JSON.
	 *
	 * @return list<string> The labels.
	 */
	private static function labels(string $json): array {
		$decoded = json_decode($json, true);
		if (is_array($decoded) === false) {
			return [];
		}

		return array_values(array_map('strval', array_filter($decoded, 'is_scalar')));
	}//end labels()
}//end class
