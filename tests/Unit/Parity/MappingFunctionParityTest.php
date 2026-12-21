<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Parity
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

namespace OCA\Integriq\Tests\Unit\Parity;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\JiraTempoSync\AdfMarkdown;
use OCA\Integriq\Service\JiraTempoSync\AdfText;
use OCA\Integriq\Service\JiraTempoSync\CommentParts;
use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCaseMapper;
use OCA\Integriq\Service\JiraTempoSync\TempoWorklogMapper;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\SourceMappingService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Tests\Unit\Twig\Format\AdfToTextTest;
use OCA\Integriq\Twig\Format\AdfToMarkdown;
use OCA\Integriq\Twig\Format\AdfToText;
use OCA\Integriq\Twig\MappingRuntime;
use OCA\Integriq\Twig\MappingTransformRuntime;
use OCA\OpenRegister\Service\FileService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The generic mapping functions give what the JiraTempoSync classes they replace give, on the
 * same synthetic input. The old classes stay until the parity gate passes; this test goes with them.
 */
final class MappingFunctionParityTest extends TestCase {

	/**
	 * Kinds and identifiers the sync derives ids for.
	 *
	 * @return array<string, array{0: string, 1: string|int}>
	 */
	public static function ids(): array {
		return [
			'issue by numeric id' => ['issue', 10001],
			'case'                => ['case', '10042'],
			'worklog'             => ['worklog', '4242'],
			'project by key'      => ['project', 'ABC'],
			'employee'            => ['employee', '5b10a2844c20165700ede21g'],
			'leave'               => ['leave', '5b10a2844c20165700ede21g:vacation:2026-01-05'],
			'worklog part'        => ['worklog-part', '98a5d46e-e893-5e91-b710-a7a318632c36#1'],
			'unicode'             => ['note', 'ë-ß-€'],
		];
	}//end ids()

	/**
	 * `uuidFor('jira:<kind>:<id>', 'url')` is JiraIds' uuid, byte for byte.
	 *
	 * @param string     $kind  The kind.
	 * @param string|int $ident The identifier.
	 *
	 * @return void
	 */
	#[DataProvider('ids')]
	public function testUuidForEqualsJiraIds(string $kind, string|int $ident): void {
		$runtime = new MappingRuntime(
			$this->createMock(MappingService::class),
			$this->createMock(CallService::class),
			$this->createMock(FileService::class),
			$this->createMock(SourceMappingService::class),
			$this->createMock(SynchronizationContractService::class),
		);

		$this->assertSame(
			expected: (new JiraIds())->uuid(kind: $kind, ident: $ident),
			actual: $runtime->uuidFor(name: 'jira:' . $kind . ':' . $ident, namespace: 'url')
		);
	}//end testUuidForEqualsJiraIds()

	/**
	 * ADF documents covering every node type both converters handle.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function documents(): array {
		$fixture   = json_decode((string)file_get_contents(__DIR__ . '/../Twig/Format/fixtures/adf-markdown.json'), true);
		$text      = static fn (string $value, array $marks=[]): array => ['type' => 'text', 'text' => $value, 'marks' => $marks];
		$paragraph = static fn (array ...$content): array => ['type' => 'paragraph', 'content' => $content];
		$item      = static fn (array ...$content): array => ['type' => 'listItem', 'content' => $content];

		return [
			'the markdown fixture' => [$fixture['doc']],
			'the text fixture'     => [AdfToTextTest::document()],
			'nested lists'         => [[
				'type' => 'doc',
				'content' => [
					[
						'type' => 'orderedList',
						'attrs' => ['order' => 0],
						'content' => [
							$item($paragraph($text('een')), ['type' => 'bulletList', 'content' => [$item($paragraph($text('diep', [['type' => 'em']])))]]),
							$item($paragraph($text('twee'))),
						],
					],
					['type' => 'heading', 'attrs' => ['level' => 9], 'content' => [$text('Kop')]],
					['type' => 'panel', 'content' => [$paragraph($text('let op')), $paragraph($text('echt'))]],
					['type' => 'rule'],
				],
			]],
			'marks and inline nodes' => [[
				'type' => 'doc',
				'content' => [
					$paragraph(
						$text('link', [['type' => 'link', 'attrs' => ['href' => 'https://example.org']], ['type' => 'strong']]),
						$text(' '),
						$text('weg', [['type' => 'strike'], ['type' => 'underline']]),
						['type' => 'hardBreak'],
						['type' => 'emoji', 'attrs' => ['shortName' => ':smile:', 'text' => '']],
						['type' => 'inlineCard', 'attrs' => ['url' => 'https://example.org/card']],
						['type' => 'mention', 'attrs' => ['text' => 'Piet']]
					),
					['type' => 'blockquote', 'content' => [$paragraph($text('citaat'))]],
					['type' => 'codeBlock', 'attrs' => ['language' => 'sql'], 'content' => [$text('select 1;')]],
					['type' => 'mediaGroup', 'content' => [['type' => 'media', 'attrs' => ['url' => 'https://example.org/f.png']]]],
				],
			]],
			'a list of nodes'      => [[$paragraph($text('a')), $paragraph($text('b'))]],
			'a string'             => ['  platte tekst '],
			'a number'             => [12.5],
			'nothing'              => [null],
			'an unknown node'      => [['type' => 'expand', 'content' => [$paragraph($text('binnen'))]]],
		];
	}//end documents()

	/**
	 * AdfToMarkdown gives AdfMarkdown's output.
	 *
	 * @param mixed $document The document.
	 *
	 * @return void
	 */
	#[DataProvider('documents')]
	public function testAdfToMarkdownEqualsAdfMarkdown(mixed $document): void {
		$this->assertSame(expected: (new AdfMarkdown())->markdown(node: $document), actual: (new AdfToMarkdown())->convert(value: $document));
	}//end testAdfToMarkdownEqualsAdfMarkdown()

