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
use OCA\Integriq\Service\AppRegistration\AppRegistrationCredentials;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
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

	public function testTheKeyAndThePersonalCredentialItNamedGo(): void {
		$deleted     = false;
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->expects(self::once())->method('forget')->with('cred-old', 'personal');

		$step = new RemoveGitHubAppConnectionKey(appConfig: $this->appConfig(value: '{"credentialId":"cred-old","slug":"app"}', deleted: $deleted), credentials: $credentials);
		$step->run(output: $this->createMock(IOutput::class));

		self::assertTrue($deleted);
		self::assertNotSame('', $step->getName());
	}//end testTheKeyAndThePersonalCredentialItNamedGo()

	public function testABrokerRefusalStillRemovesTheKey(): void {
		$deleted     = false;
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->method('forget')->willThrowException(new RuntimeException('refused'));
		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('warning');

		(new RemoveGitHubAppConnectionKey(appConfig: $this->appConfig(value: '{"credentialId":"cred-old"}', deleted: $deleted), credentials: $credentials))->run(output: $output);

		self::assertTrue($deleted);
	}//end testABrokerRefusalStillRemovesTheKey()

	public function testWithoutTheKeyNothingHappens(): void {
		$deleted     = false;
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->expects(self::never())->method('forget');

		(new RemoveGitHubAppConnectionKey(appConfig: $this->appConfig(value: null, deleted: $deleted), credentials: $credentials))->run(output: $this->createMock(IOutput::class));

		self::assertFalse($deleted);
	}//end testWithoutTheKeyNothingHappens()

	public function testAKeyWithoutACredentialIsRemovedAlone(): void {
		$deleted     = false;
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->expects(self::never())->method('forget');

		(new RemoveGitHubAppConnectionKey(appConfig: $this->appConfig(value: 'not json', deleted: $deleted), credentials: $credentials))->run(output: $this->createMock(IOutput::class));

		self::assertTrue($deleted);
	}//end testAKeyWithoutACredentialIsRemovedAlone()
}//end class
