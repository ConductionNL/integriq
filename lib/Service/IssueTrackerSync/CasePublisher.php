<?php

/**
 * Publishes a reviewed case as a new issue, through the outbound content guard.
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

use OCA\Integriq\Service\OutboundContentGuard\OutboundContentGuard;
use Psr\Log\LoggerInterface;

/**
 * REQ-ITS-010. Per case: skip what may not be published (linked, archived, no target, not
 * ready, a repository outside the sync's scope), guard the title and body (REQ-OCG-001; a hit sends the case to review with the
 * redacted proposal), and otherwise create the issue, recording the sync hashes of what it
 * writes first (REQ-ITS-007). An approved redacted version is published as it is. A dry run
 * plans and calls nothing. The answer tells the caller what to store on the case.
 *
 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class CasePublisher {
	public const PUBLISHED = 'published';

	public const PLANNED = 'planned';

	public const NEEDS_REVIEW = 'needs-review';

	public const SKIPPED = 'skipped';

	/**
	 * A publisher.
	 *
	 * @param OutboundContentGuard $guard  The outbound content guard.
	 * @param IssueSyncState       $state  The sync hashes, recorded before the write.
	 * @param LoggerInterface      $logger The logger; never given case content.
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function __construct(
		private readonly OutboundContentGuard $guard,
		private readonly IssueSyncState $state,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Publish several cases; one failing case does not stop the others.
	 *
	 * @param OutboundTarget         $target     The adapter and the sync configuration.
	 * @param list<PublishCandidate> $candidates The cases.
	 *
	 * @return list<array<string, mixed>> One outcome per case, in order.
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor; the cases published so far have their outcome logged.
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function publishAll(OutboundTarget $target, array $candidates): array {
		return array_map(fn (PublishCandidate $candidate): array => $this->publish(target: $target, candidate: $candidate), $candidates);
	}//end publishAll()

	/**
	 * Publish one case.
	 *
	 * @param OutboundTarget   $target    The adapter and the sync configuration.
	 * @param PublishCandidate $candidate The case.
	 *
	 * @return array<string, mixed> `caseId`, `outcome` and, per outcome: `reason`; `proposal` and `findings`;
	 *                              `repository`, `number`, `url` and `reference`.
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor.
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function publish(OutboundTarget $target, PublishCandidate $candidate): array {
		$repository = $candidate->repository(privateOwner: $target->config->privateOwner);
		$reason     = ($candidate->skipReason() ?? self::targetReason(config: $target->config, repository: $repository));
		if ($reason !== null) {
			return ['caseId' => $candidate->caseId, 'outcome' => self::SKIPPED, 'reason' => $reason];
		}

		$fields = ($candidate->approved ?? $this->guarded(candidate: $candidate));
		if (isset($fields['findings']) === true) {
			return ['caseId' => $candidate->caseId, 'outcome' => self::NEEDS_REVIEW] + $fields;
		}

		$write = ['caseId' => $candidate->caseId, 'fields' => $fields + ['labels' => $candidate->labels]];

		return $this->create(target: $target, repository: (string) $repository, write: $write);
	}//end publish()

	/**
	 * Why the resolved repository cannot be published to: none named, or outside the sync's
	 * scope, where the two-way sync would not follow the new issue.
	 *
	 * @param IssueSyncConfig $config     The sync configuration.
	 * @param string|null     $repository The resolved repository.
	 *
	 * @return string|null
	 */
	private static function targetReason(IssueSyncConfig $config, ?string $repository): ?string {
		if ($repository === null) {
			return 'publish target names no repository';
		}

		if ($config->inScope(repository: $repository) === false) {
			return 'repository not in the sync scope';
		}

		return null;
	}//end targetReason()

	/**
	 * The issue's title and body, or the redacted proposal and its findings on a guard hit.
	 *
	 * @param PublishCandidate $candidate The case.
	 *
	 * @return array<string, mixed>
	 */
	private function guarded(PublishCandidate $candidate): array {
		$title = $this->guard->check(text: $candidate->title, context: 'case '.$candidate->caseId.' title');
		$body  = $this->guard->check(text: self::body(candidate: $candidate), context: 'case '.$candidate->caseId.' body');
		if ($title->blocked() === false && $body->blocked() === false) {
			return ['title' => $title->redacted, 'body' => $body->redacted];
		}

		return ['proposal' => ['title' => $title->redacted, 'body' => $body->redacted], 'findings' => array_merge($title->findings, $body->findings)];
	}//end guarded()

	/**
	 * The issue body: the description, the notes folded in, and a footer with the external key.
	 *
	 * @param PublishCandidate $candidate The case.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public static function body(PublishCandidate $candidate): string {
		$parts = [trim($candidate->body)];
		if ($candidate->comments !== []) {
			$fold    = static fn (array $note): string => '**'.$note['author'].'** ('.$note['at']."):\n\n".trim($note['text']);
			$folded  = array_map($fold, $candidate->comments);
			$parts[] = "<details>\n<summary>".count($candidate->comments)." earlier comments</summary>\n\n".implode("\n\n---\n\n", $folded)."\n\n</details>";
		}

		if ($candidate->externalKey !== '') {
			$parts[] = '<sub>Imported from '.$candidate->externalKey.'.</sub>';
		}

		return implode("\n\n", array_filter($parts, static fn (string $part): bool => $part !== ''));
	}//end body()

	/**
	 * Create the issue, or plan it in a dry run.
	 *
	 * @param OutboundTarget       $target     The adapter and the sync configuration.
	 * @param string               $repository The repository, owner/name.
	 * @param array<string, mixed> $write      The case id and the fields.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor.
	 */
	private function create(OutboundTarget $target, string $repository, array $write): array {
		$outcome = ['caseId' => $write['caseId'], 'repository' => $repository];
		if ($target->config->dryRun === true) {
			$this->logger->info('Issue-tracker sync dry run: planned issue creation', ['case' => $write['caseId'], 'repository' => $repository]);
			return $outcome + ['outcome' => self::PLANNED];
		}

		// A publish retried after the case save failed: the issue exists, link the case to it again.
		$earlier = $this->state->published()->issueOf(caseId: (string) $write['caseId']);
		if ($earlier !== null) {
			return ['outcome' => self::PUBLISHED, 'number' => $earlier['number'], 'url' => $earlier['url'], 'reference' => $earlier['reference']] + $outcome;
		}

		$issue     = $target->adapter->create(repository: $repository, fields: $write['fields']);
		$reference = $target->config->adapter.':'.strtolower($issue->repository).'#'.$issue->number;
		$this->state->record(reference: $reference, values: array_intersect_key($write['fields'], array_flip(IssueSyncState::FIELDS)));
		$this->state->published()->record(
			reference: $reference,
			caseId: (string) $write['caseId'],
			issue: ['repository' => $repository, 'number' => $issue->number, 'url' => $issue->url]
		);

		return $outcome + ['outcome' => self::PUBLISHED, 'number' => $issue->number, 'url' => $issue->url, 'reference' => $reference];
	}//end create()
}//end class
