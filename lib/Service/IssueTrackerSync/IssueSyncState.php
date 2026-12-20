<?php

/**
 * The last synced state of each issue-case pair: a hash per field, and the conflicts the pair lost.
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

use OCA\Integriq\Kernel\AppIdentity;
use OCA\OpenRegister\Kernel\Contracts\ObjectActivityAuditInterface;
use OCP\IAppConfig;

/**
 * Per issue reference (`github:owner/name#n`) one lazy app-config entry holds the SHA-256 of the
 * last value each field was synced with (design D2). Both directions record what they write
 * before the write returns, so the echo of a write finds its own hashes and changes nothing
 * (REQ-ITS-007). A field both sides changed is settled by FieldReconciler, and the losing value
 * goes on the case's audit trail as an `issue-sync.conflict` entry (REQ-ITS-006).
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
 */
final class IssueSyncState {

	/**
	 * The app-config key prefix; the rest is the SHA-1 of the issue reference.
	 */
	public const APP_CONFIG_PREFIX = 'issue_sync_state_';

	/**
	 * The app-config prefix of the case a just-published issue belongs to (REQ-ITS-010). With the
	 * 40-character sha1 after it the key must stay within Nextcloud's 64-character app-config key
	 * limit: the earlier `issue_sync_published_case_` made 66 and every real publish failed after
	 * GitHub had created the issue, leaving the case unlinked.
	 */
	public const PUBLISHED_CASE_PREFIX = 'issue_sync_published_';

	/**
	 * The app-config prefix of the issue a case was published as, keyed by the case id, so a publish
	 * retried after a failed case save links the case instead of creating a second issue.
	 */
	public const CASE_ISSUE_PREFIX = 'issue_sync_case_issue_';

	/**
	 * Nextcloud's maximum app-config key length.
	 */
	public const MAX_KEY_LENGTH = 64;

	/**
	 * The fields both directions carry (IssueCaseFields), in the issue's names.
	 */
	public const FIELDS = ['title', 'body', 'labels'];

