<?php

/**
 * Tests for the EU-only egress policy.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Residency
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

namespace OCA\Integriq\Tests\Unit\Service\Residency;

use OCA\Integriq\Service\Residency\EgressResidencyPolicy;
use OCA\Integriq\Service\Residency\ResidencyZones;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * With EU-only egress on, a source outside the EU or without a known country is refused; with it off nothing is.
 *
 * @spec openspec/specs/data-residency/spec.md#requirement-an-administrator-can-enforce-eu-only-egress-req-res-003
 */
#[CoversClass(EgressResidencyPolicy::class)]
#[UsesClass(ResidencyZones::class)]
class EgressResidencyPolicyTest extends TestCase {

	/**
	 * A policy whose setting reads as the given value.
	 *
	 * @param bool $euOnly The stored setting.
	 *
	 * @return EgressResidencyPolicy The policy.
	 */
	private function policy(bool $euOnly): EgressResidencyPolicy {
		$appConfig = $this->createStub(type: IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(
			function (string $app, string $key, bool $default) use ($euOnly): bool {
				$this->assertSame(expected: ['integriq', EgressResidencyPolicy::SETTING, false], actual: [$app, $key, $default]);
				return $euOnly;
			}
		);

		return new EgressResidencyPolicy(appConfig: $appConfig);
	}//end policy()

	/**
	 * The setting is read from the app config, off by default.
	 *
	 * @return void
	 */
	public function testIsEuOnlyReadsTheSetting(): void {
		$this->assertTrue(condition: $this->policy(euOnly: true)->isEuOnly());
		$this->assertFalse(condition: $this->policy(euOnly: false)->isEuOnly());
	}//end testIsEuOnlyReadsTheSetting()

	/**
	 * A config that cannot be read fails closed: EU-only applies.
	 *
	 * @return void
	 */
	public function testIsEuOnlyFailsClosedWhenTheConfigCannotBeRead(): void {
		$appConfig = $this->createStub(type: IAppConfig::class);
		$appConfig->method('getValueBool')->willThrowException(new RuntimeException('config store down'));
		$policy = new EgressResidencyPolicy(appConfig: $appConfig);

		$this->assertTrue(condition: $policy->isEuOnly());
		$this->assertSame(expected: 'US', actual: $policy->refusedCountry(sourceData: ['residency' => ['country' => 'US']]));
	}//end testIsEuOnlyFailsClosedWhenTheConfigCannotBeRead()

	/**
	 * With EU-only on: an EU source passes, every other source is refused with its country or `unknown`.
	 *
	 * @param array<string, mixed> $sourceData The source's data.
	 * @param string|null          $expected   The refused country, or null when it passes.
	 *
	 * @return void
	 */
	#[DataProvider('euOnlyCases')]
	public function testRefusedCountryWithEuOnlyOn(array $sourceData, ?string $expected): void {
		$this->assertSame(expected: $expected, actual: $this->policy(euOnly: true)->refusedCountry(sourceData: $sourceData));
	}//end testRefusedCountryWithEuOnlyOn()

	/**
	 * The cases for EU-only on.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string|null}>
	 */
	public static function euOnlyCases(): array {
		return [
			'EU country passes' => [['residency' => ['country' => 'NL']], null],
			'EEA country outside the EU is refused' => [['residency' => ['country' => 'NO']], 'NO'],
			'country outside the EEA is refused' => [['residency' => ['country' => 'US']], 'US'],
			'no residency is refused as unknown' => [[], ResidencyZones::ZONE_UNKNOWN],
			'residency without a country is refused as unknown' => [['residency' => []], ResidencyZones::ZONE_UNKNOWN],
			'a code that is not a country is refused as unknown' => [['residency' => ['country' => 'XX']], ResidencyZones::ZONE_UNKNOWN],
			'a lower-case code is not a country' => [['residency' => ['country' => 'nl']], ResidencyZones::ZONE_UNKNOWN],
			'a residency that is not an array is refused as unknown' => [['residency' => 'NL'], ResidencyZones::ZONE_UNKNOWN],
		];
	}//end euOnlyCases()

	/**
	 * With EU-only off nothing is refused, not even a source without a country.
	 *
	 * @return void
	 */
	public function testNothingIsRefusedWithEuOnlyOff(): void {
		$policy = $this->policy(euOnly: false);

		$this->assertNull(actual: $policy->refusedCountry(sourceData: ['residency' => ['country' => 'US']]));
		$this->assertNull(actual: $policy->refusedCountry(sourceData: []));
		$this->assertNull(actual: $policy->refusedCountry(sourceData: ['residency' => ['country' => 'NL']]));
	}//end testNothingIsRefusedWithEuOnlyOff()

	/**
	 * An EU source passes without reading the setting at all.
	 *
	 * @return void
	 */
	public function testAnEuSourceDoesNotReadTheSetting(): void {
		$appConfig = $this->createMock(type: IAppConfig::class);
		$appConfig->expects($this->never())->method('getValueBool');
		$policy = new EgressResidencyPolicy(appConfig: $appConfig);

		$this->assertNull(actual: $policy->refusedCountry(sourceData: ['residency' => ['country' => 'DE']]));
	}//end testAnEuSourceDoesNotReadTheSetting()
}//end class
