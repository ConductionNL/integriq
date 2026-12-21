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
		$fragment = json_decode((string)file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
		$objects = $fragment['components']['objects'];

		$this->assertCount(1, $objects, $slug . ' ships exactly one source.');
		$this->assertSame($slug, $objects[0]['@self']['slug']);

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
		$configuration = $this->configuration('kvk');

		$this->assertTrue($configuration['mock']);
		$this->assertNotEmpty($configuration['mockResponse']['resultaten']);
		foreach ($configuration['mockResponse']['resultaten'] as $company) {
			$this->assertMatchesRegularExpression('/^\d{8}$/', (string)$company['kvkNummer']);
			$this->assertNotSame('', $company['naam']);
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
		$configuration = $this->configuration('brp-haalcentraal');

		$this->assertTrue($configuration['mock']);
		$bsns = array_column($configuration['mockResponse']['personen'], 'burgerservicenummer');
		$this->assertSame('999990019', $bsns[0]);
		$this->assertSame(200, $configuration['mockMeta']['status']);
		$this->assertIsInt($configuration['mockMeta']['durationMs']);
		$this->assertNotSame('', $configuration['mockMeta']['correlationId']);

	}//end testBrpShipsAFakeTestPersonAndAuditMeta()

	/**
	 * Every messaging source is mock flagged and its body carries a MOCK message id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-smswhatsapp-sources-return-a-canned-send-success-in-mock-mode
	 */
	public function testMessagingSourcesShipACannedSendSuccessInMockMode(): void {
		$slugs = ['cmcom-sms', 'messagebird-sms', 'twilio-sms', 'whatsapp-cloud-api', 'whatsapp-bsp'];

		foreach ($slugs as $slug) {
			$configuration = $this->configuration($slug);

			$this->assertTrue($configuration['mock'], $slug . ' is mock flagged.');
			$this->assertMatchesRegularExpression(
				'/MOCK/',
				json_encode($configuration['mockResponse'], JSON_THROW_ON_ERROR),
				$slug . ' carries a mock message id.'
			);
		}

	}//end testMessagingSourcesShipACannedSendSuccessInMockMode()
}//end class
