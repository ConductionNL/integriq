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

use OCA\Integriq\Flow\ContractMergeNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Service\Synchronization\FieldMerge;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\ObjectActivityAuditInterface;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowStepReport;
use OCA\OpenRegister\Service\Flow\IFlowWriteSimulation;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use UnexpectedValueException;

/**
 * The contract-merge flow node, with the contract read stubbed.
 */
final class ContractMergeNodeTest extends TestCase {

	/**
	 * The audit entries written.
	 *
	 * @var list<array{0: string, 1: string, 2: array}>
	 */
	private array $audited = [];

	/**
	 * The contract service; its `find` stands in for the contract's stored `fieldHashes`.
	 *
	 * @var SynchronizationContractServiceInterface&MockObject
	 */
	private SynchronizationContractServiceInterface $contracts;

	/**
	 * Set up the stubs.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->contracts = $this->createMock(SynchronizationContractServiceInterface::class);
	}//end setUp()

	/**
	 * The node over the stubs.
	 *
	 * @return ContractMergeNode
	 */
	private function node(): ContractMergeNode {
		$audit = $this->createMock(ObjectActivityAuditInterface::class);
		$audit->method('record')->willReturnCallback(
			function (string $objectUuid, string $action, array $context=[]): void {
				$this->audited[] = [$objectUuid, $action, $context];
			}
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters=[]): string => vsprintf($text, $parameters));

