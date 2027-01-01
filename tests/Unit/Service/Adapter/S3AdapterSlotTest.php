<?php

/**
 * The S3 reference adapter is reached through OpenRegister's integration registry by its slot slug.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-reference-s3-adapter-proves-the-registration-pattern
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter;

use OCA\Integriq\Service\Adapter\AbstractCategoryAdapterProvider;
use OCA\Integriq\Service\Adapter\DataInfra\S3Adapter;
use OCA\Integriq\Service\ServiceBindings;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCA\OpenRegister\Service\Integration\IntegrationProvider;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A sibling app looks up `data-infra-s3` and writes through the broker, typed only by OpenRegister's contract.
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-reference-s3-adapter-proves-the-registration-pattern
 */
class S3AdapterSlotTest extends TestCase {

	/**
	 * Boot hands the adapter to the registry; the slug resolves to an OpenRegister provider that writes via the broker.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-reference-s3-adapter-proves-the-registration-pattern
	 */
	public function testTheSlotSlugResolvesToABrokeredAdapter(): void {
		$broker = $this->createMock(CredentialBrokerService::class);
		$broker->expects($this->once())
			->method('request')
			->with(
				credentialId: 'cred-uuid-s3',
				appId: 'integriq',
				method: 'PUT',
				path: '/archive/2026/report.pdf',
				headers: [],
				body: 'pdf-bytes'
			)
			->willReturn(['status' => 200, 'headers' => [], 'body' => '']);

		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('cred-uuid-s3');
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$s3 = new S3Adapter(credentialBroker: $broker, appConfig: $appConfig, logger: $this->createStub(LoggerInterface::class), l10n: $l10n);
		$this->assertInstanceOf(AbstractCategoryAdapterProvider::class, $s3);

		$container = new class($s3, $this) {
			/**
			 * Constructor.
			 *
			 * @param S3Adapter $s3   The real S3 adapter.
			 * @param TestCase  $test The test, for stubs of the other providers.
			 */
			public function __construct(private readonly S3Adapter $s3, private readonly TestCase $test) {
			}

			/**
			 * The S3 adapter for its class, a stub with an empty id for any other provider.
			 *
			 * @param string $id The class.
			 *
			 * @return object
			 */
			public function get(string $id): object {
				if ($id === S3Adapter::class) {
					return $this->s3;
				}

				return (new \ReflectionClass($id))->newInstanceWithoutConstructor();
			}
		};

		// OpenRegister's registry keys providers by their id; a sibling app asks it by slug.
		$registry = new class {
			/**
			 * The providers by id.
			 *
			 * @var array<string, object>
			 */
			public array $byId = [];

			/**
			 * Register a provider under its id.
			 *
			 * @param object $provider The provider.
			 *
			 * @return void
			 */
			public function addProvider(object $provider): void {
				if ($provider instanceof S3Adapter) {
					$this->byId[$provider->getId()] = $provider;
				}
			}
		};

		ServiceBindings::addIntegrationProviders(container: $container, registry: $registry);

		$provider = $registry->byId['data-infra-s3'] ?? null;
		$this->assertInstanceOf(IntegrationProvider::class, $provider, 'the slug resolves to an OpenRegister IntegrationProvider');
		$this->assertSame($s3, $provider);

		$written = $provider->create('register', 'schema', 'object-id', ['bucket' => 'archive', 'key' => '2026/report.pdf', 'content' => 'pdf-bytes']);
		$this->assertSame(['bucket' => 'archive', 'key' => '2026/report.pdf', 'status' => 200], $written);

	}//end testTheSlotSlugResolvesToABrokeredAdapter()

}//end class
