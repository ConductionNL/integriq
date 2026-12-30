<?php

/**
 * The retired GitHub App screen's connection key and its credential go on upgrade.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\RemoveGitHubAppConnectionKey;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Tests for RemoveGitHubAppConnectionKey.
 */
final class RemoveGitHubAppConnectionKeyTest extends TestCase {
	/**
	 * An app config double holding the key's value, or nothing.
	 *
	 * @param string|null $value   The stored value, null when the key is absent.
	 * @param bool        $deleted Set when the key is deleted.
	 *
	 * @return IAppConfig
	 */
	private function appConfig(?string $value, bool &$deleted): IAppConfig {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->with('integriq', 'github_app_connection')->willReturn($value !== null);
		$config->method('getValueString')->willReturn((string) $value);
		$config->method('deleteKey')->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
			$deleted = ($app === 'integriq' && $key === 'github_app_connection');
		});

		return $config;
	}//end appConfig()

	/**
	 * A container answering a broker that records what it forgot, or refuses.
	 *
	 * @param object $broker The broker double.
	 *
	 * @return ContainerInterface
	 */
	private function container(object $broker): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('OCA\OpenRegister\Service\Credential\CredentialBrokerService')->willReturn($broker);

		return $container;
	}//end container()

	/**
	 * A broker double.
	 *
	 * @param bool $refuse Whether forget() throws.
	 *
	 * @return object
	 */
	private static function broker(bool $refuse=false): object {
		return new class($refuse) {
			/** @var list<array{0: string, 1: string}> */
			public array $forgotten = [];

			public function __construct(private readonly bool $refuse) {
			}

			public function forget(string $id, string $scope): void {
				if ($this->refuse === true) {
					throw new RuntimeException('refused');
				}

				$this->forgotten[] = [$id, $scope];
			}
		};
	}//end broker()

	public function testTheKeyAndThePersonalCredentialItNamedGo(): void {
		$deleted = false;
		$broker  = self::broker();

		$step = new RemoveGitHubAppConnectionKey(appConfig: $this->appConfig(value: '{"credentialId":"cred-old","slug":"app"}', deleted: $deleted), container: $this->container(broker: $broker));
		$step->run(output: $this->createMock(IOutput::class));

		self::assertTrue($deleted);
		self::assertSame([['cred-old', 'personal']], $broker->forgotten);
		self::assertNotSame('', $step->getName());
	}//end testTheKeyAndThePersonalCredentialItNamedGo()

	public function testABrokerRefusalStillRemovesTheKey(): void {
		$deleted = false;
		$output  = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('warning');

		(new RemoveGitHubAppConnectionKey(appConfig: $this->appConfig(value: '{"credentialId":"cred-old"}', deleted: $deleted), container: $this->container(broker: self::broker(refuse: true))))->run(output: $output);

		self::assertTrue($deleted);
	}//end testABrokerRefusalStillRemovesTheKey()

	public function testWithoutTheKeyNothingHappens(): void {
		$deleted = false;
		$broker  = self::broker();

		(new RemoveGitHubAppConnectionKey(appConfig: $this->appConfig(value: null, deleted: $deleted), container: $this->container(broker: $broker)))->run(output: $this->createMock(IOutput::class));

		self::assertSame([], $broker->forgotten);

		self::assertFalse($deleted);
	}//end testWithoutTheKeyNothingHappens()

	public function testAKeyWithoutACredentialIsRemovedAlone(): void {
		$deleted = false;
		$broker  = self::broker();

		(new RemoveGitHubAppConnectionKey(appConfig: $this->appConfig(value: 'not json', deleted: $deleted), container: $this->container(broker: $broker)))->run(output: $this->createMock(IOutput::class));

		self::assertSame([], $broker->forgotten);

		self::assertTrue($deleted);
	}//end testAKeyWithoutACredentialIsRemovedAlone()
}//end class