	/**
	 * AdfToText gives AdfText's output.
	 *
	 * @param mixed $document The document.
	 *
	 * @return void
	 */
	#[DataProvider('documents')]
	public function testAdfToTextEqualsAdfText(mixed $document): void {
		$this->assertSame(expected: (new AdfText())->plain(node: $document), actual: (new AdfToText())->convert(value: $document));
	}//end testAdfToTextEqualsAdfText()

	/**
	 * Truncated Jira comments: the comment-parts fixture's long cases and a few more.
	 *
	 * Jira marks a comment truncated only past COMMENT_MAX_CHARS, so it always gives
	 * at least two parts; that is where textChunks labels its parts too.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function longComments(): array {
		$fixture = json_decode((string)file_get_contents(__DIR__ . '/../Service/JiraTempoSync/fixtures/comment-parts.json'), true);
		$cases   = [];
		foreach ($fixture as $name => $case) {
			if (($case['job']['truncated'] ?? false) === true) {
				$cases['fixture ' . $name] = [(string)$case['job']['fullMessage']];
			}
		}

		$cases['words']           = [str_repeat('word ', 450)];
		$cases['lines']           = [str_repeat("Een regel tekst.\n", 130)];
		$cases['one long run']    = [str_repeat('x', 2100)];
		$cases['multibyte']       = [str_repeat('ëëë ', 600)];
		$cases['early break only'] = ['kort ' . str_repeat('y', 1500)];

		return $cases;
	}//end longComments()

	/**
	 * textChunks at the Jira size gives CommentParts' messages.
	 *
	 * @param string $full The full comment.
	 *
	 * @return void
	 */
	#[DataProvider('longComments')]
	public function testTextChunksEqualsCommentParts(string $full): void {
		$parts = (new CommentParts())->split(note: ['message' => 'x', 'fullMessage' => $full, 'truncated' => true]);
		$size  = (JiraIssueCaseMapper::COMMENT_MAX_CHARS - 10);

		$this->assertGreaterThan(expected: 1, actual: count($parts));
		$this->assertSame(expected: array_column($parts, 'message'), actual: (new MappingTransformRuntime())->textChunks(text: $full, size: $size));
	}//end testTextChunksEqualsCommentParts()

	/**
	 * Worklog durations in seconds, around and over the 24-hour cap.
	 *
	 * @return array<string, array{0: int}>
	 */
	public static function durations(): array {
		$cases = [];
		foreach ([0, 1, 7, 36, 900, 5400, 86399, 86400, 86401, 100000, 180000, 200000, 259199, 259200, 360000, 1000001] as $seconds) {
			$cases[$seconds . ' s'] = [$seconds];
		}

		return $cases;
	}//end durations()

	/**
	 * splitQuantity(hours, 24, 2, 0.01) gives TempoWorklogMapper's part hours, and uuidFor its part ids.
	 *
	 * @param int $seconds The worklog's time spent.
	 *
	 * @return void
	 */
	#[DataProvider('durations')]
	public function testSplitQuantityEqualsTheWorklogSplit(int $seconds): void {
		$worklog = ['tempoWorklogId' => 4243, 'issue' => ['id' => 99999], 'author' => ['accountId' => 'acc-2'], 'startDate' => '2026-09-02', 'timeSpentSeconds' => $seconds];
		$entries = (new TempoWorklogMapper())->entries(worklog: $worklog);
		$hours   = round(($seconds / 3600), 4);

		$this->assertSame(
			expected: array_column($entries, 'hours'),
			actual: (new MappingTransformRuntime())->splitQuantity(total: $hours, cap: TempoWorklogMapper::MAX_HOURS_PER_BOOKING, decimals: 2, minimum: 0.01)
		);

		$runtime = new MappingRuntime(
			$this->createMock(MappingService::class),
			$this->createMock(CallService::class),
			$this->createMock(FileService::class),
			$this->createMock(SourceMappingService::class),
			$this->createMock(SynchronizationContractService::class),
		);
		foreach (array_slice($entries, 1, null, true) as $index => $entry) {
			$name = 'jira:worklog-part:' . $entries[0]['@self']['id'] . '#' . $index;
			$this->assertSame(expected: $entry['@self']['id'], actual: $runtime->uuidFor(name: $name, namespace: 'url'));
		}
	}//end testSplitQuantityEqualsTheWorklogSplit()
}//end class
