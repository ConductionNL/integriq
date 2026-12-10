<?php

/**
 * A connector set shared from one instance to another without GitHub.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Integration\Sharing
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/configuration-export-import/spec.md#requirement-sharing-a-connector-set-does-not-need-github-req-cshr-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Integration\Sharing;

use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\ConfigurationImportPreviewServiceInterface;
use OCA\Integriq\Service\ConfigurationServiceInterface;
use OCA\Integriq\Service\Sharing\ConnectorSetShareableType;
use OCA\OpenRegister\Service\Config\BundleSigner;
use OCA\OpenRegister\Service\Config\FederatedConfigService;
use OCA\OpenRegister\Service\Config\FederatedConfigTransport;
use OCA\OpenRegister\Service\Config\ShareableConfigTypeRegistry;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Two instances, each with OpenRegister's real federated configuration service,
 * signer and type registry. Neither has a GitHub token, and any HTTP client or
 * broker use fails the test, so the share cannot reach github.com.
 *
 * Self-skips when OpenRegister's real sharing service is not on the autoload
 * path (the suite then runs against OpenRegister stubs only).
 *
 * @spec openspec/changes/archive/2026-12-10-platform-connector-set-sharing/tasks.md#task-3-no-github-and-no-credentials-on-the-way-blocked-on-task-2
 */
class ConnectorSetShareTest extends TestCase {

	private const TYPE = 'integriq.connectorset';

	private const PEER = 'gemeente-a.example';

	/**
	 * The connector set instance A exports.
	 *
	 * @var array<string, mixed>
	 */
	private const DOCUMENT = [
		'openapi' => '3.0.0',
		'components' => [
			'sources' => [
				'brokered-api' => [
					'slug' => 'brokered-api',
					'type' => 'api',
					'location' => 'https://brokered.invalid',
					'configuration' => [
						'authentication' => [
							'credentialRef' => ['credentialId' => '550e8400-e29b-41d4-a716-446655440000'],
						],
					],
				],
			],
		],
	];

	protected function setUp(): void {
		if (class_exists(FederatedConfigService::class) === false
			|| class_exists(BundleSigner::class) === false
			|| class_exists(ShareableConfigTypeRegistry::class) === false
		) {
			$this->markTestSkipped('OpenRegister\'s federated configuration service is not installed beside integriq.');
		}
	}//end setUp()

	public function testASignedSetInstallsOnAPeerWithoutGitHub(): void {
		$importedOnB = null;
		$a = $this->instance(config: [], exportsOrImports: function (ConfigurationServiceInterface $c) {
			$c->method('exportConfiguration')->willReturn(self::DOCUMENT);
			$c->expects($this->never())->method('importConfiguration');
		});
		$bundle = $a['signer']->sign($a['service']->bundle(self::TYPE, ['configuration' => 'cfg-1']));

		$b = $this->instance(
			config: [
				'federated_config_source_allowlist' => self::PEER,
				'federated_config_trusted_keys' => $a['signer']->publicKey(),
			],
			exportsOrImports: function (ConfigurationServiceInterface $c) use (&$importedOnB) {
				$c->expects($this->once())->method('importConfiguration')
					->willReturnCallback(function (array $oas) use (&$importedOnB): array {
						$importedOnB = $oas;
						return ['sources' => ['brokered-api' => 'uuid-on-b']];
					});
			}
		);

		$result = $b['service']->install(self::TYPE, $bundle, self::PEER);

		$this->assertSame(['sources' => ['brokered-api' => 'uuid-on-b']], $result['installed']);
		$this->assertSame(self::DOCUMENT['components'], $importedOnB['components']);
		$this->assertArrayNotHasKey('provenance', $importedOnB);
		$this->assertStringContainsString('550e8400-e29b-41d4-a716-446655440000', (string)json_encode($importedOnB));
	}//end testASignedSetInstallsOnAPeerWithoutGitHub()

	public function testAChangedSetIsRefusedAndWritesNothing(): void {
		$a = $this->instance(config: [], exportsOrImports: function (ConfigurationServiceInterface $c) {
			$c->method('exportConfiguration')->willReturn(self::DOCUMENT);
		});
		$bundle = $a['signer']->sign($a['service']->bundle(self::TYPE, ['configuration' => 'cfg-1']));
		$bundle['components']['sources']['brokered-api']['location'] = 'https://attacker.invalid';

		$b = $this->instance(
			config: [
				'federated_config_source_allowlist' => self::PEER,
				'federated_config_trusted_keys' => $a['signer']->publicKey(),
			],
			exportsOrImports: function (ConfigurationServiceInterface $c) {
				$c->expects($this->never())->method('importConfiguration');
			}
		);

		$this->expectException(RuntimeException::class);
		$b['service']->install(self::TYPE, $bundle, self::PEER);
	}//end testAChangedSetIsRefusedAndWritesNothing()

	/**
	 * One instance: its own app config, signer, registry with integriq's type,
	 * and an HTTP client and broker that fail the test when touched.
	 *
	 * @param array<string, string>                          $config           OpenRegister app config values.
	 * @param callable(ConfigurationServiceInterface): void  $exportsOrImports Configures the configuration service.
	 *
	 * @return array{service: FederatedConfigService, signer: BundleSigner}
	 */
	private function instance(array $config, callable $exportsOrImports): array {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') use (&$config): string {
				return ($config[$key] ?? $default);
			}
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$config): bool {
				$config[$key] = $value;
				return true;
			}
		);

		$http = $this->createMock(IClientService::class);
		$http->expects($this->never())->method('newClient');
		$broker = $this->createMock(CredentialBrokerService::class);
		$broker->expects($this->never())->method($this->anything());

		$configuration = $this->createMock(ConfigurationServiceInterface::class);
		$exportsOrImports($configuration);
		$preview = $this->createMock(ConfigurationImportPreviewServiceInterface::class);
		$preview->method('preview')->willReturn(['creates' => 1]);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(IUser::class));

		$registry = new ShareableConfigTypeRegistry(
			$this->createMock(IEventDispatcher::class),
			$this->createMock(LoggerInterface::class)
		);
		$registry->register(
			new ConnectorSetShareableType(
				$configuration,
				$preview,
				$this->createMock(ActionAuthServiceInterface::class),
				$session
			)
		);

		$signer = new BundleSigner($appConfig);

		return [
			'service' => new FederatedConfigService(
				new FederatedConfigTransport($broker, $signer, $http),
				$registry,
				$appConfig,
				$this->createMock(LoggerInterface::class)
			),
			'signer' => $signer,
		];
	}//end instance()
}//end class
