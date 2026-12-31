<?php

/**
 * The Jira Cloud and Tempo Cloud source templates shipped by the jira-tempo-sync change.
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
 * REQ-JTS-001: integriq seeds disabled `jira-cloud` and `tempo-cloud` sources that
 * name their broker credentials and hold no value of any organisation.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-integriq-ships-jira-cloud-and-tempo-cloud-source-templates-req-jts-001
 */
class JiraTempoSourceTemplatesFragmentTest extends TestCase {
	/**
	 * The source objects of the fragment, by slug.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function sources(): array {
		$path = (__DIR__ . '/../../../lib/Settings/register.d/jira-tempo-sources.json');
		$this->assertFileExists(filename: $path, message: 'the templates must be a register.d fragment, which the import reads');

		$fragment = json_decode(file_get_contents($path), true);
		$this->assertIsArray(actual: $fragment, message: 'the fragment must be readable JSON');

		$bySlug = [];
		foreach (($fragment['components']['objects'] ?? []) as $object) {
			$this->assertSame(expected: 'integriq', actual: $object['@self']['register']);
			$this->assertSame(expected: 'source', actual: $object['@self']['schema']);
			$bySlug[$object['@self']['slug']] = $object;
		}

		$this->assertSame(expected: ['jira-cloud', 'tempo-cloud'], actual: array_keys($bySlug));

		return $bySlug;
	}//end sources()

	/**
	 * Jira logs in with HTTP Basic: a readable username and a brokered token.
	 *
	 * @return void
	 */
	public function testJiraUsesBasicWithABrokeredToken(): void {
		$jira = $this->sources()['jira-cloud'];

		$this->assertSame(expected: 'basic', actual: $jira['auth']);
		$this->assertSame(expected: '', actual: $jira['configuration']['authentication']['username']);
		$this->assertSame(
			expected: ['credentialRef' => ['credentialName' => 'jira-cloud-api-token']],
			actual: $jira['configuration']['authentication']['password']
		);
		$this->assertSame(expected: '/rest/api/3/myself', actual: $jira['configuration']['probeEndpoint']);
		$this->assertSame(expected: ['bodyHas' => 'accountId'], actual: $jira['configuration']['probeExpect']);
	}//end testJiraUsesBasicWithABrokeredToken()

	/**
	 * Tempo sends a bearer token rendered from a brokered credential.
	 *
	 * @return void
	 */
	public function testTempoUsesABrokeredBearerToken(): void {
		$tempo = $this->sources()['tempo-cloud'];

		$this->assertSame(expected: 'https://api.tempo.io/4', actual: $tempo['location']);
		$this->assertSame(
			expected: 'Bearer {{ source.configuration.authentication.token }}',
			actual: $tempo['configuration']['headers']['Authorization']
		);
		$this->assertSame(
			expected: ['credentialRef' => ['credentialName' => 'tempo-cloud-api-token']],
			actual: $tempo['configuration']['authentication']['token']
		);
	}//end testTempoUsesABrokeredBearerToken()

	/**
	 * Both ship switched off, paced, without a site URL or any secret value.
	 *
	 * @return void
	 */
	public function testTheTemplatesHoldNoValueOfAnyOrganisation(): void {
		$sources = $this->sources();

		$this->assertSame(expected: '', actual: $sources['jira-cloud']['location']);
		foreach ($sources as $source) {
			$this->assertFalse(condition: $source['isEnabled']);
			$this->assertSame(expected: 4, actual: $source['pace']['maxCalls']);
			$this->assertArrayNotHasKey(key: 'apikey', array: $source);
			$this->assertArrayNotHasKey(key: 'password', array: $source);
		}
	}//end testTheTemplatesHoldNoValueOfAnyOrganisation()
}//end class
