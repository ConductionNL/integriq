<?php

/**
 * The bridge with a consumer source other than integriq's own.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Consumer
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Consumer;

use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Service\Auth\ClientCertificate;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Tests\Helpers\OpenRegisterCredentials;
use OCA\OpenRegister\Service\Consumer\ConsumerSource;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A source that is not integriq's pins no certificate and is not handed the token.
 */
#[CoversClass(OpenRegisterCredentialBridge::class)]
final class OpenRegisterCredentialBridgeForeignSourceTest extends TestCase {

	/**
	 * The bridge with a foreign consumer source in place.
	 *
	 * @param ConsumerSource $source The source.
	 *
	 * @return OpenRegisterCredentialBridge
	 */
	private function bridgeWith(ConsumerSource $source): OpenRegisterCredentialBridge {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->createMock(ICache::class));

		$bridge = OpenRegisterCredentials::bridge(
			$this->createMock(IUserManager::class),
			$this->createMock(IUserSession::class),
			$this->createMock(ORObjectService::class),
			$this->createMock(IGroupManager::class),
			$cacheFactory,
			$this->createMock(IRequest::class)
		);
		(new ReflectionProperty(OpenRegisterCredentialBridge::class, 'consumerSource'))->setValue($bridge, $source);

		return $bridge;
	}//end bridgeWith()

	/**
	 * A foreign source pins no certificate, so the certificate is refused as unpinned.
	 *
	 * @return void
	 */
	public function testAForeignSourcePinsNoCertificate(): void {
		$bridge = $this->bridgeWith(source: $this->createMock(ConsumerSource::class));
		$certificate = new ClientCertificate(
			pem: '-----BEGIN CERTIFICATE-----',
			fingerprint: 'ab:cd',
			subject: 'CN=x',
			issuer: 'CN=ca',
			validFrom: 0,
			validTo: 1
		);

		try {
			$bridge->authorizeClientCertificate(certificate: $certificate);
			$this->fail('An unpinned certificate was accepted.');
		} catch (AuthenticationException $exception) {
			$this->assertSame('The client certificate is not pinned to a consumer', $exception->getMessage());
		}

		$this->assertNull($bridge->getResolvedConsumer());
	}//end testAForeignSourcePinsNoCertificate()

	/**
	 * A foreign source is asked for the issuer but never handed the token's header and claims.
	 *
	 * @return void
	 */
	public function testAForeignSourceIsNotPresentedTheToken(): void {
		$source = $this->createMock(ConsumerSource::class);
		$source->expects($this->atLeastOnce())->method('findByIssuer')->with('zaaksysteem')->willReturn(null);
		$encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
		$token = $encode('{"alg":"HS256","typ":"JWT"}') . '.' . $encode('{"iss":"zaaksysteem"}') . '.sig';

		$this->expectException(AuthenticationException::class);
		$this->bridgeWith(source: $source)->authorizeJwt(authorization: 'Bearer ' . $token);
	}//end testAForeignSourceIsNotPresentedTheToken()
}//end class
