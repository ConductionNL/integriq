<?php

/**
 * The note-to-jira-comment mapping of the atlassian-jira-tempo package.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * A public note on a Jira-linked case becomes a Jira comment request; any other case gives no target.
 *
 * @spec openspec/changes/jira-tempo-write-back/specs/jira-tempo-sync/spec.md#requirement-a-public-note-becomes-a-jira-comment-req-jts-023
 */
final class JiraNoteOutboundPackageTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	/**
	 * The engine.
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
	 * Run the mapping on a note and a case.
	 *
	 * @param array<string, mixed> $note The note the trigger reports.
	 * @param array<string, mixed> $case The case.
	 *
	 * @return array<string, mixed>
	 */
	private function map(array $note, array $case): array {
		$path    = self::PACKAGE . '/mappings/note-to-jira-comment.json';
		$mapping = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

		return $this->engine->executeMapping($mapping, ['note' => $note, 'case' => $case]);
	}//end map()

	/**
	 * A note on a Jira-linked case is a comment request with one paragraph per block and the author line.
	 *
	 * @return void
	 */
	public function testNoteBecomesCommentRequest(): void {
		$out = $this->map(
			note: ['message' => "  First block.\n\nSecond block. \n", 'actorDisplayName' => 'Anna de Vries'],
			case: ['originSystem' => 'jira-cloud', 'originIdentifier' => 'CON-42']
		);

		$this->assertSame(expected: 'CON-42', actual: $out['target']);
		$this->assertSame(expected: "First block.\n\nSecond block.", actual: $out['message']);
		$this->assertSame(expected: 'Anna de Vries', actual: $out['author']);
		$this->assertSame(
			expected: [
				'body' => [
					'version' => 1,
					'type'    => 'doc',
					'content' => [
						['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'First block.']]],
						['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Second block.']]],
						['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Written in cloud by Anna de Vries', 'marks' => [['type' => 'em']]]]],
					],
				],
			],
			actual: $out['payload']
		);
	}//end testNoteBecomesCommentRequest()

	/**
	 * A case that is not linked to a Jira issue gives no target, so the flow posts nothing.
	 *
	 * @return void
	 */
	public function testUnlinkedCaseHasNoTarget(): void {
		$cases = [
			'github case'  => ['originSystem' => 'github', 'originIdentifier' => 'CON-42'],
			'no key'       => ['originSystem' => 'jira-cloud', 'originIdentifier' => ''],
			'not a key'    => ['originSystem' => 'jira-cloud', 'originIdentifier' => 'con 42'],
			'no origin'    => [],
		];
		foreach ($cases as $name => $case) {
			$out = $this->map(note: ['message' => 'hello'], case: $case);
			$this->assertNull(actual: $out['target'], message: $name);
		}
	}//end testUnlinkedCaseHasNoTarget()
}//end class
