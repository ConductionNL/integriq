<?php

/**
 * Unit tests for the ReadsConnectorManifest trait: an adapter's auth modes come from the connector manifest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter;

use OCA\Integriq\Service\Adapter\ConnectorManifest;
use OCA\Integriq\Service\Adapter\ReadsConnectorManifest;
use PHPUnit\Framework\TestCase;

/**
 * The injected manifest, the copy-on-inject and the default manifest.
 */
class ReadsConnectorManifestTest extends TestCase {

	private string $path = '';

	protected function setUp(): void {
		$this->path = sys_get_temp_dir() . '/integriq-manifest-' . bin2hex(random_bytes(4)) . '.json';
		file_put_contents(
			$this->path,
			json_encode(['connectors' => [['id' => 'demo', 'authModes' => ['oauth2', 7, 'apiKey']]]])
		);

	}//end setUp()

	protected function tearDown(): void {
		@unlink($this->path);

	}//end tearDown()

	/**
	 * An adapter using the trait.
	 *
	 * @param string $id The adapter id.
	 *
	 * @return object The adapter.
	 */
	private function adapter(string $id): object {
		return new class($id) {
			use ReadsConnectorManifest;

			public function __construct(private string $id) {
			}

			public function getId(): string {
				return $this->id;
			}

			public function manifest(): ConnectorManifest {
				return $this->connectorManifest();
			}
		};

	}//end adapter()

	public function testAuthModesAreReadForTheAdaptersIdFromTheInjectedManifest(): void {
		$adapter = $this->adapter('demo')->withConnectorManifest(new ConnectorManifest(manifestPath: $this->path));
		$this->assertSame(['oauth2', 'apiKey'], $adapter->getAuthModes());

	}//end testAuthModesAreReadForTheAdaptersIdFromTheInjectedManifest()

	public function testInjectingReturnsACopyAndLeavesTheOriginal(): void {
		$original = $this->adapter('demo');
		$injected = new ConnectorManifest(manifestPath: $this->path);
		$copy = $original->withConnectorManifest($injected);
		$this->assertNotSame($original, $copy);
		$this->assertSame($injected, $copy->manifest());
		$this->assertNotSame($injected, $original->manifest());

	}//end testInjectingReturnsACopyAndLeavesTheOriginal()

	public function testAnUndeclaredAdapterHasNoAuthModes(): void {
		$adapter = $this->adapter('not-declared')->withConnectorManifest(new ConnectorManifest(manifestPath: $this->path));
		$this->assertSame([], $adapter->getAuthModes());

	}//end testAnUndeclaredAdapterHasNoAuthModes()

	public function testWithoutInjectionTheDefaultManifestIsCreatedOnce(): void {
		$adapter = $this->adapter('demo');
		$first = $adapter->manifest();
		$this->assertInstanceOf(ConnectorManifest::class, $first);
		$this->assertSame($first, $adapter->manifest());

	}//end testWithoutInjectionTheDefaultManifestIsCreatedOnce()
}//end class
