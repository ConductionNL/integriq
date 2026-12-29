<?php

/**
 * Unit tests for EudiOfferRowFactory.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Integriq\Service\EudiOfferRowFactory;
use OCA\Integriq\Service\WebhookSignatureService;
use PHPUnit\Framework\TestCase;

/**
 * The stored row of a new credential offer holds hashes of its secrets, never the secrets.
 *
 * @covers \OCA\Integriq\Service\EudiOfferRowFactory
 *
 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 */
class EudiOfferRowFactoryTest extends TestCase {

	/**
	 * Build the factory over a signature service that returns a fixed secret.
	 *
	 * @return EudiOfferRowFactory
	 */
	private function factory(): EudiOfferRowFactory {
		$signature = $this->createMock(originalClassName: WebhookSignatureService::class);
		$signature->method('generateSecret')->willReturn('signing-secret');

		return new EudiOfferRowFactory(signatureService: $signature);
	}//end factory()

	/**
	 * The validated input a new offer is built from.
	 *
	 * @param array<string, mixed> $override Values to replace.
	 *
	 * @return array<string, mixed>
	 */
	private function offer(array $override=[]): array {
		return array_merge(
			[
				'consumerId'        => 'consumer-1',
				'format'            => 'dc+sd-jwt',
				'subjectId'         => 'subject-1',
				'storedPayload'     => ['name' => 'Ada'],
				'organisationId'    => 'org-1',
				'assignment'        => ['statusListId' => 'list-1', 'index' => 7],
				'preAuthorizedCode' => 'plain-code',
				'expiresAt'         => new DateTimeImmutable('2027-01-01T10:00:00+00:00'),
			],
			$override
		);
	}//end offer()

	/**
	 * The row names who and what the offer is for, with the format's default configuration.
	 *
	 * @return void
	 */
	public function testRowCarriesSubjectFieldsAndTheFormatDefaultConfiguration(): void {
		$row = $this->factory()->build(data: [], offer: $this->offer());

		$this->assertSame(expected: 'consumer-1', actual: $row['consumerId']);
		$this->assertSame(expected: 'dc+sd-jwt', actual: $row['format']);
		$this->assertSame(expected: 'open-badges-3', actual: $row['credentialConfigurationId']);
		$this->assertSame(expected: ['name' => 'Ada'], actual: $row['credentialPayload']);
		$this->assertSame(expected: 'subject-1', actual: $row['subjectId']);
		$this->assertSame(expected: 'org-1', actual: $row['organisationId']);
	}//end testRowCarriesSubjectFieldsAndTheFormatDefaultConfiguration()

	/**
	 * A requested configuration wins over the default, and another format gets the diploma default.
	 *
	 * @return void
	 */
	public function testRequestedConfigurationWinsAndOtherFormatsGetTheDiplomaDefault(): void {
		$requested = $this->factory()->build(data: ['credentialConfigurationId' => 'custom'], offer: $this->offer());
		$other     = $this->factory()->build(data: [], offer: $this->offer(override: ['format' => 'jwt_vc_json']));

		$this->assertSame(expected: 'custom', actual: $requested['credentialConfigurationId']);
		$this->assertSame(expected: 'edci-diploma', actual: $other['credentialConfigurationId']);
	}//end testRequestedConfigurationWinsAndOtherFormatsGetTheDiplomaDefault()

	/**
	 * A missing organisation falls back to the default scope.
	 *
	 * @return void
	 */
	public function testMissingOrganisationFallsBackToTheDefaultScope(): void {
		$row = $this->factory()->build(data: [], offer: $this->offer(override: ['organisationId' => null]));

		$this->assertSame(expected: 'default', actual: $row['organisationId']);
	}//end testMissingOrganisationFallsBackToTheDefaultScope()

	/**
	 * Codes are stored as hashes; without a tx code none is required or hashed.
	 *
	 * @return void
	 */
	public function testCodesAreHashedAndNoTxCodeMeansNoRequirement(): void {
		$row = $this->factory()->build(data: [], offer: $this->offer());

		$this->assertSame(expected: hash('sha256', 'plain-code'), actual: $row['preAuthorizedCodeHash']);
		$this->assertFalse(condition: $row['txCodeRequired']);
		$this->assertNull(actual: $row['txCodeHash']);
		$this->assertSame(expected: 0, actual: $row['txCodeFailedAttempts']);
		$this->assertStringNotContainsString(needle: 'plain-code', haystack: json_encode($row));
	}//end testCodesAreHashedAndNoTxCodeMeansNoRequirement()

	/**
	 * A tx code is required and stored hashed; an empty one is not required.
	 *
	 * @return void
	 */
	public function testTxCodeIsRequiredAndHashedWhenGiven(): void {
		$given = $this->factory()->build(data: ['txCode' => '1234'], offer: $this->offer());
		$empty = $this->factory()->build(data: ['txCode' => ''], offer: $this->offer());

		$this->assertTrue(condition: $given['txCodeRequired']);
		$this->assertSame(expected: hash('sha256', '1234'), actual: $given['txCodeHash']);
		$this->assertFalse(condition: $empty['txCodeRequired']);
		$this->assertNull(actual: $empty['txCodeHash']);
	}//end testTxCodeIsRequiredAndHashedWhenGiven()

	/**
	 * The offer starts created, takes its status-list slot and formats its expiry.
	 *
	 * @return void
	 */
	public function testLifecycleFieldsStartCreatedWithItsStatusListSlot(): void {
		$row = $this->factory()->build(data: [], offer: $this->offer());

		$this->assertSame(expected: 'created', actual: $row['status']);
		$this->assertSame(expected: 'list-1', actual: $row['statusListId']);
		$this->assertSame(expected: 7, actual: $row['statusListIndex']);
		$this->assertSame(expected: '2027-01-01T10:00:00+00:00', actual: $row['expiresAt']);
	}//end testLifecycleFieldsStartCreatedWithItsStatusListSlot()

	/**
	 * A callback URL gets a signing secret; without one there is none.
	 *
	 * @return void
	 */
	public function testCallbackUrlGetsASigningSecretAndNoUrlGetsNone(): void {
		$with    = $this->factory()->build(data: ['callbackUrl' => 'https://example.org/hook'], offer: $this->offer());
		$without = $this->factory()->build(data: [], offer: $this->offer());

		$this->assertSame(expected: 'https://example.org/hook', actual: $with['callbackUrl']);
		$this->assertSame(expected: 'signing-secret', actual: $with['callbackSigningSecret']);
		$this->assertNull(actual: $without['callbackUrl']);
		$this->assertNull(actual: $without['callbackSigningSecret']);
	}//end testCallbackUrlGetsASigningSecretAndNoUrlGetsNone()
}//end class
