<?php

/**
 * BrokerWebhookSecretsTest: a provider secret is written by credential id or by credential name.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\SourceWebhook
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

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\Integriq\Service\SourceWebhook\BrokerWebhookSecrets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-provider-secret-is-stored-by-credential-name-or-the-registration-is-undone
 */
#[CoversClass(\OCA\Integriq\Service\SourceWebhook\BrokerWebhookSecrets::class)]
final class BrokerWebhookSecretsTest extends TestCase {

	/**
	 * The credential ids the broker was asked to rewrite.
	 *
	 * @var array<int, string>
	 */
	private array $rewritten = [];

	/**
	 * Skip when OpenRegister's request class is not on the autoload path.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists('OCA\OpenRegister\Service\Credential\InjectableSecretRequest') === false) {
			self::markTestSkipped(message: 'OpenRegister is not on the autoload path.');
		}
	}//end setUp()

	/**
	 * The secrets over a broker that records rewrites and a name resolver.
	 *
	 * @param callable $resolve Resolves a reference to a credential id.
	 *
	 * @return BrokerWebhookSecrets
	 */
	private function secrets(callable $resolve): BrokerWebhookSecrets {
		$calls = $this->createMock(originalClassName: BrokeredCallServiceInterface::class);
		$calls->method('credentialIdOf')->willReturnCallback(callback: $resolve);

		$broker    = new class ($this->rewritten) {
			/**
			 * @param array<int, string> $seen The rewritten ids, by reference.
			 */
			public function __construct(private array &$seen) {
			}

			/**
			 * @param object $request The request.
			 * @param string $secret  The secret.
			 *
			 * @return void
			 */
			public function rewriteInjectable(object $request, string $secret): void {
				$this->seen[] = $request->credentialId;
			}
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn(value: $broker);

		return new BrokerWebhookSecrets(brokeredCalls: $calls, container: $container);
	}//end secrets()

	/**
	 * A reference by name is resolved to its id before the write.
	 *
	 * @return void
	 */
	public function testANameIsResolvedToItsId(): void {
		$secrets = $this->secrets(resolve: static fn (array $ref): string => (['hook-secret' => 'uuid-1'][$ref['credentialName'] ?? ''] ?? ''));

		self::assertTrue(condition: $secrets->write(ref: ['credentialName' => 'hook-secret'], secret: 's'));
		self::assertSame(expected: ['uuid-1'], actual: $this->rewritten);
	}//end testANameIsResolvedToItsId()

	/**
	 * A reference by id is written as is.
	 *
	 * @return void
	 */
	public function testAnIdIsWrittenAsIs(): void {
		$secrets = $this->secrets(resolve: static fn (array $ref): string => 'never');

		self::assertTrue(condition: $secrets->write(ref: ['credentialId' => 'uuid-2'], secret: 's'));
		self::assertSame(expected: ['uuid-2'], actual: $this->rewritten);
	}//end testAnIdIsWrittenAsIs()

	/**
	 * A name that names no credential is a refused write, not an exception.
	 *
	 * @return void
	 */
	public function testAnUnknownNameIsRefused(): void {
		$secrets = $this->secrets(
			resolve: static function (array $ref): string {
				throw new BrokeredCallConfigurationException(message: 'No such credential.');
			}
		);

		self::assertFalse(condition: $secrets->write(ref: ['credentialName' => 'missing'], secret: 's'));
		self::assertSame(expected: [], actual: $this->rewritten);
	}//end testAnUnknownNameIsRefused()
}//end class
