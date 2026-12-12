<?php

/**
 * Integriq CallService: a source configured from a credential (integriq#2103).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\Call\CallPreparation;
use OCA\Integriq\Service\Call\CallRequest;
use OCA\Integriq\Service\CallService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The base URL and readable fields of a source come from a credential.
 */
class CallServiceCredentialLocationTest extends TestCase {

	/**
	 * A CallService with the given broker service, built without its constructor.
	 *
	 * @param BrokeredCallService $broker The broker service double.
	 *
	 * @return CallService
	 */
	private function service(BrokeredCallService $broker): CallService {
		$service  = (new ReflectionClass(CallService::class))->newInstanceWithoutConstructor();
		$property = new ReflectionProperty(CallService::class, 'brokeredCallService');
		$property->setAccessible(true);
		$property->setValue($service, $broker);

		return $service;
	}//end service()

	/**
	 * A configuration.location placeholder becomes the source location and leaves the request options.
	 *
	 * @return void
	 */
	public function testTheCredentialUrlBecomesTheSourceLocation(): void {
		$placeholder = ['credentialRef' => ['credentialId' => 'uuid', 'field' => 'url']];

		$broker = $this->createMock(BrokeredCallService::class);
		$broker->method('hasCredentialRef')->willReturn(false);
		$broker->method('hasInjectableCredentials')->willReturn(false);
		$broker->method('hasInjectableTlsIdentity')->willReturn(false);
		$broker->method('hasInjectableConfiguration')->willReturn(true);
		$broker->method('hydrateInjectableConfiguration')->willReturnCallback(
			static function (array $config): array {
				$config['location'] = 'https://zgw.example.nl/api';

				return $config;
			}
		);

		$source = new ObjectEntity();
		$source->setObject(['location' => '', 'configuration' => ['location' => $placeholder]]);

		$run             = new CallPreparation(source: $source, request: new CallRequest());
		$run->sourceData = $source->getObject();
		$run->config     = ['location' => $placeholder, 'headers' => []];

		$method = new ReflectionMethod(CallService::class, 'resolveCredentials');
		$method->setAccessible(true);

		$this->assertFalse($method->invoke($this->service(broker: $broker), $run));
		$this->assertSame('https://zgw.example.nl/api', $run->sourceData['location']);
		$this->assertArrayNotHasKey('location', $run->config);
		$this->assertSame(['headers' => []], $run->config);
	}//end testTheCredentialUrlBecomesTheSourceLocation()

	/**
	 * The "no location" guard accepts a source whose URL comes from a credential, and only that.
	 *
	 * @return void
	 */
	public function testTheLocationGuardAcceptsACredentialUrl(): void {
		$method = new ReflectionMethod(CallService::class, 'locationFromCredential');
		$method->setAccessible(true);
		$service = $this->service(broker: $this->createMock(BrokeredCallService::class));

		$ref = ['credentialRef' => ['credentialId' => 'uuid', 'field' => 'url']];
		$this->assertTrue($method->invoke($service, ['configuration' => ['location' => $ref]]));
		$this->assertFalse($method->invoke($service, ['configuration' => ['location' => 'https://x.nl']]));
		$this->assertFalse($method->invoke($service, ['configuration' => []]));
		$this->assertFalse($method->invoke($service, ['configuration' => ['location' => ['credentialRef' => [], 'x' => 1]]]));
	}//end testTheLocationGuardAcceptsACredentialUrl()

	/**
	 * Without readable placeholders nothing is hydrated and nothing changes.
	 *
	 * @return void
	 */
	public function testNothingHappensWithoutPlaceholders(): void {
		$broker = $this->createMock(BrokeredCallService::class);
		$broker->method('hasInjectableConfiguration')->willReturn(false);
		$broker->expects($this->never())->method('hydrateInjectableConfiguration');

		$source = new ObjectEntity();
		$source->setObject(['location' => 'https://x.nl', 'configuration' => []]);
		$run             = new CallPreparation(source: $source, request: new CallRequest());
		$run->sourceData = $source->getObject();
		$run->config     = ['headers' => []];

		$method = new ReflectionMethod(CallService::class, 'hydrateReadableConfiguration');
		$method->setAccessible(true);

		$this->assertFalse($method->invoke($this->service(broker: $broker), $run));
		$this->assertSame('https://x.nl', $run->sourceData['location']);
	}//end testNothingHappensWithoutPlaceholders()
}//end class
