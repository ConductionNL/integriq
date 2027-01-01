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
 * A story whose status label changed on GitHub names the status its case moves to.
 *
 * Runs `github-story-status` through OpenRegister's real mapping engine, and checks that the inbound flow hands
 * that name to dossiq's status step only when there is one.
 *
 * @spec openspec/changes/issue-tracker-story-structure/specs/issue-tracker-sync/spec.md#requirement-labels-are-a-storys-only-status-req-its-033
 */
final class GitHubStoryStatusFromLabelTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

	private MappingService $engine;

	/**
	 * Build the mapping engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * One package file.
	 *
	 * @param string $path The path inside the package.
	 *
	 * @return array The decoded file.
	 */
	private static function packageFile(string $path): array {
		$file = self::PACKAGE . '/' . $path;
		self::assertFileExists($file);

		return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
	}//end packageFile()

	/**
	 * The package settings with two status labels mapped to status names.
	 *
	 * @return array The settings.
	 */
	private function settings(): array {
		$settings = $this->engine->executeMapping(self::packageFile('mappings/github-issues-settings.json'), ['trigger' => true]);
		$this->assertSame([], $settings['labelStatuses']);
		$settings['labelStatuses'] = ['status:draft' => 'Concept', 'Status:Ready' => 'Gereed'];

		return $settings;
	}//end settings()

	/**
	 * A case carrying these labels as its tags.
	 *
	 * @param array $labels The labels.
	 *
	 * @return array The case.
	 */
	private static function case(array $labels): array {
		return ['tags' => $labels, 'properties' => []];
	}//end case()

	/**
	 * The status name for a case as written and as stored before.
	 *
	 * @param array      $now    The labels of the case as written.
	 * @param array|null $before The labels of the stored case, null for a new case.
	 *
	 * @return string The status name.
	 */
	private function statusName(array $now, ?array $before): string {
		$out = $this->engine->executeMapping(
			self::packageFile('mappings/github-story-status.json'),
			['case' => self::case($now), 'stored' => ($before === null ? null : self::case($before)), 'settings' => $this->settings()]
		);

		return (string)$out['statusName'];
	}//end statusName()

	/**
	 * A story whose label went from status:ready to status:draft moves to the draft status.
	 *
	 * @return void
	 */
	public function testTheCaseStatusFollowsTheLabel(): void {
		$this->assertSame('Concept', $this->statusName(['story', 'status:draft', 'points:3'], ['story', 'status:ready', 'points:3']));
		$this->assertSame('Gereed', $this->statusName(['Story', 'STATUS:READY'], ['story', 'status:draft']));
		$this->assertSame('Gereed', $this->statusName(['story', 'status:ready'], null));
	}//end testTheCaseStatusFollowsTheLabel()

	/**
	 * An unchanged status label, an echo of the outbound write, a non-story and other label changes move nothing.
	 *
	 * @return void
	 */
	public function testNoOtherFieldDrivesTheStatus(): void {
		$this->assertSame('', $this->statusName(['story', 'status:ready', 'points:5'], ['story', 'status:ready', 'points:3']));
		$this->assertSame('', $this->statusName(['bug', 'status:draft'], ['bug', 'status:ready']));
		$this->assertSame('', $this->statusName(['story', 'status:claimed'], ['story', 'status:ready']));
		$this->assertSame('', $this->statusName(['story'], ['story', 'status:ready']));
	}//end testNoOtherFieldDrivesTheStatus()

	/**
	 * The inbound flow runs dossiq's status step after the commit, only behind a filter on the status name.
	 *
	 * @return void
	 */
	public function testTheFlowMovesTheCaseOnlyWithAName(): void {
		$flow  = self::packageFile('flows/github-issue-inbound.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$next  = array_column($flow['edges'], 'to', 'from');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		$this->assertContains('written-case>initiator-type', $edges);
		$this->assertSame('story-status', $next['result-write']);
		$this->assertSame('github-story-status', $nodes['story-status']['config']['mapping']);
		$this->assertSame('status-changed', $next['story-status']);
		$this->assertSame(['!!' => [['var' => 'json.storyStatus.statusName']]], $nodes['status-changed']['config']['condition']);
		$this->assertSame('status-case', $next['status-changed']);
		$this->assertSame('set-status', $next['status-case']);
		$this->assertSame('dossiq.setStatus', $nodes['set-status']['type']);
		$this->assertSame('storyStatus.statusName', $nodes['set-status']['config']['statusFrom']);
		$this->assertArrayNotHasKey('exit', $nodes['commit']);
		$this->assertTrue($nodes['set-status']['exit']);
		$this->assertContains('mappings/github-story-status.json', self::packageFile('integriq-configuration.json')['files']['mappings']);
	}//end testTheFlowMovesTheCaseOnlyWithAName()
}//end class
