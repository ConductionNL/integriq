<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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

namespace OCA\Integriq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Integriq\Service\EudiIssuerKeyService;
use OCA\Integriq\Service\EudiOfferRowFactory;
use OCA\Integriq\Service\WebhookSignatureService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The stored row of a new credential offer: its subject, its hashed codes and its lifecycle.
 */
#[CoversClass(EudiOfferRowFactory::class)]
class EudiOfferRowFactoryTest extends TestCase {

	/**
	 * The signature service that mints a callback secret.
	 *
	 * @var WebhookSignatureService&MockObject
	 */
	private WebhookSignatureService $signatures;

	/**
	 * Build the signature double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->signatures = $this->createMock(WebhookSignatureService::class);
	}//end setUp()

	/**
	 * An offer as the service builds it before the row is made.
	 *
	 * @param array<string, mixed> $override Fields to replace.
	 *
	 * @return array<string, mixed> The offer.
	 */
	private function offer(array $override = []): array {
		return $override + [
			'consumerId' => 'consumer-1',
			'format' => 'dc+sd-jwt',
			'storedPayload' => ['name' => 'Sam'],
			'subjectId' => 'subject-1',
			'preAuthorizedCode' => 'pre-code',
			'assignment' => ['statusListId' => 'list-1', 'index' => 7],
			'expiresAt' => new DateTimeImmutable('2030-05-06T07:08:09+00:00'),
		];
	}//end offer()

	/**
	 * A plain offer carries its subject, the hashed code, no PIN and no callback.
	 *
	 * @return void
	 */
	public function testAPlainOfferHasHashedCodeNoPinAndNoCallback(): void {
		$this->signatures->expects($this->never())->method('generateSecret');

		$row = (new EudiOfferRowFactory(signatureService: $this->signatures))->build(data: [], offer: $this->offer());

		$this->assertSame('consumer-1', $row['consumerId']);
		$this->assertSame('open-badges-3', $row['credentialConfigurationId']);
		$this->assertSame(['name' => 'Sam'], $row['credentialPayload']);
		$this->assertSame(EudiIssuerKeyService::DEFAULT_ORGANISATION_SCOPE, $row['organisationId']);
		$this->assertSame(hash('sha256', 'pre-code'), $row['preAuthorizedCodeHash']);
		$this->assertFalse($row['txCodeRequired']);
		$this->assertNull($row['txCodeHash']);
		$this->assertSame(0, $row['txCodeFailedAttempts']);
		$this->assertSame('created', $row['status']);
		$this->assertSame(['list-1', 7], [$row['statusListId'], $row['statusListIndex']]);
		$this->assertNull($row['callbackUrl']);
		$this->assertNull($row['callbackSigningSecret']);
		$this->assertSame('2030-05-06T07:08:09+00:00', $row['expiresAt']);
	}//end testAPlainOfferHasHashedCodeNoPinAndNoCallback()

	/**
	 * A PIN is stored hashed and marked required; a callback address gets a fresh signing secret.
	 *
	 * @return void
	 */
	public function testAPinIsHashedAndACallbackGetsASigningSecret(): void {
		$this->signatures->expects($this->once())->method('generateSecret')->willReturn('secret-1');

		$row = (new EudiOfferRowFactory(signatureService: $this->signatures))->build(
			data: ['txCode' => '1234', 'callbackUrl' => 'https://example.test/hook', 'credentialConfigurationId' => 'my-config'],
			offer: $this->offer(['organisationId' => 'org-9', 'format' => 'jwt_vc_json'])
		);

		$this->assertTrue($row['txCodeRequired']);
		$this->assertSame(hash('sha256', '1234'), $row['txCodeHash']);
		$this->assertSame('https://example.test/hook', $row['callbackUrl']);
		$this->assertSame('secret-1', $row['callbackSigningSecret']);
		$this->assertSame('my-config', $row['credentialConfigurationId']);
		$this->assertSame('org-9', $row['organisationId']);
	}//end testAPinIsHashedAndACallbackGetsASigningSecret()

	/**
	 * An empty or non-string PIN does not make the offer require one.
	 *
	 * @return void
	 */
	public function testAnEmptyPinIsNotRequired(): void {
		$factory = new EudiOfferRowFactory(signatureService: $this->signatures);

		foreach (['', 1234, null] as $txCode) {
			$row = $factory->build(data: ['txCode' => $txCode], offer: $this->offer());
			$this->assertFalse($row['txCodeRequired']);
			$this->assertNull($row['txCodeHash']);
		}
	}//end testAnEmptyPinIsNotRequired()
}//end class
