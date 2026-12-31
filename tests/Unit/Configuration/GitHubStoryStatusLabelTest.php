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
 * A story case moved to a status that `statusLabels` maps swaps its issue's status label.
 *
 * Runs `github-case-changes` and `case-to-github-issue-patch` through OpenRegister's real mapping engine.
 *
 * @spec openspec/changes/issue-tracker-story-structure/specs/issue-tracker-sync/spec.md#requirement-dossiq-changes-to-a-story-reach-github-req-its-032
 */
final class GitHubStoryStatusLabelTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

	private const DRAFT = 'status-draft-uuid';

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
	 * One package mapping.
	 *
	 * @param string $slug The mapping slug.
	 *
	 * @return array The mapping.
	 */
	private static function mapping(string $slug): array {
		$path = self::PACKAGE . '/mappings/' . $slug . '.json';
		self::assertFileExists($path);

		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end mapping()

	/**
	 * The package settings with two status labels mapped.
	 *
	 * @return array The settings.
	 */
	private function settings(): array {
		$settings = $this->engine->executeMapping(self::mapping('github-issues-settings'), ['trigger' => true]);
		$settings['statusLabels'] = [self::DRAFT => 'status:draft', 'status-ready-uuid' => 'status:ready'];
		$settings['repositories'] = ['example-org/example-repo'];

		return $settings;
	}//end settings()

	/**
	 * A case linked to an issue, with labels (its tags, a publication tag among them) and a status.
	 *
	 * @param array  $labels The case's labels.
	 * @param string $status The case status.
	 *
	 * @return array The case.
	 */
	private static function case(array $labels, string $status): array {
		return [
			'externalReference' => 'github:example-org/example-repo#7',
			'status'            => $status,
			'tags'              => array_merge(['publicatie:klaar'], $labels),
			'properties'        => [
				['name' => 'eigen', 'value' => 'own value'],
			],
		];
	}//end case()

	/**
	 * Run the changes mapping for a status change.
	 *
	 * @param array $case The case after the change.
	 *
	 * @return array The mapping output.
	 */
	private function changes(array $case): array {
		return $this->engine->executeMapping(
			self::mapping('github-case-changes'),
			['case' => $case, 'changedFields' => ['status'], 'settings' => $this->settings()]
		);
	}//end changes()

	/**
	 * Setting a story case back to draft gives its issue status:draft instead of status:ready.
	 *
	 * @return void
	 */
	public function testDraftReplacesReady(): void {
		$case = self::case(['story', 'status:ready', 'points:3'], self::DRAFT);
		$out  = $this->changes($case);

		$this->assertSame(['story', 'points:3', 'status:draft'], json_decode($out['changed']['labels'], true));

		$patch = $this->engine->executeMapping(
			self::mapping('case-to-github-issue-patch'),
			['changed' => $out['changed'], 'case' => $case, 'settings' => $this->settings()]
		);
		$this->assertSame(['story', 'points:3', 'status:draft'], $patch['patch']['labels']);
		$this->assertSame(['repository' => 'example-org/example-repo', 'number' => 7, 'reference' => 'github:example-org/example-repo#7'], $patch['target']);
	}//end testDraftReplacesReady()

	/**
	 * The case keeps the labels its issue now has as its tags, and its publication tag.
	 *
	 * @return void
	 */
	public function testCaseKeepsTheNewLabels(): void {
		$out = $this->changes(self::case(['story', 'Status:Ready'], self::DRAFT));

		$write = $out['labelWrite'];
		$this->assertArrayNotHasKey('externalReference', $write);
		$this->assertSame(['story', 'status:draft', 'publicatie:klaar'], $write['tags']);
		$this->assertArrayNotHasKey('properties', $write);
	}//end testCaseKeepsTheNewLabels()

	/**
	 * A status no label is mapped to, a non-story issue and an unchanged label set write nothing.
	 *
	 * @return void
	 */
	public function testNothingToSwap(): void {
		$unmapped = $this->changes(self::case(['story', 'status:ready'], 'other-uuid'));
		$this->assertArrayNotHasKey('labels', $unmapped['changed']);
		$this->assertNull($unmapped['labelWrite']);

		$notStory = $this->changes(self::case(['bug', 'status:ready'], self::DRAFT));
		$this->assertArrayNotHasKey('labels', $notStory['changed']);
		$this->assertNull($notStory['labelWrite']);

		$same = $this->changes(self::case(['story', 'status:draft'], self::DRAFT));
		$this->assertArrayNotHasKey('labels', $same['changed']);
		$this->assertNull($same['labelWrite']);
	}//end testNothingToSwap()
}//end class
