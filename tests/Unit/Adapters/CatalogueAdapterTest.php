<?php

/**
 * Unit tests for CatalogueAdapter: the defaults and setting schemas every catalogue adapter shares.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters;

use OCA\Integriq\Adapters\CatalogueAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Defaults and the four shared setting fragments.
 */
class CatalogueAdapterTest extends TestCase {

	/**
	 * A concrete adapter that exposes the protected helpers.
	 *
	 * @return CatalogueAdapter The adapter.
	 */
	private function adapter(): CatalogueAdapter {
		return new class extends CatalogueAdapter {

			public function settings(): array {
				return [
					'provider' => $this->providerSetting(['log', 'live'], 'Which binding'),
					'endpoint' => $this->endpointSetting('Where'),
					'certificate' => $this->certificateSetting('Which cert'),
					'signature' => $this->signatureSetting('Signature', 'How signed'),
				];
			}
		};

	}//end adapter()

	public function testDefaultsAreGovernmentWithoutMenuOrRoute(): void {
		$adapter = $this->adapter();
		$this->assertSame('government', $adapter->category());
		$this->assertFalse($adapter->addsTopLevelMenu());
		$this->assertFalse($adapter->addsManagementRoute());

	}//end testDefaultsAreGovernmentWithoutMenuOrRoute()

	public function testTheProviderSettingDefaultsToTheLogBinding(): void {
		$this->assertSame(
			['type' => 'string', 'enum' => ['log', 'live'], 'default' => CatalogueAdapter::PROVIDER_LOG, 'title' => 'Provider binding', 'description' => 'Which binding'],
			$this->adapter()->settings()['provider']
		);

	}//end testTheProviderSettingDefaultsToTheLogBinding()

	public function testEndpointAndCertificateSettings(): void {
		$settings = $this->adapter()->settings();
		$this->assertSame(['type' => 'string', 'format' => 'uri', 'title' => 'Endpoint URL', 'description' => 'Where'], $settings['endpoint']);
		$this->assertSame(['type' => 'string', 'title' => 'PKIoverheid certificate reference', 'description' => 'Which cert'], $settings['certificate']);

	}//end testEndpointAndCertificateSettings()

	public function testTheSignatureSettingDefaultsToTheOpenConnectorScheme(): void {
		$signature = $this->adapter()->settings()['signature'];
		$this->assertSame('object', $signature['type']);
		$this->assertSame('Signature', $signature['title']);
		$this->assertSame('openconnector', $signature['properties']['scheme']['default']);
		$this->assertSame('X-OpenConnector-Signature', $signature['properties']['header']['default']);
		$this->assertSame(['scheme', 'secret', 'header', 'toleranceSeconds'], array_keys($signature['properties']));

	}//end testTheSignatureSettingDefaultsToTheOpenConnectorScheme()
}//end class
