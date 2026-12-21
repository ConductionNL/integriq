<?php

/**
 * The scrubbed text of a CRM issue and its comment authors.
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

use OCA\Integriq\Service\JiraTempoSync\Scrub\PrivateScrub;

/**
 * The `prepare` step of jira-migration `importer/pipelines/crm.py`: title,
 * description and every comment with a body go through the private-mode scrub
 * before anything is built from them, and each kept comment gets its author
 * (`map_user` over `author`, else `updateAuthor`). Only counts per redaction
 * type leave this class, never a matched value.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class CrmText {
	/**
	 * The helpers.
	 *
	 * @var CrmValues
	 */
	private CrmValues $values;

	/**
	 * The scrub.
	 *
	 * @var PrivateScrub
	 */
	private PrivateScrub $scrub;

	/**
	 * Set up.
	 *
	 * @param array<string, string> $userMap Atlassian account id => uid slug, for the comment authors.
	 */
	public function __construct(
		private readonly array $userMap=[],
	) {
		$this->values = new CrmValues();
		$this->scrub  = new PrivateScrub();
	}//end __construct()

	/**
	 * The scrubbed text and the comment authors of one issue.
	 *
	 * @param array<string, mixed>             $issue    The Jira issue.
	 * @param array<int, array<string, mixed>> $comments Its Jira comments, oldest first.
	 *
	 * @return array{text: array<string, mixed>, authors: array<int, string|null>, findings: array<string, int>} The result.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function prepare(array $issue, array $comments): array {
		$fields   = (array)($issue['fields'] ?? []);
		$findings = [];
		$text     = [
			'summary'     => $this->redact(text: $this->values->text(value: ($fields['summary'] ?? null)), findings: $findings),
			'description' => $this->redact(text: $this->values->text(value: ($fields['description'] ?? null)), findings: $findings),
			'comments'    => [],
		];
		$authors  = [];
		foreach (array_filter($comments, fn (mixed $comment): bool => $this->values->text(value: ($comment['body'] ?? null)) !== '') as $comment) {
			$text['comments'][] = $this->comment(comment: $comment, findings: $findings);
			$authors[]          = $this->author(comment: $comment);
		}

		return ['text' => $text, 'authors' => $authors, 'findings' => $findings];
	}//end prepare()

	/**
	 * One comment with its body scrubbed.
	 *
	 * @param array<string, mixed> $comment  The Jira comment.
	 * @param array<string, int>   $findings The counts so far, per type.
	 *
	 * @return array{created: string, body: string} The comment.
	 */
	private function comment(array $comment, array &$findings): array {
		return [
			'created' => (string)($comment['created'] ?? ''),
			'body'    => $this->redact(text: $this->values->text(value: ($comment['body'] ?? null)), findings: $findings),
		];
	}//end comment()

	/**
	 * The uid of a comment's author, else of whoever last edited it.
	 *
	 * @param array<string, mixed> $comment The Jira comment.
	 *
	 * @return string|null The uid.
	 */
	private function author(array $comment): string|null {
		$actor = ($comment['author'] ?? null);
		if ($this->values->falsy(value: $actor) === true) {
			$actor = ($comment['updateAuthor'] ?? null);
		}

		return (new JiraIssueCaseMapper())->user(userMap: $this->userMap, actor: $actor);
	}//end author()

	/**
	 * Redact one text and add its counts.
	 *
	 * @param string             $text     The text.
	 * @param array<string, int> $findings The counts so far, per type.
	 *
	 * @return string The redacted text.
	 */
	private function redact(string $text, array &$findings): string {
		if ($text === '') {
			return '';
		}

		$redacted = $this->scrub->redact(text: $text);
		foreach ($redacted['counts'] as $type => $count) {
			$findings[$type] = (($findings[$type] ?? 0) + $count);
		}

		return $redacted['text'];
	}//end redact()
}//end class
