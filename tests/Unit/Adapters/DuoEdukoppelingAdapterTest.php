<?php

/**
 * Tests for the shared base of the DUO Edukoppeling adapters.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters;

use OCA\Integriq\Adapters\CatalogueAdapter;
use OCA\Integriq\Adapters\DuoEdukoppelingAdapter;
use PHPUnit\Framework\TestCase;

/**
 * A DUO adapter offers the log and edukoppeling providers, and its settings schema carries its own
 * label. It runs as a small concrete subclass, the way RodAdapter and VerzuimloketAdapter use it.
 *
 * @spec openspec/specs/rod-adapter/spec.md#requirement-req-001-rod-provider-abstraction-with-log-and-edukoppeling-bindings
 */
final class DuoEdukoppelingAdapterTest extends TestCase {
	/**
	 * A concrete DUO adapter with the given label.
	 *
	 * @param string $label The label.
	 *
	 * @return DuoEdukoppelingAdapter
	 */
	private function adapter(string $label): DuoEdukoppelingAdapter {
		return new class($label) extends DuoEdukoppelingAdapter {
			/**
			 * Constructor.
			 *
			 * @param string $name The label.
			 */
			public function __construct(
				private string $name,
			) {
			}

			/**
			 * The label.
			 *
			 * @return string
			 */
			public function label(): string {
				return $this->name;
			}
		};
	}//end adapter()

	/**
	 * The providers are log first, then edukoppeling.
	 *
	 * @return void
	 */
	public function testOffersLogThenEdukoppeling(): void {
		$this->assertSame(
			expected: [CatalogueAdapter::PROVIDER_LOG, 'edukoppeling'],
			actual: $this->adapter(label: 'ROD')->providers()
		);
		$this->assertSame(expected: 'edukoppeling', actual: DuoEdukoppelingAdapter::PROVIDER_EDUKOPPELING);
	}//end testOffersLogThenEdukoppeling()

	/**
	 * The schema is titled with the label and has the four settings, in order.
	 *
	 * @return void
	 */
	public function testSchemaIsTitledWithTheLabelAndHasFourSettings(): void {
		$schema = $this->adapter(label: 'Verzuimloket')->configSchema();

		$this->assertSame(expected: 'object', actual: $schema['type']);
		$this->assertSame(expected: 'Verzuimloket', actual: $schema['title']);
		$this->assertSame(
			expected: ['provider', 'endpoint', 'certificateRef', 'webhookSignature'],
			actual: array_keys($schema['properties'])
		);
	}//end testSchemaIsTitledWithTheLabelAndHasFourSettings()

	/**
	 * The provider setting enumerates the providers, defaults to log and names the label.
	 *
	 * @return void
	 */
	public function testProviderSettingDefaultsToLogAndNamesTheLabel(): void {
		$provider = $this->adapter(label: 'ROD')->configSchema()['properties']['provider'];

		$this->assertSame(expected: ['log', 'edukoppeling'], actual: $provider['enum']);
		$this->assertSame(expected: 'log', actual: $provider['default']);
		$this->assertStringContainsString(needle: 'live ROD koppelvlak', haystack: $provider['description']);
	}//end testProviderSettingDefaultsToLogAndNamesTheLabel()

	/**
	 * The endpoint names the label; the certificate is a broker reference; the signature is the retour HMAC.
	 *
	 * @return void
	 */
	public function testEndpointCertificateAndSignatureSettings(): void {
		$properties = $this->adapter(label: 'ROD')->configSchema()['properties'];

		$this->assertSame(expected: 'uri', actual: $properties['endpoint']['format']);
		$this->assertStringStartsWith(prefix: 'ROD Edukoppeling endpoint URL.', string: $properties['endpoint']['description']);
		$this->assertSame(expected: 'string', actual: $properties['certificateRef']['type']);
		$this->assertStringContainsString(needle: 'Broker credentialRef', haystack: $properties['certificateRef']['description']);
		$this->assertSame(expected: 'Retour signature', actual: $properties['webhookSignature']['title']);
		$this->assertSame(expected: 'object', actual: $properties['webhookSignature']['type']);
	}//end testEndpointCertificateAndSignatureSettings()
}//end class
