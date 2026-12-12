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
use OCA\Integriq\Tests\Support\FunctionShadow;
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
						['id' => 'data-infra-odd', 'capabilities' => 'object-read', 'authModes' => ['basic', 7]],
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
		FunctionShadow::reset();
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

		self::assertSame(expected: ['object-read'], actual: $manifest->capabilities(id: 'data-infra-s3'));
		self::assertSame(expected: ['aws-sigv4'], actual: $manifest->authModes(id: 'data-infra-s3'));
	}//end testReadsCapabilitiesAndAuthModesFromTheEntry()

	/**
	 * An id the manifest does not declare has no entry and no capabilities.
	 *
	 * @return void
	 */
	public function testAnUndeclaredIdHasNothing(): void {
		$manifest = new ConnectorManifest(manifestPath: $this->path);

		self::assertNull(actual: $manifest->entry(id: 'data-infra-database'));
		self::assertSame(expected: [], actual: $manifest->capabilities(id: 'data-infra-database'));
	}//end testAnUndeclaredIdHasNothing()

	/**
	 * A missing manifest yields nothing instead of failing.
	 *
	 * @return void
	 */
	public function testAMissingManifestYieldsNothing(): void {
		$manifest = new ConnectorManifest(manifestPath: $this->path . '.absent');

		self::assertSame(expected: [], actual: $manifest->authModes(id: 'data-infra-s3'));
	}//end testAMissingManifestYieldsNothing()

	/**
	 * A field that is not a list yields nothing; non-string items are dropped.
	 *
	 * @return void
	 */
	public function testAMalformedFieldYieldsOnlyItsStrings(): void {
		$manifest = new ConnectorManifest(manifestPath: $this->path);

		self::assertSame(expected: [], actual: $manifest->capabilities(id: 'data-infra-odd'));
		self::assertSame(expected: ['basic'], actual: $manifest->authModes(id: 'data-infra-odd'));
	}//end testAMalformedFieldYieldsOnlyItsStrings()

	/**
	 * A manifest that is not JSON with a connectors list yields nothing.
	 *
	 * @return void
	 */
	public function testAManifestWithoutAConnectorsListYieldsNothing(): void {
		file_put_contents($this->path, '{"connectors": "none"}');
		$manifest = new ConnectorManifest(manifestPath: $this->path);

		self::assertNull(actual: $manifest->entry(id: 'data-infra-s3'));
	}//end testAManifestWithoutAConnectorsListYieldsNothing()

	/**
	 * The S3 adapter reads its capabilities and auth modes from the entry, not from a constant.
	 *
	 * @return void
	 */
	public function testTheS3AdapterReadsItsEntry(): void {
		$adapter = new S3Adapter(
			credentialBroker: $this->createMock(originalClassName: CredentialBrokerService::class),
			appConfig: $this->createMock(originalClassName: IAppConfig::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			l10n: $this->createMock(originalClassName: IL10N::class),
		);
		$adapter = $adapter->withConnectorManifest(connectorManifest: new ConnectorManifest(manifestPath: $this->path));

		self::assertSame(expected: ['object-read'], actual: $adapter->getCapabilities());
		self::assertSame(expected: ['aws-sigv4'], actual: $adapter->getAuthModes());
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
			self::assertIsArray(actual: $entry, message: $id);
			foreach (self::REQUIRED as $field) {
				self::assertArrayHasKey(key: $field, array: $entry, message: $id . ' misses ' . $field);
			}

			self::assertSame(expected: $class, actual: $entry['adapterClass']);
			self::assertSame(expected: 'data-infra', actual: $entry['category']);
			self::assertNotSame(expected: [], actual: $entry['authModes']);
		}

		$database = new DatabaseAdapter(
			credentialBroker: $this->createMock(originalClassName: CredentialBrokerService::class),
			appConfig: $this->createMock(originalClassName: IAppConfig::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			l10n: $this->createMock(originalClassName: IL10N::class),
			connections: $this->createMock(originalClassName: DatabaseConnectionFactoryInterface::class),
			credentials: $this->createMock(originalClassName: BrokeredCallService::class),
		);
		self::assertSame(expected: 'data-infra-database', actual: $database->getId());
		self::assertSame(expected: ['basicAuth'], actual: $database->getAuthModes());
	}//end testTheAppManifestDeclaresBothAdapters()

	/**
	 * The database adapter swapped onto a manifest without its entry declares nothing, and the original keeps its own.
	 *
	 * @return void
	 */
	public function testWithConnectorManifestReturnsACopy(): void {
		$database = new DatabaseAdapter(
			credentialBroker: $this->createMock(originalClassName: CredentialBrokerService::class),
			appConfig: $this->createMock(originalClassName: IAppConfig::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			l10n: $this->createMock(originalClassName: IL10N::class),
			connections: $this->createMock(originalClassName: DatabaseConnectionFactoryInterface::class),
			credentials: $this->createMock(originalClassName: BrokeredCallService::class),
		);
		$copy = $database->withConnectorManifest(connectorManifest: new ConnectorManifest(manifestPath: $this->path));

		self::assertNotSame(expected: $database, actual: $copy);
		self::assertSame(expected: [], actual: $copy->getCapabilities());
		self::assertSame(expected: ['basicAuth'], actual: $database->getAuthModes());
	}//end testWithConnectorManifestReturnsACopy()

	/**
	 * A readable manifest whose contents cannot be read yields nothing.
	 *
	 * @return void
	 */
	public function testAnUnreadableManifestYieldsNothing(): void {
		$path = $this->path;
		FunctionShadow::override(
			'file_get_contents',
			static fn (array $args, callable $real): string|false => $args[0] === $path ? false : $real(...$args)
		);
		$manifest = new ConnectorManifest(manifestPath: $this->path);

		self::assertNull(actual: $manifest->entry(id: 'data-infra-s3'));
		self::assertSame(expected: [], actual: $manifest->capabilities(id: 'data-infra-s3'));
	}//end testAnUnreadableManifestYieldsNothing()
}//end class
