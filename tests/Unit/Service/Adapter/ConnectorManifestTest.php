<?php

/**
 * Tests for the connector entries read from the app manifest.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter;

use OCA\Integriq\Service\Adapter\ConnectorManifest;
use OCA\Integriq\Service\Adapter\DataInfra\DatabaseAdapter;
use OCA\Integriq\Service\Adapter\DataInfra\S3Adapter;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseConnectionFactoryInterface;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The manifest entry is the adapter's contract (REQ-DIC-002, ADR-031).
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
 */
class ConnectorManifestTest extends TestCase {

	/**
	 * The REQ-DIC-002 minimum field set.
	 */
	private const REQUIRED = [
		'id',
		'category',
		'subCategory',
		'adapterClass',
		'label',
		'icon',
		'authModes',
		'capabilities',
		'rateLimits',
		'pollingMode',
		'schemaDiscovery',
		'documentationUrl',
	];

	/**
	 * A manifest written for one test.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Write a small manifest with one connector entry.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->path = tempnam(sys_get_temp_dir(), 'connector-manifest-') . '.json';
		file_put_contents(
			$this->path,
			json_encode(
				[
					'connectors' => [
						[
							'id'           => 'data-infra-s3',
							'capabilities' => ['object-read'],
							'authModes'    => ['aws-sigv4'],
						],
						['capabilities' => ['no-id']],
					],
				]
			)
		);
	}//end setUp()

	/**
	 * Remove the manifest.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		@unlink($this->path);
		parent::tearDown();
	}//end tearDown()

	/**
	 * Capabilities and auth modes come from the entry with that id.
	 *
	 * @return void
	 */
	public function testReadsCapabilitiesAndAuthModesFromTheEntry(): void {
		$manifest = new ConnectorManifest(manifestPath: $this->path);

		self::assertSame(['object-read'], $manifest->capabilities(id: 'data-infra-s3'));
		self::assertSame(['aws-sigv4'], $manifest->authModes(id: 'data-infra-s3'));
	}//end testReadsCapabilitiesAndAuthModesFromTheEntry()

	/**
	 * An id the manifest does not declare has no entry and no capabilities.
	 *
	 * @return void
	 */
	public function testAnUndeclaredIdHasNothing(): void {
		$manifest = new ConnectorManifest(manifestPath: $this->path);

		self::assertNull($manifest->entry(id: 'data-infra-database'));
		self::assertSame([], $manifest->capabilities(id: 'data-infra-database'));
	}//end testAnUndeclaredIdHasNothing()

	/**
	 * A missing manifest yields nothing instead of failing.
	 *
	 * @return void
	 */
	public function testAMissingManifestYieldsNothing(): void {
		$manifest = new ConnectorManifest(manifestPath: $this->path . '.absent');

		self::assertSame([], $manifest->authModes(id: 'data-infra-s3'));
	}//end testAMissingManifestYieldsNothing()

	/**
	 * The S3 adapter reads its capabilities and auth modes from the entry, not from a constant.
	 *
	 * @return void
	 */
	public function testTheS3AdapterReadsItsEntry(): void {
		$adapter = new S3Adapter(
			credentialBroker: $this->createMock(CredentialBrokerService::class),
			appConfig: $this->createMock(IAppConfig::class),
			logger: $this->createMock(LoggerInterface::class),
			l10n: $this->createMock(IL10N::class),
			connectorManifest: new ConnectorManifest(manifestPath: $this->path),
		);

		self::assertSame(['object-read'], $adapter->getCapabilities());
		self::assertSame(['aws-sigv4'], $adapter->getAuthModes());
	}//end testTheS3AdapterReadsItsEntry()

	/**
	 * Integriq's own manifest declares both data-infrastructure adapters with every required field,
	 * each naming the adapter class that answers to that id.
	 *
	 * @return void
	 */
	public function testTheAppManifestDeclaresBothAdapters(): void {
		$manifest = new ConnectorManifest();

		foreach (['data-infra-s3' => S3Adapter::class, 'data-infra-database' => DatabaseAdapter::class] as $id => $class) {
			$entry = $manifest->entry(id: $id);
			self::assertIsArray($entry, $id);
			foreach (self::REQUIRED as $field) {
				self::assertArrayHasKey($field, $entry, $id . ' misses ' . $field);
			}

			self::assertSame($class, $entry['adapterClass']);
			self::assertSame('data-infra', $entry['category']);
			self::assertNotSame([], $entry['authModes']);
		}

		$database = new DatabaseAdapter(
			credentialBroker: $this->createMock(CredentialBrokerService::class),
			appConfig: $this->createMock(IAppConfig::class),
			logger: $this->createMock(LoggerInterface::class),
			l10n: $this->createMock(IL10N::class),
			connections: $this->createMock(DatabaseConnectionFactoryInterface::class),
			credentials: $this->createMock(BrokeredCallService::class),
		);
		self::assertSame('data-infra-database', $database->getId());
		self::assertSame(['basicAuth'], $database->getAuthModes());
	}//end testTheAppManifestDeclaresBothAdapters()
}//end class