	/**
	 * The audit trail action of a lost field.
	 */
	public const CONFLICT_ACTION = 'issue-sync.conflict';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig                   $appConfig  The app configuration holding the hashes.
	 * @param ObjectActivityAuditInterface $audit      The case's audit trail.
	 * @param FieldReconciler              $reconciler The per-field decision.
	 * @param IssueCaseFields              $fields     Reads the synced fields of either side.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly ObjectActivityAuditInterface $audit,
		private readonly FieldReconciler $reconciler,
		private readonly IssueCaseFields $fields,
	) {
	}//end __construct()

	/**
	 * Whether the pair was synced whole: every field both sides carry has a hash. A pair without
	 * them (synced before hashes were kept, or only written outbound) takes the issue as it is.
	 *
	 * @param string $reference The issue reference.
	 *
	 * @return boolean True when hashes are stored.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function known(string $reference): bool {
		return array_diff(self::FIELDS, array_keys($this->hashes(reference: $reference))) === [];
	}//end known()

	/**
	 * The decision for each field of a pair, against its stored hashes.
	 *
	 * @param string               $reference The issue reference.
	 * @param array<string, mixed> $sides     `case` and `issue`, each `{values, at}` as FieldReconciler takes them.
	 *
	 * @return array<string, array{action: string, value: mixed, conflict: array<string, mixed>|null}> Per field.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function decide(string $reference, array $sides): array {
		return $this->reconciler->reconcile(synced: $this->hashes(reference: $reference), sides: $sides);
	}//end decide()

	/**
	 * Settle the synced fields of a known pair against their stored hashes (REQ-ITS-006): a field
	 * only the case changed, or whose later change was the case's, keeps the case's value; every
	 * conflict is returned for the audit trail. A pair never synced takes the issue as it is.
	 *
	 * @param array{reference: string, existing: array<string, mixed>|null, issue: TrackerIssue} $pair   The pair.
	 * @param array<string, mixed>                                                               $mapped The mapped case (fields, unmapped).
	 *
	 * @return array<string, mixed> The mapped case plus reference, synced (the values to record) and conflicts.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function settle(array $pair, array $mapped): array {
		$issueValues = $this->fields->ofIssue(issue: $pair['issue']);
		$settled     = $mapped + ['reference' => $pair['reference'], 'synced' => $issueValues, 'conflicts' => []];
		if ($pair['existing'] === null || $this->known(reference: $pair['reference']) === false) {
			return $settled;
		}

		$sides = [
			'case' => ['values' => $this->fields->ofCase(stored: $pair['existing']), 'at' => (int) ($pair['existing']['_updated'] ?? 0)],
			'issue' => ['values' => $issueValues, 'at' => (int) strtotime($pair['issue']->updatedAt)],
		];
		foreach ($this->decide(reference: $pair['reference'], sides: $sides) as $field => $decision) {
			$settled = $this->apply(settled: $settled, decision: ['field' => (string) $field] + $decision);
		}

		return $settled;
	}//end settle()

	/**
	 * Apply one field's decision to a settled case: a conflict is collected, and a field the
	 * case wins keeps the case's value and is not recorded as synced.
	 *
	 * @param array<string, mixed> $settled  The settled case so far.
	 * @param array<string, mixed> $decision The field and its FieldReconciler decision.
	 *
	 * @return array<string, mixed> The settled case.
	 */
	private function apply(array $settled, array $decision): array {
		if ($decision['conflict'] !== null) {
			$settled['conflicts'][] = $decision['conflict'];
		}

		if ($decision['action'] === FieldReconciler::TO_ISSUE) {
			$settled['fields'] = $this->fields->keep(fields: $settled['fields'], kept: ['field' => $decision['field'], 'value' => $decision['value']]);
			unset($settled['synced'][$decision['field']]);
		}

		return $settled;
	}//end apply()

	/**
	 * Whether saving the mapped fields would change nothing on the stored case (REQ-ITS-007).
	 *
	 * @param array<string, mixed> $stored The stored case.
	 * @param array<string, mixed> $fields The mapped case fields.
	 *
	 * @return boolean True when nothing differs.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function unchanged(array $stored, array $fields): bool {
		return $this->fields->unchanged(stored: $stored, fields: $fields);
	}//end unchanged()

	/**
	 * Record what the outbound leg is about to write to an issue, before it writes (REQ-ITS-007).
	 *
	 * @param array{adapter: string, repository: string, number: int|string} $issue   The adapter id and the issue.
	 * @param array<string, mixed>                                          $written The fields about to be written, in the issue's names.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function recordWrite(array $issue, array $written): void {
		$reference = $issue['adapter'].':'.strtolower((string) $issue['repository']).'#'.$issue['number'];
		$this->record(reference: $reference, values: array_intersect_key($written, array_flip(self::FIELDS)));
	}//end recordWrite()

	/**
	 * Record the values a side now carries for the pair; other fields keep their hashes.
	 *
	 * @param string               $reference The issue reference.
	 * @param array<string, mixed> $values    Field to synced value.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function record(string $reference, array $values): void {
		if ($values === []) {
			return;
		}

		$hashes = $this->hashes(reference: $reference);
		foreach ($values as $field => $value) {
			$hashes[(string) $field] = $this->reconciler->hash(value: $value);
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::keyOf(reference: $reference), (string) json_encode($hashes), lazy: true);
	}//end record()

	/**
	 * Record that the issue was created from this case, the moment the tracker answers the create
	 * and before the case is saved with its link. The inbound leg reads it so the issue's own
	 * `opened` webhook, arriving between the two, does not become a second case.
	 *
	 * @param string                $reference The new issue's reference.
	 * @param string                $caseId    The published case.
	 * @param array<string, mixed>  $issue     The new issue's repository, number and URL, kept under the case id.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function recordPublishedCase(string $reference, string $caseId, array $issue=[]): void {
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::PUBLISHED_CASE_PREFIX.sha1($reference), $caseId, lazy: true);
		if ($issue !== []) {
			$this->appConfig->setValueString(
				AppIdentity::APP_ID,
				self::CASE_ISSUE_PREFIX.sha1($caseId),
				(string) json_encode(['reference' => $reference] + $issue),
				lazy: true
			);
		}
	}//end recordPublishedCase()

	/**
	 * The issue a case was already published as, or null: the reference, repository, number and URL
	 * recorded the moment the tracker answered the create.
	 *
	 * @param string $caseId The case.
	 *
	 * @return array{reference: string, repository: string, number: int, url: string}|null
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function publishedIssueOf(string $caseId): ?array {
		$raw  = $this->appConfig->getValueString(AppIdentity::APP_ID, self::CASE_ISSUE_PREFIX.sha1($caseId), '', lazy: true);
		$data = json_decode($raw, true);
		if (is_array($data) === false || is_string($data['reference'] ?? null) === false || is_numeric($data['number'] ?? null) === false) {
			return null;
		}

		return [
			'reference'  => $data['reference'],
			'repository' => (string) ($data['repository'] ?? ''),
			'number'     => (int) $data['number'],
			'url'        => (string) ($data['url'] ?? ''),
		];
	}//end publishedIssueOf()

	/**
	 * The case an issue was published from, or null for an issue the sync did not create.
	 *
	 * @param string $reference The issue reference.
	 *
	 * @return string|null The case id.
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function publishedCase(string $reference): ?string {
		$caseId = $this->appConfig->getValueString(AppIdentity::APP_ID, self::PUBLISHED_CASE_PREFIX.sha1($reference), '', lazy: true);

		if ($caseId === '') {
			return null;
		}

		return $caseId;
	}//end publishedCase()

	/**
	 * Put a lost value on the case's audit trail.
	 *
	 * @param string               $caseId   The case uuid.
	 * @param array<string, mixed> $conflict The conflict entry FieldReconciler returned.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function conflict(string $caseId, array $conflict): void {
		$this->audit->record(objectUuid: $caseId, action: self::CONFLICT_ACTION, context: $conflict);
		$this->journal()->recordConflict(caseId: $caseId, conflict: $conflict);
	}//end conflict()

	/**
	 * Note logins no user maps, so the admin screen can show them.
	 *
	 * @param list<string> $logins The unmapped logins.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function unmapped(array $logins): void {
		$this->journal()->recordUnmapped(logins: $logins);
	}//end unmapped()

	/**
	 * The journal the admin screen reads, kept in the same app config as the hashes.
	 *
	 * @return IssueSyncJournal
	 */
	private function journal(): IssueSyncJournal {
		return new IssueSyncJournal(appConfig: $this->appConfig);
	}//end journal()

	/**
	 * The stored hashes of a pair.
	 *
	 * @param string $reference The issue reference.
	 *
	 * @return array<string, string> Field to hash.
	 */
	private function hashes(string $reference): array {
		$decoded = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::keyOf(reference: $reference), '{}', lazy: true), true);
		if (is_array($decoded) === false) {
			return [];
		}

		return array_filter($decoded, 'is_string');
	}//end hashes()

	/**
	 * The app-config key of a pair.
	 *
	 * @param string $reference The issue reference.
	 *
	 * @return string The key.
	 */
	private static function keyOf(string $reference): string {
		return self::APP_CONFIG_PREFIX.sha1($reference);
	}//end keyOf()
}//end class
