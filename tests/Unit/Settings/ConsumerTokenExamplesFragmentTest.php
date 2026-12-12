<?php

/**
 * The example token consumers reach a fresh install.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * docs/features/consumer-tokens.md promises two example consumers on a fresh
 * install. They were first written into integriq_seed_data.json, which
 * nothing imports, so walked live on Nextcloud 34 a fresh install listed
 * neither. InitializeRegister imports every register.d fragment's
 * components.objects, so the examples live in a fragment.
 *
 * @spec openspec/changes/archive/2026-11-28-access-oauth-and-token-validation/tasks.md#task-6-seed-data-and-documentation
 */
class ConsumerTokenExamplesFragmentTest extends TestCase {
	/**
	 * The consumer objects of the fragment, keyed by slug.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function consumers(): array {
		$path = (__DIR__ . '/../../../lib/Settings/register.d/consumer-token-examples.json');
		$this->assertFileExists(filename: $path, message: 'the examples must be a register.d fragment, which the import reads');

		$fragment = json_decode(file_get_contents($path), true);
		$this->assertIsArray(actual: $fragment, message: 'the fragment must be readable JSON');

		$consumers = [];
		foreach (($fragment['components']['objects'] ?? []) as $object) {
			$self = ($object['@self'] ?? []);
			$this->assertSame(expected: 'integriq', actual: ($self['register'] ?? null));
			$this->assertSame(expected: 'consumer', actual: ($self['schema'] ?? null));
			$consumers[(string) ($self['slug'] ?? '')] = $object;
		}

		return $consumers;
	}//end consumers()

	/**
	 * Exactly the two examples the docs page names are shipped.
	 *
	 * @return void
	 */
	public function testBothExamplesAreShipped(): void {
		$consumers = $this->consumers();
		$this->assertSame(
			expected: ['example-client-credentials', 'example-oidc-consumer'],
			actual: (function (array $slugs): array {
				sort($slugs);
				return $slugs;
			})(array_keys($consumers))
		);

		$docs = file_get_contents(__DIR__ . '/../../../docs/features/consumer-tokens.md');
		foreach ($consumers as $consumer) {
			$this->assertStringContainsString(needle: '**' . $consumer['name'] . '**', haystack: $docs);
		}
	}//end testBothExamplesAreShipped()

	/**
	 * The OpenID Connect example names an example issuer and the integriq audience.
	 *
	 * @return void
	 */
	public function testTheOidcExampleIsAnOidcKeySource(): void {
		$oidc = $this->consumers()['example-oidc-consumer'];

		$this->assertSame(expected: 'jwt', actual: $oidc['authorizationType']);
		$this->assertSame(expected: 'oidc', actual: $oidc['authorizationConfiguration']['keySource']);
		$this->assertSame(expected: 'https://login.example.nl/realms/gemeente', actual: $oidc['authorizationConfiguration']['issuerUrl']);
		$this->assertSame(expected: 'integriq', actual: $oidc['authorizationConfiguration']['audience']);
	}//end testTheOidcExampleIsAnOidcKeySource()

	/**
	 * The client credentials example holds zaken:read and ships no secret.
	 *
	 * @return void
	 */
	public function testTheClientCredentialsExampleShipsNoSecret(): void {
		$client = $this->consumers()['example-client-credentials'];

		$this->assertSame(expected: 'client_credentials', actual: $client['authorizationType']);
		$this->assertSame(expected: ['zaken:read'], actual: $client['scopes']);
		$this->assertArrayNotHasKey(key: 'clientSecretHash', array: $client);
		$this->assertArrayNotHasKey(key: 'authorizationConfiguration', array: $client);
	}//end testTheClientCredentialsExampleShipsNoSecret()
}//end class
