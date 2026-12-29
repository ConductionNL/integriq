<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CodeActivity;

use OCA\Integriq\Service\CodeActivity\IssueReferenceParser;
use PHPUnit\Framework\TestCase;

/**
 * Issue references in commit messages and pull requests.
 */
final class IssueReferenceParserTest extends TestCase {

	/**
	 * A bare number belongs to the repository the text was written in.
	 *
	 * @return void
	 */
	public function testABareNumberBelongsToItsOwnRepository(): void {
		$this->assertSame(['github:conductionnl/integriq#42'], IssueReferenceParser::keys('Fix the parser (#42)', 'ConductionNL/integriq'));
	}//end testABareNumberBelongsToItsOwnRepository()

	/**
	 * A full reference and a closing keyword are found, in order, once each.
	 *
	 * @return void
	 */
	public function testFullReferencesAndClosingKeywordsAreFoundOnce(): void {
		$keys = IssueReferenceParser::keys(
			"feat: x\n\nCloses #7\nRefs ConductionNL/dossiq#12, closes #7",
			'conductionnl/integriq'
		);

		$this->assertSame(['github:conductionnl/integriq#7', 'github:conductionnl/dossiq#12'], $keys);
	}//end testFullReferencesAndClosingKeywordsAreFoundOnce()

	/**
	 * Hashes that are not issue references name nothing.
	 *
	 * @return void
	 */
	public function testHashesThatAreNotReferencesAreIgnored(): void {
		$this->assertSame([], IssueReferenceParser::keys('see page#3, &#39; and #0 and a sha abc123', 'o/r'));
		$this->assertSame([], IssueReferenceParser::keys('#5', ''), 'A bare number without a repository cannot be resolved.');
	}//end testHashesThatAreNotReferencesAreIgnored()
}//end class
