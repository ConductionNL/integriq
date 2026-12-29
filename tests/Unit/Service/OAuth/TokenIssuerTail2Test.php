<?php

/**
 * Tail coverage tests for TokenIssuer.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OAuth
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OAuth;

use OCA\Integriq\Service\OAuth\IssuerKeyService;
use OCA\Integriq\Service\OAuth\OAuthError;
use OCA\Integriq\Service\OAuth\TokenIssuer;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Covers the empty client id, a non-entity find result and a signing failure.
 */
#[CoversClass(\OCA\Integriq\Service\OAuth\TokenIssuer::class)]
final class TokenIssuerTail2Test extends TestCase {

	private ObjectService&MockObject $objects;

	private IssuerKeyService&MockObject $issuerKey;

	private TokenIssuer $issuer;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->issuerKey = $this->createMock(IssuerKeyService::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1794000000);
		$this->issuer = new TokenIssuer($this->objects, $this->issuerKey, $time);
	}//end setUp()

	/**
	 * Issue and return the OAuthError it throws.
	 *
	 * @param string $clientId The client id.
	 *
	 * @return OAuthError
	 */
	private function issueError(string $clientId): OAuthError {
		try {
			$this->issuer->issue(grantType: 'client_credentials', clientId: $clientId, clientSecret: 's3cret');
		} catch (OAuthError $error) {
			return $error;
		}

		$this->fail('Expected an OAuthError.');
	}//end issueError()

	/**
	 * An empty client id is refused without ever querying OpenRegister.
	 *
	 * @return void
	 */
	public function testEmptyClientIdIsInvalidClientWithoutLookup(): void {
		$this->objects->expects($this->never())->method('find');

		$error = $this->issueError('');

		$this->assertSame('invalid_client', $error->error);
		$this->assertSame(401, $error->status);
	}//end testEmptyClientIdIsInvalidClientWithoutLookup()

	/**
	 * A find that answers no ObjectEntity is an unknown client.
	 *
	 * @return void
	 */
	public function testNonEntityFindResultIsInvalidClient(): void {
		$this->objects->expects($this->once())->method('find')->willReturn(null);

		$error = $this->issueError('c-ghost');

		$this->assertSame('invalid_client', $error->error);
	}//end testNonEntityFindResultIsInvalidClient()

	/**
	 * A signing failure surfaces as temporarily_unavailable with HTTP 503.
	 *
	 * @return void
	 */
	public function testSigningFailureIsTemporarilyUnavailable(): void {
		$consumer = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'authorizationType' => 'client_credentials',
				'clientSecretHash' => password_hash('s3cret', PASSWORD_DEFAULT),
				'scopes' => ['read'],
			],
			'c-partner'
		);
		$this->objects->method('find')->willReturn($consumer);
		$this->issuerKey->method('hasKey')->willReturn(true);
		$this->issuerKey->method('issuerUrl')->willReturn('https://cloud.example.nl');
		$this->issuerKey->method('sign')->willThrowException(new RuntimeException('HSM offline'));

		$error = $this->issueError('c-partner');

		$this->assertSame('temporarily_unavailable', $error->error);
		$this->assertSame('HSM offline', $error->description);
		$this->assertSame(503, $error->status);
	}//end testSigningFailureIsTemporarilyUnavailable()
}//end class
