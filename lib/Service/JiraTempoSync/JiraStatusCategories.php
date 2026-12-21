<?php

/**
 * The category of every Jira status, for the status history of a case.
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
 * Reads `GET /rest/api/3/status` once per pass: Jira status id => status category key.
 *
 * A changelog item names the status it moved to by id and name only; the
 * category decides the package status where the name does not (`JiraCaseStatus`).
 * The importer reads the same list from the dump's `statuses.json`. A failed
 * read answers an empty map: the history then keeps the changes it can place by
 * name and skips the rest, as the importer skips an unknown category.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-follows-the-jira-status-and-keeps-its-history-req-jts-012
 */
final class JiraStatusCategories {

	/**
	 * Every status the Jira site knows.
	 */
	public const ENDPOINT = '/rest/api/3/status';

	/**
	 * The categories.
	 *
	 * @param SourceReader $reader Reads Jira through the brokered source.
	 *
	 * @return array<string, string> Jira status id => status category key.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-follows-the-jira-status-and-keeps-its-history-req-jts-012
	 */
	public function read(SourceReader $reader): array {
		$answer = $reader->get(slug: JiraIssuePager::SOURCE, request: ['endpoint' => self::ENDPOINT]);
		if ($answer['error'] !== '' || is_array($answer['body'] ?? null) === false) {
			return [];
		}

		$categories = [];
		foreach (array_filter($answer['body'], [$this, 'readable']) as $status) {
			$categories[(string) $status['id']] = $status['statusCategory']['key'];
		}

		return $categories;
	}//end read()

	/**
	 * Whether a status carries an id and a category key.
	 *
	 * @param mixed $status One entry of the answer.
	 *
	 * @return bool True when it can be read.
	 */
	private function readable(mixed $status): bool {
		if (is_array($status) === false || isset($status['id']) === false) {
			return false;
		}

		$key = ($status['statusCategory']['key'] ?? null);

		return is_string($key) === true && $key !== '';
	}//end readable()
}//end class
