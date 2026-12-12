<?php

/**
 * Unit tests for the brokered dispatch every static-credential SMS binding
 * shares: the refusals a vendor binding never reaches on its happy path.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Sms
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-cmcom-messagebird-and-twilio-send-through-the-sms-provider-seam-req-smsp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Sms;

use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Exception\SmsProviderException;
use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\Sms\BrokeredSmsProvider;
use OCA\Integriq\Service\Sms\DeliveryResult;
use OCA\Integriq\Service\Sms\SmsStatusCallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A minimal binding over the shared base exposes its protected helpers.
 */
#[CoversClass(BrokeredSmsProvider::class)]
#[UsesClass(SmsProviderException::class)]
class BrokeredSmsProviderTest extends TestCase {

	/**
	 * The broker seam.
	 *
	 * @var BrokeredCallService&MockObject
	 */
	private BrokeredCallService $broker;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The binding under test.
	 *
	 * @var BrokeredSmsProvider
	 */
	private BrokeredSmsProvider $provider;

	/**
	 * A binding named "Acme SMS" over a mocked broker that has a credential.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->broker = $this->createMock(BrokeredCallService::class);
		$this->broker->method('hasCredentialRef')->willReturn(true);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->provider = new class($this->broker, $this->logger) extends BrokeredSmsProvider {
			/**
			 * @return string The id.
			 */
			public function getProviderId(): string {
				return 'acme';
			}

			/**
			 * @return string The name.
			 */
			public function getProviderName(): string {
				return 'Acme SMS';
			}

			/**
			 * @return array<string, mixed> The schema.
			 */
			public function getConfigSchema(): array {
				return [];
			}

			/**
			 * @param array  $sourceConfiguration The configuration.
			 * @param string $to                  The recipient.
			 * @param string $body                The body.
			 * @param array  $options             The options.
			 *
			 * @return DeliveryResult Never.
			 */
			public function send(array $sourceConfiguration, string $to, string $body, array $options = []): DeliveryResult {
				throw new RuntimeException('not used');
			}

			/**
			 * @param array  $sourceConfiguration The configuration.
			 * @param string $providerMessageId   The id.
			 *
			 * @return DeliveryResult Never.
			 */
			public function fetchStatus(array $sourceConfiguration, string $providerMessageId): DeliveryResult {
				throw new RuntimeException('not used');
			}

			/**
			 * @return boolean Whether callbacks are signed.
			 */
			public function signsStatusCallbacks(): bool {
				return false;
			}

			/**
			 * @param array             $sourceConfiguration The configuration.
			 * @param SmsStatusCallback $callback            The callback.
			 *
			 * @return DeliveryResult Never.
			 */
			public function readStatusCallback(array $sourceConfiguration, SmsStatusCallback $callback): DeliveryResult {
				throw new RuntimeException('not used');
			}

			/**
			 * Exposes dispatch().
			 *
			 * @return string The body.
			 */
			public function callDispatch(): string {
				return $this->dispatch(['authentication' => ['credentialRef' => ['id' => 'c1']]], 'POST', 'https://sms.example/send', ['json' => []]);
			}

			/**
			 * Exposes decode().
			 *
			 * @param string $body The body.
			 *
			 * @return array The decoded body.
			 */
			public function callDecode(string $body): array {
				return $this->decode($body);
			}

			/**
			 * Exposes requiredField().
			 *
			 * @param array  $decoded The decoded body.
			 * @param string $field   The field.
			 *
			 * @return string The value.
			 */
			public function callRequiredField(array $decoded, string $field): string {
				return $this->requiredField($decoded, $field);
			}
		};
	}//end setUp()

	/**
	 * A broker configuration refusal becomes an SMS refusal carrying the broker's message.
	 *
	 * @return void
	 */
	public function testABrokerConfigurationRefusalIsPassedOn(): void {
		$refusal = new BrokeredCallConfigurationException('credential c1 is not shared with integriq');
		$this->broker->method('prepare')->willThrowException($refusal);
		$this->broker->expects($this->never())->method('dispatch');
		$this->logger->expects($this->never())->method('warning');

		try {
			$this->provider->callDispatch();
			$this->fail('a broker refusal must not send');
		} catch (SmsProviderException $exception) {
			$this->assertSame('credential c1 is not shared with integriq', $exception->getMessage());
			$this->assertSame($refusal, $exception->getPrevious());
		}
	}//end testABrokerConfigurationRefusalIsPassedOn()

	/**
	 * An unexpected transport failure is logged without the credential and wrapped, naming the vendor.
	 *
	 * @return void
	 */
	public function testAnUnexpectedTransportFailureIsLoggedAndWrapped(): void {
		$failure = new RuntimeException('connection reset');
		$this->broker->method('prepare')->willReturn(['credentialId' => 'c1', 'actingUserId' => null]);
		$this->broker->method('dispatch')->willThrowException($failure);
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringEndsWith('] unexpected transport failure'),
			['exception' => 'connection reset']
		);

		try {
			$this->provider->callDispatch();
			$this->fail('a transport failure must surface');
		} catch (SmsProviderException $exception) {
			$this->assertSame('The Acme SMS request failed unexpectedly: connection reset', $exception->getMessage());
			$this->assertSame($failure, $exception->getPrevious());
		}
	}//end testAnUnexpectedTransportFailureIsLoggedAndWrapped()

	/**
	 * A 2xx answer hands back its body.
	 *
	 * @return void
	 */
	public function testASuccessfulCallReturnsTheBody(): void {
		$this->broker->method('prepare')->willReturn(['credentialId' => 'c1', 'actingUserId' => 'alice']);
		$this->broker->expects($this->once())->method('dispatch')
			->with('c1', 'alice', 'POST', 'https://sms.example/send', $this->anything())
			->willReturn(new Response(201, [], '{"id":"m-1"}'));

		$this->assertSame('{"id":"m-1"}', $this->provider->callDispatch());
	}//end testASuccessfulCallReturnsTheBody()

	/**
	 * A body that is not a JSON object is refused, naming the vendor.
	 *
	 * @return void
	 */
	public function testABodyThatIsNotJsonIsRefused(): void {
		$this->assertSame(['id' => 'm-1'], $this->provider->callDecode('{"id":"m-1"}'));

		$this->expectException(SmsProviderException::class);
		$this->expectExceptionMessage('Acme SMS returned a response that is not a JSON object.');
		$this->provider->callDecode('<html>');
	}//end testABodyThatIsNotJsonIsRefused()

	/**
	 * A missing, empty or non-scalar required field is refused, naming the field.
	 *
	 * @return void
	 */
	public function testAMissingRequiredFieldIsRefused(): void {
		$this->assertSame('7', $this->provider->callRequiredField(['id' => 7], 'id'));

		foreach ([[], ['id' => ''], ['id' => ['nested']]] as $decoded) {
			try {
				$this->provider->callRequiredField($decoded, 'id');
				$this->fail('a missing id must be refused');
			} catch (SmsProviderException $exception) {
				$this->assertSame('Acme SMS returned no `id`.', $exception->getMessage());
			}
		}
	}//end testAMissingRequiredFieldIsRefused()
}//end class