		return new ContractMergeNode(contracts: $this->contracts, audit: $audit, l10n: $l10n, logger: $this->createMock(LoggerInterface::class));
	}//end node()

	/**
	 * An item as contract-match and the reads leave it: source, target and the contract stamp.
	 *
	 * @param array<string, mixed> $source The source record.
	 * @param array<string, mixed> $target The target record.
	 * @param array<string, mixed> $stamp  The contract stamp.
	 *
	 * @return array<string, mixed>
	 */
	private static function item(array $source, array $target, array $stamp): array {
		return ['json' => ['source' => $source, 'target' => $target, 'contract' => $stamp + ['targetId' => 'case-1']]];
	}//end item()

	/**
	 * The step configuration for a title and body merge.
	 *
	 * @return array<string, mixed>
	 */
	private static function config(): array {
		return ['fields' => ['title', 'body'], 'sourceTimePath' => 'source.updated_at', 'targetTimePath' => 'target.updated'];
	}//end config()

	/**
	 * Run the node.
	 *
	 * @param list<array<string, mixed>> $items  The items.
	 * @param array<string, mixed>       $config The configuration.
	 *
	 * @return array{items: list<array<string, mixed>>, report: array<string, mixed>}
	 */
	private function merge(array $items, array $config): array {
		$report = new FlowStepReport();
		$out    = $this->node()->execute(new FlowNodeCall(items: $items, config: $config, context: [FlowStepReport::CONTEXT_KEY => $report]));

		return ['items' => array_column($out, 'json'), 'report' => $report->take()];
	}//end merge()

	/**
	 * One side changed: the source title goes to the target, the target body to the source.
	 *
	 * @return void
	 */
	public function testOneSideChanged(): void {
		$hashes = ['title' => FieldMerge::hash(value: 'T'), 'body' => FieldMerge::hash(value: 'B')];
		$run    = $this->merge(items: [self::item(source: ['title' => 'New T', 'body' => 'B'], target: ['title' => 'T', 'body' => 'New B'], stamp: ['fieldHashes' => $hashes])], config: self::config());
		$merge  = $run['items'][0]['_merge'];

		$this->assertSame('both', $merge['outcome']);
		$this->assertSame(['title' => 'New T'], $merge['toTarget']);
		$this->assertSame(['body' => 'New B'], $merge['toSource']);
		$this->assertSame([], $merge['conflicts']);
		$this->assertSame(['title' => FieldMerge::hash(value: 'New T'), 'body' => FieldMerge::hash(value: 'New B')], $merge['fieldHashes']);
		$this->assertSame([], $this->audited);
		$this->assertSame(['merge' => ['both' => ['count' => 1]]], $run['report']);
	}//end testOneSideChanged()

	/**
	 * Both changed: the later wins and the conflict goes on the target's audit trail.
	 *
	 * @return void
	 */
	public function testBothChangedIsAudited(): void {
		$hashes = ['title' => FieldMerge::hash(value: 'Old'), 'body' => FieldMerge::hash(value: 'B')];
		$item   = self::item(
			source: ['title' => 'Issue title', 'body' => 'B', 'updated_at' => '2026-12-21T10:05:00+01:00'],
			target: ['title' => 'Case title', 'body' => 'B', 'updated' => '2026-12-21T10:00:00+01:00'],
			stamp: ['fieldHashes' => $hashes]
		);
		$merge = $this->merge(items: [$item], config: self::config())['items'][0]['_merge'];

		$this->assertSame(FieldMerge::TO_TARGET, $merge['outcome']);
		$this->assertSame(['title' => 'Issue title'], $merge['toTarget']);
		$this->assertCount(1, $this->audited);
		[$uuid, $action, $context] = $this->audited[0];
		$this->assertSame(['case-1', 'sync.conflict'], [$uuid, $action]);
		$this->assertSame('Case title', $context['target']['value']);
		$this->assertSame('Issue title', $context['source']['value']);
	}//end testBothChangedIsAudited()

	/**
	 * An echo and an untouched pair are unchanged and not written.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-an-echo-is-skipped
	 */
	public function testEchoAndUntouchedAreUnchanged(): void {
		$hashes = ['title' => FieldMerge::hash(value: 'Old'), 'body' => FieldMerge::hash(value: 'B')];
		$run    = $this->merge(items: [self::item(source: ['title' => 'Same', 'body' => 'B'], target: ['title' => 'Same', 'body' => 'B'], stamp: ['fieldHashes' => $hashes])], config: self::config());

		$this->assertSame(FieldMerge::UNCHANGED, $run['items'][0]['_merge']['outcome']);
		$this->assertSame([], $run['items'][0]['_merge']['toTarget']);
		$this->assertSame([], $run['items'][0]['_merge']['toSource']);
		$this->assertSame([], $this->audited);
	}//end testEchoAndUntouchedAreUnchanged()

	/**
	 * Without hashes on the stamp, the contract is read by its uuid.
	 *
	 * @return void
	 */
	public function testTheContractIsReadWhenTheStampLacksHashes(): void {
		$this->contracts->expects($this->once())->method('find')->with('contract-9')->willReturn(
			['uuid' => 'contract-9', 'fieldHashes' => ['title' => FieldMerge::hash(value: 'T'), 'body' => FieldMerge::hash(value: 'B')]]
		);

		$merge = $this->merge(items: [self::item(source: ['title' => 'T', 'body' => 'B'], target: ['title' => 'T', 'body' => 'B'], stamp: ['contractUuid' => 'contract-9'])], config: self::config())['items'][0]['_merge'];

		$this->assertSame(FieldMerge::UNCHANGED, $merge['outcome']);
	}//end testTheContractIsReadWhenTheStampLacksHashes()

	/**
	 * A new contract has no hashes: the target side gets every source value, the source every target-only value.
	 *
	 * @return void
	 */
	public function testANewContractTakesEverySide(): void {
		$merge = $this->merge(items: [self::item(source: ['title' => 'T'], target: ['body' => 'B'], stamp: [])], config: self::config() + ['direction' => FieldMerge::TO_TARGET])['items'][0]['_merge'];

		$this->assertSame(['title' => 'T'], $merge['toTarget']);
		$this->assertSame([], $merge['toSource']);
	}//end testANewContractTakesEverySide()

	/**
	 * A failed contract read stops the step, or is carried on the item with onError continue.
	 *
	 * @return void
	 */
	public function testAFailedReadFollowsTheErrorPolicy(): void {
		$this->contracts->method('find')->willThrowException(new RuntimeException('gone'));
		$item = self::item(source: ['title' => 'T'], target: ['title' => 'T'], stamp: ['contractUuid' => 'missing']);

		$carried = $this->merge(items: [$item], config: self::config() + ['onError' => 'continue'])['items'][0];
		$this->assertStringContainsString('gone', $carried['__error']['message']);
		$this->assertArrayNotHasKey('_merge', $carried);

		$this->expectException(FlowNodeException::class);
		$this->merge(items: [$item], config: self::config());
	}//end testAFailedReadFollowsTheErrorPolicy()

	/**
	 * Invalid configurations are refused.
	 *
	 * @return void
	 */
	public function testAnInvalidConfigIsRefused(): void {
		foreach ([[], ['fields' => []], ['fields' => ['a'], 'direction' => 'sideways'], ['fields' => ['a'], 'output' => 'json']] as $config) {
			try {
				$this->node()->validateConfig(config: $config);
				$this->fail('accepted ' . json_encode($config));
			} catch (UnexpectedValueException $exception) {
				$this->assertNotSame('', $exception->getMessage());
			}
		}
	}//end testAnInvalidConfigIsRefused()

	/**
	 * The palette metadata and an empty page.
	 *
	 * @return void
	 */
	public function testPaletteAndEmptyPage(): void {
		$node = $this->node();

		$this->assertSame('integriq.contract-merge', $node->getId());
		$this->assertNotSame('', $node->getDisplayName());
		$this->assertNotSame('', $node->getDescription());
		$this->assertSame('call-merge', $node->getIcon());
		$this->assertContains('sourceTimePath', $node->configKeys());
		$this->assertNotEmpty($node->configForm());
		$this->assertSame([], $node->execute(new FlowNodeCall(items: [], config: [])));
	}//end testPaletteAndEmptyPage()
	/**
	 * A dry run merges like a run and writes no conflict on the audit trail.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-a-dry-run-writes-no-merge-conflict
	 */
	public function testADryRunMergesAndAuditsNothing(): void {
		$hashes = ['title' => FieldMerge::hash(value: 'Old'), 'body' => FieldMerge::hash(value: 'B')];
		$item   = self::item(
			source: ['title' => 'Issue title', 'body' => 'B', 'updated_at' => '2026-12-21T10:05:00+01:00'],
			target: ['title' => 'Case title', 'body' => 'B', 'updated' => '2026-12-21T10:00:00+01:00'],
			stamp: ['fieldHashes' => $hashes]
		);
		$node = $this->node();
		$out  = $node->simulate(call: new FlowNodeCall(items: [$item], config: self::config(), context: ['mode' => 'dry-run']));

		$this->assertInstanceOf(IFlowWriteSimulation::class, $node);
		$this->assertSame(['title' => 'Issue title'], $out[0]['json']['_merge']['toTarget']);
		$this->assertCount(1, $out[0]['json']['_merge']['conflicts']);
		$this->assertSame([], $this->audited);
	}//end testADryRunMergesAndAuditsNothing()

}//end class
