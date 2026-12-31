<?php

/**
 * The sync flows read their settings once per run, not once per item.
 *
 * A step that applies a package's settings mapping (and the Jira status
 * table) declares its output as a run constant: OpenRegister keeps it once in
 * the run's token and lays it under every later step's items, in the run and
 * in every sub-flow it calls. The items the polls fan out then carry only
 * their own record, which is what keeps a backfill of hundreds of issues
 * inside a 512 MB PHP process.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the run constants of the Jira/Tempo and GitHub packages.
 */
final class PackageRunConstantsTest extends TestCase {

	private const PACKAGES = __DIR__ . '/../../../configurations';

	/**
	 * The settings mapping of each package.
	 *
	 * @var array<string, string>
	 */
	private const SETTINGS_MAPPINGS = [
		'atlassian-jira-tempo' => 'jira-tempo-settings',
		'github-issues' => 'github-issues-settings',
	];

	/**
	 * Every top-level step of the two packages that applies the package's settings mapping.
	 *
	 * @return array<string, array{0: array}> The step, by flow and step id.
	 */
	public static function settingsSteps(): array {
		$steps = [];
		foreach (self::SETTINGS_MAPPINGS as $package => $mapping) {
			foreach (glob(self::PACKAGES . '/' . $package . '/flows/*.json') as $path) {
				foreach (self::nodes(path: $path) as $node) {
					if (($node['config']['mapping'] ?? null) === $mapping) {
						$steps[$package . '/' . basename($path, '.json') . '#' . $node['id']] = [$node];
					}
				}
			}
		}

		return $steps;
	}//end settingsSteps()

	/**
	 * Every step that applies the settings mapping keeps its output as a run constant.
	 *
	 * @param array $node The step.
	 *
	 * @return void
	 */
	#[DataProvider('settingsSteps')]
	public function testTheSettingsAreARunConstant(array $node): void {
		$this->assertSame([(string)$node['config']['output']], ($node['runConstants'] ?? null), 'the settings are kept once per run');
	}//end testTheSettingsAreARunConstant()

	/**
	 * Both packages read their settings in more than one flow, so the provider cannot pass on nothing.
	 *
	 * @return void
	 */
	public function testThePackagesReadTheirSettings(): void {
		$this->assertGreaterThanOrEqual(14, count(self::settingsSteps()));
	}//end testThePackagesReadTheirSettings()

	/**
	 * The Jira polls keep the status table once, and drop the raw status list and the probe before the pages are read.
	 *
	 * @return void
	 */
	public function testThePollFansOutOnlyTheIssues(): void {
		$poll = self::byId(path: self::PACKAGES . '/atlassian-jira-tempo/flows/jira-issues-poll.json');
		$webhook = self::byId(path: self::PACKAGES . '/atlassian-jira-tempo/flows/jira-webhook.json');

		$this->assertSame(['jiraStatuses'], $poll['categories']['runConstants']);
		$this->assertSame(['jiraStatuses'], $webhook['categories']['runConstants']);
		$this->assertSame(['statuses', 'probe'], $poll['lookups-tidy']['config']['remove']);
		$this->assertSame(
			['categories>lookups-tidy', 'lookups-tidy>pages'],
			array_values(array_intersect(self::edges(path: self::PACKAGES . '/atlassian-jira-tempo/flows/jira-issues-poll.json'), ['categories>lookups-tidy', 'lookups-tidy>pages']))
		);
	}//end testThePollFansOutOnlyTheIssues()

	/**
	 * The CRM poll keeps the context every CRM issue of one run shares once.
	 *
	 * @return void
	 */
	public function testTheCrmContextIsARunConstant(): void {
		$poll = self::byId(path: self::PACKAGES . '/atlassian-jira-tempo/flows/crm-poll.json');

		$this->assertSame(['crmContext'], $poll['context']['runConstants']);
	}//end testTheCrmContextIsARunConstant()

	/**
	 * A flow's top-level steps.
	 *
	 * @param string $path The flow document.
	 *
	 * @return array<int, array> The steps.
	 */
	private static function nodes(string $path): array {
		$flow = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

		return (array)$flow['nodes'];
	}//end nodes()

	/**
	 * A flow's top-level steps by id.
	 *
	 * @param string $path The flow document.
	 *
	 * @return array<string, array> The steps.
	 */
	private static function byId(string $path): array {
		return array_column(self::nodes(path: $path), null, 'id');
	}//end byId()

	/**
	 * A flow's edges as `from>to`.
	 *
	 * @param string $path The flow document.
	 *
	 * @return array<int, string> The edges.
	 */
	private static function edges(string $path): array {
		$flow = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

		return array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], (array)$flow['edges']);
	}//end edges()
}//end class
