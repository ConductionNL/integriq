<?php

/**
 * The transport list and the record are both computed from the three parts.
 *
 * The resolved list is standing minus suppressed, plus added, with addresses
 * trimmed, empty ones dropped and duplicates folded. The record keeps every
 * part, so a suppressed recipient stays visible after the send.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Recipients
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/message-recipient-selection/spec.md#scenario-the-transport-receives-the-resolved-list
 * @spec openspec/specs/message-recipient-selection/spec.md#scenario-the-record-shows-who-was-meant-to-receive-it-and-did-not
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Recipients;

use OCA\Integriq\Service\Recipients\RecipientDecision;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for RecipientDecision.
 */
final class RecipientDecisionTest extends TestCase {

	/**
	 * Three standing, one added, one suppressed: the transport gets the two
	 * remaining standing addresses and the added one, in that order.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/message-recipient-selection/spec.md#scenario-the-transport-receives-the-resolved-list
	 */
	public function testTheTransportGetsStandingMinusSuppressedPlusAdded(): void {
		$decision = new RecipientDecision(
			standing: [
				['address' => 'aanvrager@example.nl'],
				['address' => 'buur@example.nl'],
				['address' => 'gemeente@example.nl'],
			],
			added: [['address' => 'gemachtigde@example.nl']],
			suppressed: [['address' => 'buur@example.nl', 'reason' => 'privacy']],
		);

		$this->assertSame(
			expected: ['aanvrager@example.nl', 'gemeente@example.nl', 'gemachtigde@example.nl'],
			actual: $decision->forTransport()
		);
	}//end testTheTransportGetsStandingMinusSuppressedPlusAdded()

	/**
	 * A suppression also keeps an added recipient off the message.
	 *
	 * @return void
	 */
	public function testASuppressionAlsoRemovesAnAddedRecipient(): void {
		$decision = new RecipientDecision(
			standing: [['address' => 'a@example.nl']],
			added: [['address' => 'b@example.nl']],
			suppressed: [['address' => 'b@example.nl']],
		);

		$this->assertSame(expected: ['a@example.nl'], actual: $decision->forTransport());
	}//end testASuppressionAlsoRemovesAnAddedRecipient()

	/**
	 * Addresses are trimmed before they are compared, so a suppression with
	 * surrounding spaces still matches, and the transport gets the clean form.
	 *
	 * @return void
	 */
	public function testAddressesAreTrimmedBeforeTheyAreCompared(): void {
		$decision = new RecipientDecision(
			standing: [['address' => '  a@example.nl '], ['address' => 'b@example.nl']],
			added: [],
			suppressed: [['address' => ' b@example.nl  ']],
		);

		$this->assertSame(expected: ['a@example.nl'], actual: $decision->forTransport());
	}//end testAddressesAreTrimmedBeforeTheyAreCompared()

	/**
	 * A recipient without an address, or with only spaces, is never handed to
	 * the transport.
	 *
	 * @return void
	 */
	public function testARecipientWithoutAnAddressIsSkipped(): void {
		$decision = new RecipientDecision(
			standing: [['name' => 'no address'], ['address' => '   '], ['address' => null]],
			added: [['address' => 'c@example.nl']],
			suppressed: [],
		);

		$this->assertSame(expected: ['c@example.nl'], actual: $decision->forTransport());
	}//end testARecipientWithoutAnAddressIsSkipped()

	/**
	 * An address that is both standing and added is handed over once, at its
	 * first position.
	 *
	 * @return void
	 */
	public function testADuplicateAddressIsHandedOverOnce(): void {
		$decision = new RecipientDecision(
			standing: [['address' => 'a@example.nl'], ['address' => 'b@example.nl'], ['address' => 'a@example.nl']],
			added: [['address' => 'b@example.nl'], ['address' => 'c@example.nl']],
			suppressed: [],
		);

		$this->assertSame(expected: ['a@example.nl', 'b@example.nl', 'c@example.nl'], actual: $decision->forTransport());
	}//end testADuplicateAddressIsHandedOverOnce()

	/**
	 * The record carries all three parts unchanged, the suppressed recipient
	 * included with its reason, plus the resolved list and the counts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/message-recipient-selection/spec.md#scenario-the-record-shows-who-was-meant-to-receive-it-and-did-not
	 */
	public function testTheRecordKeepsEveryPartAndTheSuppressedRecipient(): void {
		$standing   = [
			['address' => 'aanvrager@example.nl', 'state' => 'standing'],
			['address' => 'buur@example.nl', 'state' => 'standing'],
			['address' => 'gemeente@example.nl', 'state' => 'standing'],
		];
		$added      = [['address' => 'gemachtigde@example.nl', 'state' => 'added']];
		$suppressed = [
			[
				'address' => 'buur@example.nl',
				'state'   => 'suppressed',
				'reason'  => 'privacy',
				'user'    => 'handler',
				'at'      => '2026-12-31T06:00:00+00:00',
			],
		];

		$record = (new RecipientDecision(standing: $standing, added: $added, suppressed: $suppressed))->asRecord();

		$this->assertSame(expected: $standing, actual: $record['standing']);
		$this->assertSame(expected: $added, actual: $record['added']);
		$this->assertSame(expected: $suppressed, actual: $record['suppressed']);
		$this->assertSame(
			expected: ['aanvrager@example.nl', 'gemeente@example.nl', 'gemachtigde@example.nl'],
			actual: $record['resolved']
		);
		$this->assertSame(expected: 3, actual: $record['standingCount']);
		$this->assertSame(expected: 1, actual: $record['addedCount']);
		$this->assertSame(expected: 1, actual: $record['suppressedCount']);
	}//end testTheRecordKeepsEveryPartAndTheSuppressedRecipient()

	/**
	 * An empty decision resolves to nobody and records zero everywhere.
	 *
	 * @return void
	 */
	public function testAnEmptyDecisionResolvesToNobody(): void {
		$record = (new RecipientDecision(standing: [], added: [], suppressed: []))->asRecord();

		$this->assertSame(expected: [], actual: $record['resolved']);
		$this->assertSame(expected: 0, actual: $record['standingCount']);
		$this->assertSame(expected: 0, actual: $record['addedCount']);
		$this->assertSame(expected: 0, actual: $record['suppressedCount']);
	}//end testAnEmptyDecisionResolvesToNobody()
}//end class
