<?php

/**
 * Integriq — a Berichtenbox letter is looked up under the lower-cased BerichtID.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\DigitalPost
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/digital-post-adapter/spec.md#requirement-logius-results-decide-the-status-and-a-berichtenbox-letter-is-never-read-req-dpa-011
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\DigitalPost;

use OCA\Integriq\Service\DigitalPost\LetterStatusLookup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Results and transport events are keyed by the lower-cased BerichtID, so the
 * lookup reads the reference in that form and keeps what the caller held.
 */
#[CoversClass(LetterStatusLookup::class)]
final class LetterStatusLookupTest extends TestCase {

	/**
	 * A mixed-case BerichtID is read as lower case.
	 *
	 * @return void
	 */
	public function testAMixedCaseBerichtIdIsReadLowerCased(): void {
		$lookup = new LetterStatusLookup(providerReference: '3F2A9C10-AbCd-4E5F-8A9B-0123456789AB', config: []);

		$this->assertSame(expected: '3f2a9c10-abcd-4e5f-8a9b-0123456789ab', actual: $lookup->reference());
	}//end testAMixedCaseBerichtIdIsReadLowerCased()

	/**
	 * The reference the caller held and the source configuration stay as given.
	 *
	 * @return void
	 */
	public function testTheCallersReferenceAndConfigurationAreKept(): void {
		$config = ['endpoint' => 'https://berichtenbox.example/ws'];
		$lookup = new LetterStatusLookup(providerReference: 'ABC-123', config: $config);

		$this->assertSame(expected: 'ABC-123', actual: $lookup->providerReference);
		$this->assertSame(expected: $config, actual: $lookup->config);
	}//end testTheCallersReferenceAndConfigurationAreKept()

	/**
	 * An already lower-case reference is returned unchanged, and an empty one stays empty.
	 *
	 * @return void
	 */
	public function testLowerCaseAndEmptyReferencesAreUnchanged(): void {
		$this->assertSame(expected: 'abc-123', actual: (new LetterStatusLookup(providerReference: 'abc-123', config: []))->reference());
		$this->assertSame(expected: '', actual: (new LetterStatusLookup(providerReference: '', config: []))->reference());
	}//end testLowerCaseAndEmptyReferencesAreUnchanged()
}//end class
