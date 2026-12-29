<?php

/**
 * Finds the issues a commit message or pull request names.
 *
 * @category Service
 * @package  OCA\Integriq\Service\CodeActivity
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

namespace OCA\Integriq\Service\CodeActivity;

/**
 * Turns `#42`, `owner/name#42` and `Closes #42` into issue external keys.
 *
 * A bare `#42` belongs to the repository the text was written in. The keys
 * have the form `github:owner/name#42`, the external key a synced issue's case
 * carries, so a key found here is looked up as it stands.
 *
 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-linked-to-the-case-of-the-issue-it-names
 */
final class IssueReferenceParser {

	/**
	 * An optional `owner/name`, then `#` and the issue number. The lookbehind
	 * keeps `abc#1` (an anchor or a hash in a word) and `&#39;` out.
	 *
	 * @var string
	 */
	private const PATTERN = '~(?<![\w&/#])(?:([A-Za-z0-9][A-Za-z0-9-]*/[A-Za-z0-9._-]+))?#([1-9]\d{0,9})\b~';

	/**
	 * The issue keys named in a text, in order of first mention, without duplicates.
	 *
	 * @param string $text       The commit message, or the PR title and body.
	 * @param string $repository The `owner/name` the text was written in.
	 *
	 * @return list<string> Keys of the form `github:owner/name#n`, lower-case repository.
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-linked-to-the-case-of-the-issue-it-names
	 */
	public static function keys(string $text, string $repository): array {
		$repository = strtolower(trim($repository));
		if (preg_match_all(self::PATTERN, $text, $matches, PREG_SET_ORDER) === false) {
			return [];
		}

		$keys = [];
		foreach ($matches as $match) {
			$repo = strtolower($match[1]);
			if ($repo === '') {
				$repo = $repository;
			}

			if ($repo === '') {
				continue;
			}

			$keys['github:'.$repo.'#'.$match[2]] = true;
		}

		return array_keys($keys);
	}//end keys()
}//end class
