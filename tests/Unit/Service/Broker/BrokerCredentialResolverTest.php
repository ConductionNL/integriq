<?php

/**
 * A broker's credential reference is resolved into a password or a token at publish time.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Broker
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/events-cloudevents/spec.md#requirement-broker-credentials-are-a-credential-reference-resolved-at-publish-req-ebsc-003
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Broker;

use OCA\Integriq\Service\Broker\BrokerCredentialResolver;
use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Where the resolved secret lands in a broker's settings.
 */
#[CoversClass(BrokerCredentialResolver::class)]
final class BrokerCredentialResolverTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	/**
	 * The brokered-call service double.
	 *
	 * @var BrokeredCallServiceInterface&MockObject
	 */
	private BrokeredCallServiceInterface&MockObject $brokeredCalls;

	protected function setUp(): void {
		$this->brokeredCalls = $this->createMock(type: BrokeredCallServiceInterface::class);
	}//end setUp()

	public function testSettingsWithoutAReferenceComeBackUntouched(): void {
		$this->brokeredCalls->expects($this->never())->method('resolveCredentialRef');
		$settings = ['host' => 'mq.example', 'username' => 'ada'];

		$resolved = (new BrokerCredentialResolver(brokeredCalls: $this->brokeredCalls))
			->resolve(brokerId: 'kafka', settings: $settings);

		$this->assertSame(expected: $settings, actual: $resolved);
	}//end testSettingsWithoutAReferenceComeBackUntouched()

	public function testAnEmptyReferenceIsTreatedAsNoReference(): void {
		$this->brokeredCalls->expects($this->never())->method('resolveCredentialRef');
		$settings = ['host' => 'mq.example', 'credentialRef' => []];

		$resolved = (new BrokerCredentialResolver(brokeredCalls: $this->brokeredCalls))
			->resolve(brokerId: 'kafka', settings: $settings);

		$this->assertSame(expected: $settings, actual: $resolved);
	}//end testAnEmptyReferenceIsTreatedAsNoReference()

	public function testRabbitMqGetsThePasswordAndTheReferenceIsDropped(): void {
		$this->brokeredCalls->expects($this->once())->method('resolveCredentialRef')
			->with(ref: ['credentialId' => 'c-1'])
			->willReturn('s3cret');

		$resolved = (new BrokerCredentialResolver(brokeredCalls: $this->brokeredCalls))->resolve(
			brokerId: 'rabbitmq',
			settings: ['host' => 'mq.example', 'credentialRef' => ['credentialId' => 'c-1']]
		);

		$this->assertSame(expected: ['host' => 'mq.example', 'password' => 's3cret'], actual: $resolved);
	}//end testRabbitMqGetsThePasswordAndTheReferenceIsDropped()

	public function testAnotherBrokerWithAUsernameGetsAPassword(): void {
		$this->brokeredCalls->method('resolveCredentialRef')->willReturn('s3cret');

		$resolved = (new BrokerCredentialResolver(brokeredCalls: $this->brokeredCalls))->resolve(
			brokerId: 'kafka',
			settings: ['username' => ' ada ', 'credentialRef' => ['credentialName' => 'kafka-ada']]
		);

		$this->assertSame(expected: 's3cret', actual: $resolved['password']);
		$this->assertArrayNotHasKey(key: 'token', array: $resolved);
		$this->assertArrayNotHasKey(key: 'credentialRef', array: $resolved);
	}//end testAnotherBrokerWithAUsernameGetsAPassword()

	public function testAnotherBrokerWithoutAUsernameGetsAToken(): void {
		$this->brokeredCalls->method('resolveCredentialRef')->willReturn('tok-123');

		$resolved = (new BrokerCredentialResolver(brokeredCalls: $this->brokeredCalls))->resolve(
			brokerId: 'nats',
			settings: ['username' => '   ', 'credentialRef' => ['credentialName' => 'nats-token']]
		);

		$this->assertSame(expected: 'tok-123', actual: $resolved['token']);
		$this->assertArrayNotHasKey(key: 'password', array: $resolved);
	}//end testAnotherBrokerWithoutAUsernameGetsAToken()

	public function testAFailedResolutionPassesThrough(): void {
		$this->brokeredCalls->method('resolveCredentialRef')
			->willThrowException(new BrokeredCallConfigurationException(message: 'no such credential'));

		$this->expectException(exception: BrokeredCallConfigurationException::class);

		(new BrokerCredentialResolver(brokeredCalls: $this->brokeredCalls))->resolve(
			brokerId: 'nats',
			settings: ['credentialRef' => ['credentialId' => 'missing']]
		);
	}//end testAFailedResolutionPassesThrough()
}//end class
