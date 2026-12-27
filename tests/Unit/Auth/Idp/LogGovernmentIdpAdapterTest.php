<?php

/**
 * Unit tests for LogGovernmentIdpAdapter: the dormant adapter refuses and logs
 * who asked, never what the identity provider sent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#scenario-the-refusal-names-no-assertion-contents
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\LogGovernmentIdpAdapter;
use OCA\Integriq\Exception\IdpAssertionException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * The dormant adapter's refusal log.
 */
class LogGovernmentIdpAdapterTest extends TestCase {

	/**
	 * A raw assertion a callback could carry: a BSN and a signed SAML body.
	 *
	 * @var string
	 */
	private const RAW = '<saml:Assertion><saml:NameID>s00000000:999993653</saml:NameID></saml:Assertion>';

	/**
	 * A logger that keeps every line.
	 *
	 * @return AbstractLogger
	 */
	private function logger(): AbstractLogger {
		return new class extends AbstractLogger {
			/**
			 * @var array<int,array{0:string,1:string,2:array}>
			 */
			public array $lines = [];

			/**
			 * Keep the line.
			 *
			 * @param mixed              $level   The level.
			 * @param string|\Stringable $message The message.
			 * @param array              $context The context.
			 *
			 * @return void
			 */
			public function log($level, string|\Stringable $message, array $context=[]): void {
				$this->lines[] = [(string)$level, (string)$message, $context];
			}
		};
	}//end logger()

	/**
	 * A callback with a raw assertion is refused; the log names the provider,
	 * the call and the tenant, and nothing of the payload.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#scenario-the-refusal-names-no-assertion-contents
	 */
	public function testARefusedCallbackLogsWhoAskedAndNothingOfThePayload(): void {
		$logger  = $this->logger();
		$adapter = new LogGovernmentIdpAdapter(logger: $logger, providerId: 'eherkenning');

		try {
			$adapter->readAssertion(callback: ['SAMLResponse' => base64_encode(self::RAW), 'raw' => self::RAW, 'organisation' => 'gemeente-x']);
			$this->fail('The dormant adapter must refuse');
		} catch (IdpAssertionException $exception) {
			$this->assertStringNotContainsString('999993653', $exception->getMessage());
		}

		$this->assertCount(1, $logger->lines);
		[$level, $message, $context] = $logger->lines[0];
		$this->assertSame('warning', $level);
		$this->assertSame(['provider', 'call', 'organisation', 'consumer'], array_keys($context));
		$this->assertSame('eherkenning', $context['provider']);
		$this->assertSame('readAssertion', $context['call']);

		$logged = $message . json_encode($context);
		foreach (['999993653', 'saml:', 'NameID', base64_encode(self::RAW)] as $fragment) {
			$this->assertStringNotContainsString($fragment, $logged);
		}

	}//end testARefusedCallbackLogsWhoAskedAndNothingOfThePayload()

	/**
	 * A start is refused with the tenant and consumer in the log, and none of
	 * the other context it was handed.
	 *
	 * @return void
	 */
	public function testARefusedStartLogsTheTenantAndConsumerOnly(): void {
		$logger  = $this->logger();
		$adapter = new LogGovernmentIdpAdapter(logger: $logger);

		try {
			$adapter->beginAuthentication(
				context: ['organisation' => 'gemeente-x', 'consumer' => 'portaliq', 'returnUrl' => 'https://portal.example/back', 'assertion' => self::RAW]
			);
			$this->fail('The dormant adapter must refuse');
		} catch (IdpAssertionException) {
			// Refused, as it must be.
		}

		$context = $logger->lines[0][2];
		$this->assertSame(
			['provider' => 'digid', 'call' => 'beginAuthentication', 'organisation' => 'gemeente-x', 'consumer' => 'portaliq'],
			$context
		);

	}//end testARefusedStartLogsTheTenantAndConsumerOnly()
}//end class
