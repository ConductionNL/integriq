<?php

/**
 * Unit tests for BerichtenboxSettingsRefusal: the refusal keeps the field it
 * belongs to and the message the settings page shows next to it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\DigitalPost
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/digital-post-adapter/spec.md#requirement-the-transport-certificate-is-held-encrypted-and-named-by-reference-req-dpa-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\DigitalPost;

use OCA\Integriq\Service\DigitalPost\BerichtenboxSettingsRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The refusal carries its field and message, and is caught as a runtime error.
 */
#[CoversClass(BerichtenboxSettingsRefusal::class)]
final class BerichtenboxSettingsRefusalTest extends TestCase {

	/**
	 * Fields the settings service refuses, with the message it gives.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refusals(): array {
		return [
			'sender OIN'  => ['senderOin', 'An OIN has 20 digits.'],
			'adapter URL' => ['adapterUrl', 'adapterUrl is not a URL.'],
			'certificate' => ['certificate', 'The certificate has expired.'],
		];
	}//end refusals()

	/**
	 * The refusal names the field and keeps the message as given.
	 *
	 * @param string $field   The field that is wrong.
	 * @param string $message What is wrong with it.
	 *
	 * @return void
	 */
	#[DataProvider('refusals')]
	public function testItNamesTheFieldAndKeepsTheMessage(string $field, string $message): void {
		$refusal = new BerichtenboxSettingsRefusal(field: $field, message: $message);

		self::assertSame(expected: $field, actual: $refusal->getField());
		self::assertSame(expected: $message, actual: $refusal->getMessage());
		self::assertSame(expected: 0, actual: $refusal->getCode());
		self::assertNull(actual: $refusal->getPrevious());
	}//end testItNamesTheFieldAndKeepsTheMessage()

	/**
	 * A caller that catches runtime errors also catches the refusal, with its field.
	 *
	 * @return void
	 */
	public function testItIsCaughtAsARuntimeErrorWithItsField(): void {
		try {
			throw new BerichtenboxSettingsRefusal(field: 'wusEndpoint', message: 'wusEndpoint is not a URL.');
		} catch (RuntimeException $error) {
			self::assertInstanceOf(expected: BerichtenboxSettingsRefusal::class, actual: $error);
			self::assertSame(expected: 'wusEndpoint', actual: $error->getField());
			self::assertSame(expected: 'wusEndpoint is not a URL.', actual: $error->getMessage());
			return;
		}

		self::fail(message: 'The refusal was not caught as a runtime error.');
	}//end testItIsCaughtAsARuntimeErrorWithItsField()
}//end class
