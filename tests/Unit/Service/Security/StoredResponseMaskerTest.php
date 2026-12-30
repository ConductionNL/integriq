<?php

/**
 * Tests for StoredResponseMasker.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Service\Security\StoredResponseMasker;
use OCA\Integriq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A stored response is masked as the engine masks one on write.
 */
#[CoversClass(StoredResponseMasker::class)]
class StoredResponseMaskerTest extends TestCase {

	/**
	 * The masker over the engine's real rules.
	 *
	 * @return StoredResponseMasker
	 */
	private function masker(): StoredResponseMasker {
		return new StoredResponseMasker(registry: new SensitiveFieldRegistry());

	}//end masker()

	/**
	 * A sensitive header and an issued token in a UTF-8 body are masked; the rest stays.
	 *
	 * @return void
	 */
	public function testMasksHeadersAndIssuedTokens(): void {
		$stored = json_encode(['headers' => ['Set-Cookie' => 'a=b', 'Content-Type' => 'application/json'], 'body' => '{"access_token":"x","n":1}']);

		$masked = json_decode(json: (string)$this->masker()->maskedResponse(stored: $stored), associative: true);

		$this->assertSame(expected: '***REDACTED***', actual: $masked['headers']['Set-Cookie']);
		$this->assertSame(expected: 'application/json', actual: $masked['headers']['Content-Type']);
		$this->assertSame(expected: ['access_token' => '***REDACTED***', 'n' => 1], actual: json_decode(json: $masked['body'], associative: true));

	}//end testMasksHeadersAndIssuedTokens()

	/**
	 * A response with nothing to mask is left alone.
	 *
	 * @return void
	 */
	public function testNothingToMaskGivesNull(): void {
		$stored = json_encode(['headers' => ['Content-Type' => 'application/json'], 'body' => '{"n":1}']);

		$this->assertNull(actual: $this->masker()->maskedResponse(stored: $stored));

	}//end testNothingToMaskGivesNull()

	/**
	 * A body that is not UTF-8 text is not read as JSON.
	 *
	 * @return void
	 */
	public function testNonUtf8BodyIsNotMasked(): void {
		$stored = json_encode(['headers' => [], 'body' => '{"access_token":"x"}', 'encoding' => 'base64']);

		$this->assertNull(actual: $this->masker()->maskedResponse(stored: $stored));

	}//end testNonUtf8BodyIsNotMasked()

	/**
	 * Empty, non-string and non-JSON columns are left alone.
	 *
	 * @return void
	 */
	public function testUnreadableColumnsGiveNull(): void {
		$masker = $this->masker();

		$this->assertNull(actual: $masker->maskedResponse(stored: ''));
		$this->assertNull(actual: $masker->maskedResponse(stored: null));
		$this->assertNull(actual: $masker->maskedResponse(stored: 'not json'));

	}//end testUnreadableColumnsGiveNull()

	/**
	 * A masked response that cannot be encoded again is left alone.
	 *
	 * @return void
	 */
	public function testAMaskedResponseThatCannotBeEncodedGivesNull(): void {
		$stored = json_encode(['headers' => ['Authorization' => 'Bearer secret-token'], 'body' => '']);
		$this->assertNotNull(actual: $this->masker()->maskedResponse(stored: $stored));

		FunctionShadow::override(name: 'json_encode', override: static fn (): bool => false);

		$this->assertNull(actual: $this->masker()->maskedResponse(stored: $stored));

	}//end testAMaskedResponseThatCannotBeEncodedGivesNull()

	/**
	 * Every shadow is pass-through again for the next test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();

	}//end tearDown()
}//end class
