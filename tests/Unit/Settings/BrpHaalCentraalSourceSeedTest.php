<?php

/**
 * The seeded brp-haalcentraal source ships its OAuth2 and mTLS shape, never a secret.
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
 * Reads lib/Settings/register.d/brp-haalcentraal-source.json as it ships.
 *
 * @spec openspec/specs/source-management/spec.md
 */
class BrpHaalCentraalSourceSeedTest extends TestCase {

	/**
	 * The seeded brp-haalcentraal source object.
	 *
	 * @return array<string, mixed> The source.
	 */
	private function seededSource(): array {
		$fragment = json_decode(
			(string)file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/brp-haalcentraal-source.json'),
			true,
			flags: JSON_THROW_ON_ERROR
		);

		$found = [];
		foreach (($fragment['components']['objects'] ?? []) as $object) {
			if (($object['@self']['slug'] ?? '') === 'brp-haalcentraal') {
				$found[] = $object;
			}
		}

		$this->assertCount(1, $found, 'Exactly one brp-haalcentraal source is seeded.');

		return $found[0];

	}//end seededSource()

	/**
	 * The token is rendered per call, the grant is client_credentials with
	 * empty credentials, and the certificate and key are empty placeholders.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-seed-ships-oauth2-mtls-config-without-secrets
	 */
	public function testTheSeedShipsOauth2AndMtlsConfigWithoutSecrets(): void {
		$configuration = $this->seededSource()['configuration'];

		$this->assertSame('Bearer {{ oauthToken(source) }}', $configuration['headers']['Authorization']);
		$this->assertSame('client_credentials', $configuration['authentication']['grant_type']);
		$this->assertSame('', $configuration['authentication']['client_id']);
		$this->assertSame('', $configuration['authentication']['client_secret']);
		$this->assertSame('', $configuration['authentication']['scope']);
		$this->assertSame('', $configuration['cert']);
		$this->assertSame('', $configuration['ssl_key']);

	}//end testTheSeedShipsOauth2AndMtlsConfigWithoutSecrets()
}//end class
