<?php

/**
 * Unit tests for SmsProviderRegistry and UnknownSmsProvider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Sms
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Sms;

use OCA\Integriq\Exception\SmsProviderException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\Sms\CmComSmsProvider;
use OCA\Integriq\Service\Sms\LogSmsProvider;
use OCA\Integriq\Service\Sms\MessageBirdSmsProvider;
use OCA\Integriq\Service\Sms\SmsProviderRegistry;
use OCA\Integriq\Service\Sms\TwilioSmsProvider;
use OCA\Integriq\Service\Sms\UnknownSmsProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The registry resolves provider values against the real bindings.
 *
 *
 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-an-unknown-sms-provider-value-is-refused-req-smsp-002
 */
#[CoversClass(\OCA\Integriq\Service\Sms\SmsProviderRegistry::class)]
#[CoversClass(\OCA\Integriq\Service\Sms\UnknownSmsProvider::class)]
#[UsesClass(\OCA\Integriq\Service\Sms\BrokeredSmsProvider::class)]
#[UsesClass(\OCA\Integriq\Service\Sms\CmComSmsProvider::class)]
#[UsesClass(\OCA\Integriq\Service\Sms\MessageBirdSmsProvider::class)]
#[UsesClass(\OCA\Integriq\Service\Sms\TwilioSmsProvider::class)]
#[UsesClass(\OCA\Integriq\Service\Sms\LogSmsProvider::class)]
#[UsesClass(\OCA\Integriq\Exception\SmsProviderException::class)]
class SmsProviderRegistryTest extends TestCase {

	/**
	 * A registry over the real log and vendor bindings.
	 *
	 * @return SmsProviderRegistry The registry.
	 */
	private function registry(): SmsProviderRegistry {
		$broker = $this->createMock(BrokeredCallService::class);
		$logger = $this->createMock(LoggerInterface::class);

		return new SmsProviderRegistry(
			logProvider: new LogSmsProvider(),
			cmCom: new CmComSmsProvider($broker, $logger),
			messageBird: new MessageBirdSmsProvider($broker, $logger),
			twilio: new TwilioSmsProvider($broker, $logger)
		);
	}//end registry()

	/**
	 * No provider value means the log binding.
	 *
	 * @return void
	 */
	public function testNoValueResolvesToLog(): void {
		$registry = $this->registry();

		$this->assertInstanceOf(LogSmsProvider::class, $registry->resolve(providerId: null));
		$this->assertInstanceOf(LogSmsProvider::class, $registry->resolve(providerId: ''));
	}//end testNoValueResolvesToLog()

	/**
	 * Each vendor id resolves to its binding.
	 *
	 * @return void
	 */
	public function testEachIdResolvesToItsBinding(): void {
		$registry = $this->registry();

		$this->assertInstanceOf(CmComSmsProvider::class, $registry->resolve(providerId: 'cmcom'));
		$this->assertInstanceOf(MessageBirdSmsProvider::class, $registry->resolve(providerId: 'messagebird'));
		$this->assertInstanceOf(TwilioSmsProvider::class, $registry->resolve(providerId: 'twilio'));
		$this->assertSame(['log', 'cmcom', 'messagebird', 'twilio'], $registry->ids());
		$this->assertSame($registry->ids(), array_keys($registry->all()));
	}//end testEachIdResolvesToItsBinding()

	/**
	 * A mistyped value resolves to a binding that refuses to send, naming the value and the known ids.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#scenario-a-mistyped-provider-shows-as-a-failure-not-a-success
	 */
	public function testAMistypedValueRefusesToSendNamingIt(): void {
		$provider = $this->registry()->resolve(providerId: 'twillio');

		$this->assertInstanceOf(UnknownSmsProvider::class, $provider);
		$this->assertSame('twillio', $provider->getProviderId());
		$this->assertSame('Unknown provider "twillio"', $provider->getProviderName());
		$this->assertSame(['type' => 'object'], $provider->getConfigSchema());

		try {
			$provider->send([], '+31612345678', 'x');
			$this->fail('an unknown provider must not send');
		} catch (SmsProviderException $exception) {
			$this->assertSame('unknown_provider', $exception->getErrorCode());
			$this->assertSame(
				'Unknown SMS provider "twillio"; the SMS source must name one of: log, cmcom, messagebird, twilio.',
				$exception->getMessage()
			);
		}

		$this->expectException(SmsProviderException::class);
		$provider->fetchStatus([], 'id');
	}//end testAMistypedValueRefusesToSendNamingIt()

	/**
	 * Every binding is described, log first, with whether and how it takes status callbacks.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
	 */
	public function testDescribeAllNamesEachBindingAndItsCallbacks(): void {
		$registry = $this->registry();
		$described = $registry->describeAll();

		$this->assertSame(['log', 'cmcom', 'messagebird', 'twilio'], array_column($described, 'providerId'));
		$this->assertSame(
			['Sandbox / log (no network call)', 'CM.com', 'MessageBird', 'Twilio'],
			array_column($described, 'name')
		);
		$this->assertNull($described[0]['statusCallback'], 'the log binding takes no callbacks');
		$this->assertSame(['signed' => false], $described[1]['statusCallback']);
		$this->assertSame(['signed' => true], $described[2]['statusCallback']);
		$this->assertSame(['signed' => true], $described[3]['statusCallback']);
		$this->assertSame($registry->resolve(providerId: 'twilio')->getConfigSchema(), $described[3]['configSchema']);
		$this->assertSame(['type' => 'object', 'properties' => []], $described[0]['configSchema']);
	}//end testDescribeAllNamesEachBindingAndItsCallbacks()
}//end class
