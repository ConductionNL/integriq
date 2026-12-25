<?php

/**
 * A case as the publisher reads it: what it would publish and where.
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
 * Independent of how the case system stores it: the case store reads a case into this shape
 * (title, description, notes, labels, `publishTarget`, its review state and the sync's
 * external reference), so the publisher holds the rules and nothing of dossiq's layout.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class PublishCandidate {
	/**
	 * A publish target that is never published.
	 */
	public const ARCHIVE = 'archive';

	/**
	 * The prefix of a target in the configured private owner's account.
	 */
	public const PRIVATE_PREFIX = 'private:';

	/**
	 * The connection another tracker's sync wrote the case through; null for an own case.
	 *
	 * @var string|null
	 */
	private ?string $origin = null;

	/**
	 * A candidate.
	 *
	 * @param string                                       $caseId       The case's id.
	 * @param string                                       $externalKey  The key the case came in with (a Jira key), for the footer; may be empty.
	 * @param string                                       $title        The case title.
	 * @param string                                       $body         The case description.
	 * @param list<array{author: string, at: string, text: string}> $comments The case's public notes, oldest first.
	 * @param list<string>                                 $labels       The labels to set.
	 * @param string|null                                  $target       The `publishTarget`, null when none is set.
	 * @param bool                                         $ready        True when the case is in the "ready to publish" status.
	 * @param array{title: string, body: string}|null      $approved     The redacted version a reviewer approved, null when none.
	 * @param string|null                                  $reference    The sync's external reference, null while unlinked.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function __construct(
		public readonly string $caseId,
		public readonly string $externalKey,
		public readonly string $title,
		public readonly string $body,
		public readonly array $comments,
		public readonly array $labels,
		public readonly ?string $target,
		public readonly bool $ready,
		public readonly ?array $approved=null,
		public readonly ?string $reference=null,
	) {
	}//end __construct()

	/**
	 * This candidate, marked as written by another tracker's sync through the given connection.
	 *
	 * @param string|null $origin The connection, null or blank for a case made in the case system.
	 *
	 * @return self A copy; this candidate is unchanged.
	 *
	 * @spec openspec/changes/no-publish-from-other-tracker/specs/issue-tracker-sync/spec.md#requirement-a-case-synced-from-another-tracker-is-never-published-req-its-040
	 */
	public function withOrigin(?string $origin): self {
		$copy         = clone $this;
		$copy->origin = $origin;
		if (trim((string) $origin) === '') {
			$copy->origin = null;
		}

		return $copy;
	}//end withOrigin()

	/**
	 * The connection another tracker's sync wrote the case through, null for an own case.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/no-publish-from-other-tracker/specs/issue-tracker-sync/spec.md#requirement-a-case-synced-from-another-tracker-is-never-published-req-its-040
	 */
	public function origin(): ?string {
		return $this->origin;
	}//end origin()

	/**
	 * Why this case is not published, or null when it may be.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function skipReason(): ?string {
		$reasons = [
			'synced from another tracker' => (trim((string) $this->origin) !== ''),
			'already linked'       => (trim((string) $this->reference) !== ''),
			'no publish target'    => (trim((string) $this->target) === ''),
			'archived'             => (strtolower(trim((string) $this->target)) === self::ARCHIVE),
			'not ready to publish' => ($this->ready === false),
		];

		foreach ($reasons as $reason => $applies) {
			if ($applies === true) {
				return $reason;
			}
		}

		return null;
	}//end skipReason()

	/**
	 * The repository (owner/name) the target names, or null when it names none.
	 *
	 * @param string|null $privateOwner The owner a `private:<repo>` target resolves to.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function repository(?string $privateOwner): ?string {
		$target = $this->resolved(privateOwner: $privateOwner);
		if ($target === null || preg_match('/^[A-Za-z0-9-]+\/[A-Za-z0-9._-]+$/', $target) !== 1) {
			return null;
		}

		return $target;
	}//end repository()

	/**
	 * The target with a `private:<repo>` resolved to the private owner; null when it names a
	 * private repository and no owner is configured.
	 *
	 * @param string|null $privateOwner The configured private owner.
	 *
	 * @return string|null
	 */
	private function resolved(?string $privateOwner): ?string {
		$target = trim((string) $this->target);
		if (str_starts_with($target, self::PRIVATE_PREFIX) === false) {
			return $target;
		}

		if ($privateOwner === null) {
			return null;
		}

		return $privateOwner.'/'.substr($target, strlen(self::PRIVATE_PREFIX));
	}//end resolved()
}//end class
