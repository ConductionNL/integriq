<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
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

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ContentScrubNode;
use OCA\Integriq\Service\OutboundContentGuard\DenylistSource;
use OCA\Integriq\Service\OutboundContentGuard\OutboundContentGuard;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowStepReport;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * The content-scrub flow node.
 */
final class ContentScrubNodeTest extends TestCase {

	/**
	 * A node over a real guard with an empty denylist.
	 *
	 * @param TestCase                                $test     The test that builds the mocks.
	 * @param list<array{name: string, type: string}> $denylist The denylist entries.
	 *
	 * @return ContentScrubNode
	 */
	public static function node(TestCase $test, array $denylist=[]): ContentScrubNode {
		$source = (fn () => $this->getMockBuilder(DenylistSource::class))->call($test)->getMock();
		$source->method('entries')->willReturn($denylist);
		$config = (fn () => $this->getMockBuilder(IConfig::class))->call($test)->getMock();
		$config->method('getSystemValueString')->willReturn('test-secret');
		$l10n = (fn () => $this->getMockBuilder(IL10N::class))->call($test)->getMock();
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters=[]): string => vsprintf($text, $parameters));

		return new ContentScrubNode(
			guard: new OutboundContentGuard(denylist: $source, config: $config, logger: (fn () => $this->getMockBuilder(LoggerInterface::class))->call($test)->getMock()),
			l10n: $l10n
		);
	}//end node()

	/**
	 * Run the node over items.
	 *
	 * @param array<string, mixed>       $config The step configuration.
	 * @param list<array<string, mixed>> $jsons  The item payloads.
	 *
	 * @return array{items: list<array<string, mixed>>, report: array<string, mixed>}
	 */
	private function scrub(array $config, array $jsons): array {
		$report = new FlowStepReport();
		$items  = array_map(static fn (array $json): array => ['json' => $json], $jsons);
		$out    = self::node(test: $this)->execute(new FlowNodeCall(items: $items, config: $config, context: [FlowStepReport::CONTEXT_KEY => $report]));

		return ['items' => array_column($out, 'json'), 'report' => $report->take()];
	}//end scrub()

	/**
	 * The spec scenario: a password in a description is redacted and counted.
	 *
	 * @return void
	 */
	public function testAPasswordIsRedacted(): void {
		$run = $this->scrub(config: ['fields' => ['description'], 'mode' => 'redact'], jsons: [['description' => 'wachtwoord: Zomer2026!', 'id' => 1]]);

		$this->assertSame('wachtwoord: [REDACTED:password]', $run['items'][0]['description']);
		$this->assertSame(['password' => 1], $run['items'][0]['_scrub']['findings']);
		$this->assertSame(['description' => ['password' => 1]], $run['items'][0]['_scrub']['fields']);
		$this->assertFalse($run['items'][0]['_scrub']['blocked']);
		$this->assertSame(['scrub' => ['password' => ['count' => 1]]], $run['report']);
	}//end testAPasswordIsRedacted()

	/**
	 * A list path reaches every element: the 150th comment is scrubbed like the first, with no cap.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-content-scrub-reaches-every-element-of-a-list-req-fng-005
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-150-comments
	 */
	public function testAListPathScrubsEveryElementPastAHundred(): void {
		$comments = [];
		for ($n = 1; $n <= 150; $n++) {
			$comments[] = ['id' => $n, 'body' => 'wachtwoord: Zomer2026!'];
		}

		$run = $this->scrub(config: ['fields' => ['text.summary', 'text.comments.*.body'], 'mode' => 'redact'], jsons: [['text' => ['summary' => 'ok', 'comments' => $comments]]]);

		$out = $run['items'][0]['text']['comments'];
		$this->assertCount(150, $out);
		foreach ($out as $comment) {
			$this->assertSame('wachtwoord: [REDACTED:password]', $comment['body']);
		}

		$this->assertSame(['password' => 150], $run['items'][0]['_scrub']['findings']);
		$this->assertArrayHasKey('text.comments.149.body', $run['items'][0]['_scrub']['fields']);
		$this->assertSame(150, $out[149]['id'], 'the other fields of an element are kept');
	}//end testAListPathScrubsEveryElementPastAHundred()

	/**
	 * A wildcard over a missing or scalar value names nothing; nested wildcards reach every level.
	 *
	 * @return void
	 */
	public function testWildcardsOverMissingValuesAndNestedLists(): void {
		$run = $this->scrub(
			config: ['fields' => ['missing.*.body', 'scalar.*', 'threads.*.replies.*.body'], 'mode' => 'block'],
			jsons: [['scalar' => 'x', 'threads' => [['replies' => [['body' => 'BSN 111222333'], ['body' => 'niets']]], ['replies' => [['body' => 'BSN 111222333']]]]]]
		);

		$this->assertSame(
			['threads.0.replies.0.body' => 'BSN [REDACTED:bsn]', 'threads.1.replies.0.body' => 'BSN [REDACTED:bsn]'],
			$run['items'][0]['_scrub']['proposal']
		);
	}//end testWildcardsOverMissingValuesAndNestedLists()

	/**
	 * Block mode leaves the field and carries the proposal; a clean item is not blocked.
	 *
	 * @return void
	 */
	public function testBlockKeepsTheFieldAndProposes(): void {
		$run = $this->scrub(
			config: ['fields' => ['body', 'meta.note'], 'mode' => 'block'],
			jsons: [['body' => 'BSN 111222333', 'meta' => ['note' => 'iban NL91ABNA0417164300']], ['body' => 'niets']]
		);

		$this->assertSame('BSN 111222333', $run['items'][0]['body']);
		$this->assertTrue($run['items'][0]['_scrub']['blocked']);
		$this->assertSame(['body' => 'BSN [REDACTED:bsn]', 'meta.note' => 'iban [REDACTED:iban]'], $run['items'][0]['_scrub']['proposal']);
		$this->assertSame(['bsn' => 1, 'iban' => 1], $run['items'][0]['_scrub']['findings']);
		$this->assertFalse($run['items'][1]['_scrub']['blocked']);
		$this->assertArrayNotHasKey('proposal', $run['items'][1]['_scrub']);
		$this->assertSame(['bsn' => ['count' => 1], 'iban' => ['count' => 1], 'blocked' => ['count' => 1]], $run['report']['scrub']);
	}//end testBlockKeepsTheFieldAndProposes()

	/**
	 * Report mode only counts; a missing, boolean or array field is skipped.
	 *
	 * @return void
	 */
	public function testReportOnlyCounts(): void {
		$run = $this->scrub(
			config: ['fields' => ['body', 'missing', 'flag', 'list'], 'mode' => 'report', 'output' => 'scan'],
			jsons: [['body' => 'BSN 111222333', 'flag' => true, 'list' => ['111222333']]]
		);

		$this->assertSame('BSN 111222333', $run['items'][0]['body']);
		$this->assertSame(['bsn' => 1], $run['items'][0]['scan']['findings']);
		$this->assertFalse($run['items'][0]['scan']['blocked']);
	}//end testReportOnlyCounts()

	/**
	 * The profile keys narrow the detectors and types.
	 *
	 * @return void
	 */
	public function testTheProfileNarrowsTheFindings(): void {
		$text = 'mail jan@example.org, BSN 111222333, wachtwoord: Zomer2026!';

		$all     = $this->scrub(config: ['fields' => ['t']], jsons: [['t' => $text]]);
		$secrets = $this->scrub(config: ['fields' => ['t'], 'detectors' => ['secret']], jsons: [['t' => $text]]);
		$bsnOnly = $this->scrub(config: ['fields' => ['t'], 'types' => ['bsn']], jsons: [['t' => $text]]);

		$this->assertSame(['email' => 1, 'bsn' => 1, 'password' => 1], $all['items'][0]['_scrub']['findings']);
		$this->assertSame(['password' => 1], $secrets['items'][0]['_scrub']['findings']);
		$this->assertSame('mail jan@example.org, BSN [REDACTED:bsn], wachtwoord: Zomer2026!', $bsnOnly['items'][0]['t']);
	}//end testTheProfileNarrowsTheFindings()

	/**
	 * A value found once is redacted everywhere for the listed types, and person-context words are configurable.
	 *
	 * @return void
	 */
	public function testEveryOccurrenceAndPersonContext(): void {
		$run = $this->scrub(
			config: ['fields' => ['t'], 'everyOccurrence' => ['bsn'], 'personContext' => ['jarig']],
			jsons: [['t' => 'BSN 111222333 en tel 111222333; jarig 12-03-1980.' . str_repeat(' -', 40) . ' geboren 01-01-1970']]
		);

		$this->assertSame('BSN [REDACTED:bsn] en tel [REDACTED:bsn]; jarig [REDACTED:birthdate].' . str_repeat(' -', 40) . ' geboren 01-01-1970', $run['items'][0]['t']);
	}//end testEveryOccurrenceAndPersonContext()

	/**
	 * Invalid configurations are refused.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalidConfigs(): array {
		return [
			'no fields'        => [[]],
			'empty field'      => [['fields' => ['']]],
			'unknown mode'     => [['fields' => ['a'], 'mode' => 'erase']],
			'unknown detector' => [['fields' => ['a'], 'detectors' => ['dna']]],
			'types not a list' => [['fields' => ['a'], 'types' => 'bsn']],
			'reserved output'  => [['fields' => ['a'], 'output' => 'binary']],
		];
	}//end invalidConfigs()

	/**
	 * Each invalid configuration is refused.
	 *
	 * @param array<string, mixed> $config The configuration.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidConfigs')]
	public function testAnInvalidConfigIsRefused(array $config): void {
		$this->expectException(UnexpectedValueException::class);
		self::node(test: $this)->validateConfig(config: $config);
	}//end testAnInvalidConfigIsRefused()

	/**
	 * The palette metadata and an empty page.
	 *
	 * @return void
	 */
	public function testPaletteAndEmptyPage(): void {
		$node = self::node(test: $this);

		$this->assertSame('integriq.content-scrub', $node->getId());
		$this->assertNotSame('', $node->getDisplayName());
		$this->assertNotSame('', $node->getDescription());
		$this->assertSame('eye-off-outline', $node->getIcon());
		$this->assertContains('fields', $node->configKeys());
		$this->assertNotEmpty($node->configForm());
		$this->assertSame([], $node->execute(new FlowNodeCall(items: [], config: [])));
	}//end testPaletteAndEmptyPage()
}//end class
