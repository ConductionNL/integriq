<?php

/**
 * The seeded company, person and messaging sources ship in mock mode with canned bodies.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Reads the shipped source fragments in lib/Settings/register.d.
 *
 * @spec openspec/specs/source-management/spec.md
 */
class SourceMockModeSeedTest extends TestCase {

	/**
	 * The configuration block of one seeded source.
	 *
	 * @param string $slug The source slug.
	 *
	 * @return array<string, mixed> The configuration.
	 */
	private function configuration(string $slug): array {
		$path = __DIR__ . '/../../../lib/Settings/register.d/' . $slug . '-source.json';
		$fragment = json_decode(json: (string)file_get_contents(filename: $path), associative: true, flags: JSON_THROW_ON_ERROR);
		$objects = $fragment['components']['objects'];

		$this->assertCount(expectedCount: 1, haystack: $objects, message: $slug . ' ships exactly one source.');
		$this->assertSame(expected: $slug, actual: $objects[0]['@self']['slug']);

		return $objects[0]['configuration'];

	}//end configuration()

	/**
	 * The kvk source is mock flagged and carries a resultaten list of companies.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-kvk-source-returns-canned-companies-in-mock-mode
	 */
	public function testKvkShipsCannedCompaniesInMockMode(): void {
		$configuration = $this->configuration(slug: 'kvk');

		$this->assertTrue(condition: $configuration['mock']);
		$this->assertNotEmpty(actual: $configuration['mockResponse']['resultaten']);
		foreach ($configuration['mockResponse']['resultaten'] as $company) {
			$this->assertMatchesRegularExpression(pattern: '/^\d{8}$/', string: (string)$company['kvkNummer']);
			$this->assertNotSame(expected: '', actual: $company['naam']);
		}

	}//end testKvkShipsCannedCompaniesInMockMode()

	/**
	 * The brp source is mock flagged with the fake test BSN and an audit meta.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-brp-source-returns-a-fake-test-person-plus-audit-meta
	 */
	public function testBrpShipsAFakeTestPersonAndAuditMeta(): void {
		$configuration = $this->configuration(slug: 'brp-haalcentraal');

		$this->assertTrue(condition: $configuration['mock']);
		$bsns = array_column(array: $configuration['mockResponse']['personen'], column_key: 'burgerservicenummer');
		$this->assertSame(expected: '999990019', actual: $bsns[0]);
		$this->assertSame(expected: 200, actual: $configuration['mockMeta']['status']);
		$this->assertIsInt(actual: $configuration['mockMeta']['durationMs']);
		$this->assertNotSame(expected: '', actual: $configuration['mockMeta']['correlationId']);

	}//end testBrpShipsAFakeTestPersonAndAuditMeta()

	/**
	 * Every messaging source is mock flagged and its body carries a MOCK message id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-smswhatsapp-sources-return-a-canned-send-success-in-mock-mode
	 * @spec openspec/specs/source-management/spec.md#scenario-sms-whatsapp-sources-return-a-canned-send-success-in-mock-mode
	 */
	public function testMessagingSourcesShipACannedSendSuccessInMockMode(): void {
		$slugs = ['cmcom-sms', 'messagebird-sms', 'twilio-sms', 'whatsapp-cloud-api', 'whatsapp-bsp'];

		foreach ($slugs as $slug) {
			$configuration = $this->configuration(slug: $slug);

			$this->assertTrue(condition: $configuration['mock'], message: $slug . ' is mock flagged.');
			$this->assertMatchesRegularExpression(
				pattern: '/MOCK/',
				string: json_encode(value: $configuration['mockResponse'], flags: JSON_THROW_ON_ERROR),
				message: $slug . ' carries a mock message id.'
			);
		}

	}//end testMessagingSourcesShipACannedSendSuccessInMockMode()

	/**
	 * The five sources that used to ask for a secret in a header or query name a broker credential instead.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md
	 */
	public function testSourcesNameABrokerCredentialAndCarryNoInlineSecret(): void {
		$expected = [
			'opencorporates' => 'opencorporates-api-token',
			'cmcom-sms' => 'cmcom-sms-product-token',
			'messagebird-sms' => 'messagebird-sms-access-key',
			'whatsapp-bsp' => 'whatsapp-bsp-product-token',
			'whatsapp-cloud-api' => 'whatsapp-cloud-api-token',
		];
		$secretSlots = ['authorization', 'x-cm-producttoken', 'api_token'];

		foreach ($expected as $slug => $credentialName) {
			$configuration = $this->configuration(slug: $slug);

			$this->assertSame(
				expected: $credentialName,
				actual: $configuration['authentication']['credentialRef']['credentialName'] ?? null,
				message: $slug . ' names its broker credential.'
			);

			$slots = array_merge(array_keys($configuration['headers'] ?? []), array_keys($configuration['query'] ?? []));
			foreach ($slots as $slot) {
				$this->assertNotContains(
					needle: strtolower((string)$slot),
					haystack: $secretSlots,
					message: $slug . ' asks for no secret in ' . $slot . '.'
				);
			}
		}

	}//end testSourcesNameABrokerCredentialAndCarryNoInlineSecret()
}//end class
