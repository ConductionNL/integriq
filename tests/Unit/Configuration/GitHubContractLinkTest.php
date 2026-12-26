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
 * A synced GitHub issue's contract keeps the issue's readable key and its address.
 *
 * Runs the package's `github-issue-facts` mapping through OpenRegister's real
 * mapping engine, and reads the commit step of the `github-issue-inbound` flow.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-a-synced-github-issues-references-live-on-its-contract-not-on-its-case
 */
final class GitHubContractLinkTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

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
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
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
	 * The facts of an issue.
	 *
	 * @param array<string, mixed> $issue The issue as GitHub answers it.
	 *
	 * @return array<string, mixed>
	 */
	private function facts(array $issue): array {
		$settings = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/github-issues-settings.json'), input: ['trigger' => true]);

		return $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/github-issue-facts.json'), input: ['issue' => $issue, 'settings' => $settings]);
	}//end facts()

	/**
	 * The facts carry the readable key and the issue's address.
	 *
	 * @return void
	 */
	public function testTheFactsCarryTheKeyAndTheAddress(): void {
		$facts = $this->facts(issue: [
			'number'         => 7,
			'repository_url' => 'https://api.github.com/repos/Example-Org/Example-Repo',
			'html_url'       => 'https://github.com/Example-Org/Example-Repo/issues/7',
		]);

		$this->assertSame(expected: 'Example-Org/Example-Repo#7', actual: $facts['key']);
		$this->assertSame(expected: 'https://github.com/Example-Org/Example-Repo/issues/7', actual: $facts['url']);
	}//end testTheFactsCarryTheKeyAndTheAddress()

	/**
	 * An issue without a number or address gives empty values, never a broken key.
	 *
	 * @return void
	 */
	public function testNoKeyWithoutANumber(): void {
		$facts = $this->facts(issue: ['repository_url' => 'https://api.github.com/repos/example-org/example-repo']);

		$this->assertSame(expected: '', actual: (string)($facts['key'] ?? ''));
		$this->assertSame(expected: '', actual: (string)($facts['url'] ?? ''));
	}//end testNoKeyWithoutANumber()

	/**
	 * The inbound flow's commit step stores the key and the address on the issue's contract.
	 *
	 * @return void
	 */
	public function testTheInboundCommitStoresThemOnTheContract(): void {
		$commit = null;
		foreach (self::packageFile(path: 'flows/github-issue-inbound.json')['nodes'] as $node) {
			if ($node['type'] === 'openconnector.contract-commit') {
				$commit = $node['config'];
			}
		}

		$this->assertNotNull(actual: $commit);
		$this->assertSame(expected: 'facts.key', actual: $commit['originKeyPosition']);
		$this->assertSame(expected: 'facts.url', actual: $commit['originUrlPosition']);
	}//end testTheInboundCommitStoresThemOnTheContract()
}//end class
