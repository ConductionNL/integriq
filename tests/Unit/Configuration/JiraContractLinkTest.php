<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * A synced Jira issue's contract keeps the issue key and its browse address.
 *
 * Runs the package's `jira-issue-facts` mapping through OpenRegister's real
 * mapping engine, and reads the commit step of the `jira-issue-upsert` flow.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-a-synced-jira-issues-ids-live-on-its-contract-not-on-its-case
 */
final class JiraContractLinkTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	/**
	 * The engine, built once per test.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: []);
	}//end setUp()

	/**
	 * A package file, decoded.
	 *
	 * @param string $path The path inside the package.
	 *
	 * @return array<string, mixed>
	 */
	private static function packageFile(string $path): array {
		return json_decode((string)file_get_contents(self::PACKAGE . '/' . $path), true, 512, JSON_THROW_ON_ERROR);
	}//end packageFile()

	/**
	 * The facts of an issue on a site.
	 *
	 * @param string $key  The issue key.
	 * @param string $site The Jira site, as the settings hold it.
	 *
	 * @return array<string, mixed>
	 */
	private function facts(string $key, string $site): array {
		$settings = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-tempo-settings.json'), input: ['trigger' => true]);
		$settings['site'] = $site;
		$issue = [
			'id'     => '10042',
			'key'    => $key,
			'fields' => [
				'summary'   => 'Synthetic issue',
				'issuetype' => ['name' => 'Task'],
				'status'    => ['name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']],
			],
		];

		return $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-issue-facts.json'), input: ['issue' => $issue, 'settings' => $settings]);
	}//end facts()

	/**
	 * The facts carry the issue key and its browse address, the way the case's `issueUrl` is built.
	 *
	 * @return void
	 */
	public function testTheFactsCarryTheKeyAndTheBrowseAddress(): void {
		$facts = $this->facts(key: 'GO-42', site: 'https://conduction.atlassian.net/');

		$this->assertSame(expected: 'GO-42', actual: $facts['key']);
		$this->assertSame(expected: 'https://conduction.atlassian.net/browse/GO-42', actual: $facts['url']);
	}//end testTheFactsCarryTheKeyAndTheBrowseAddress()

	/**
	 * Without a site, or without a key, there is no address rather than a broken one.
	 *
	 * @return void
	 */
	public function testNoAddressWithoutASiteOrAKey(): void {
		$this->assertSame(expected: '', actual: (string)($this->facts(key: 'GO-42', site: '')['url'] ?? ''));
		$this->assertSame(expected: '', actual: (string)($this->facts(key: '', site: 'https://conduction.atlassian.net')['url'] ?? ''));
	}//end testNoAddressWithoutASiteOrAKey()

	/**
	 * The upsert's commit step stores the key and the address on the issue's contract.
	 *
	 * @return void
	 */
	public function testTheCommitStepStoresThemOnTheContract(): void {
		$commit = null;
		foreach (self::packageFile(path: 'flows/jira-issue-upsert.json')['nodes'] as $node) {
			if ($node['type'] === 'openconnector.contract-commit') {
				$commit = $node['config'];
			}
		}

		$this->assertNotNull(actual: $commit);
		$this->assertSame(expected: 'facts.key', actual: $commit['originKeyPosition']);
		$this->assertSame(expected: 'facts.url', actual: $commit['originUrlPosition']);
	}//end testTheCommitStepStoresThemOnTheContract()
}//end class
