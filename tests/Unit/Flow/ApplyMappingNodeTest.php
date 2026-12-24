<?php

/**
 * Unit tests for ApplyMappingNode (`openconnector.apply-mapping`).
 *
 * The core semantics under test: the mapping runs once per item inside ONE
 * step execution, the result replaces the record unless an output key routes
 * it, and a failed item is explicit error state — never a silently unmapped
 * record shaped like a mapped one.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ApplyMappingNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Service\MappingService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\WorkflowEngine\IManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use UnexpectedValueException;

/**
 * Tests for the apply-mapping flow node.
 */
class ApplyMappingNodeTest extends TestCase {

	/**
	 * The mapping engine double.
	 *
	 * @var MappingService&MockObject
	 */
	private $mappingService;

	/**
	 * The user manager double.
	 *
	 * @var IUserManager&MockObject
	 */
	private $userManager;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * The node under test.
	 *
	 * @var ApplyMappingNode
	 */
	private ApplyMappingNode $node;

	/**
	 * Build the node with doubles for everything it delegates to.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->mappingService = $this->createMock(MappingService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->willReturn('/apps/integriq/img/flow-synchronization-run.svg');

		$this->node = new ApplyMappingNode(
			mappingService: $this->mappingService,
			flowOwner: new FlowOwner(
				userManager: $this->userManager,
				userSession: $this->createMock(IUserSession::class),
				l10n: $l10n
			),
			l10n: $l10n,
			urlGenerator: $urlGenerator,
			logger: $this->logger
		);

	}//end setUp()

	/**
	 * The palette metadata is present and app-namespaced.
	 *
	 * @return void
	 */
	public function testPaletteMetadata(): void {
		$this->assertSame('openconnector.apply-mapping', $this->node->getId());
		$this->assertNotSame('', $this->node->getDisplayName());
		$this->assertNotSame('', $this->node->getDescription());
		$this->assertNotSame('', $this->node->getIcon());
		$this->assertTrue($this->node->isAvailableForScope(IManager::SCOPE_ADMIN));
		$this->assertTrue($this->node->isAvailableForScope(IManager::SCOPE_USER));
		$this->assertFalse($this->node->isAvailableForScope(-1));

	}//end testPaletteMetadata()

	/**
	 * The config vocabulary is pinned, and the form describes only known keys.
	 *
	 * @return void
	 */
	public function testConfigVocabularyIsPinned(): void {
		$this->assertSame(['mapping', 'input', 'output', 'onError', 'ownership', 'exists'], $this->node->configKeys());

		foreach ($this->node->configForm() as $field) {
			$this->assertContains($field['key'], $this->node->configKeys());
			$this->assertNotSame('', (string)($field['label'] ?? ''));
		}

	}//end testConfigVocabularyIsPinned()

	/**
	 * An inline mapping definition is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsInlineMapping(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/inline definition/');

		$this->node->validateConfig(['mapping' => ['sourceProperty' => 'targetProperty']]);

	}//end testValidateRejectsInlineMapping()

	/**
	 * A step naming no mapping is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsMissingMapping(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/mapping/');

		$this->node->validateConfig(['output' => 'mapped']);

	}//end testValidateRejectsMissingMapping()

	/**
	 * A reserved output key is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsReservedOutputKey(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/reserved/');

		$this->node->validateConfig(['mapping' => 'demo-mapping', 'output' => 'json']);

	}//end testValidateRejectsReservedOutputKey()

	/**
	 * An empty `input` path is accepted at save: it maps the whole item, as execute() does.
	 *
	 * @return void
	 */
	public function testValidateAcceptsAnEmptyInputPath(): void {
		$this->node->validateConfig(['mapping' => 'demo-mapping', 'input' => '']);
		$this->node->validateConfig(['mapping' => 'demo-mapping', 'input' => ' ']);
		$this->addToAssertionCount(2);
	}//end testValidateAcceptsAnEmptyInputPath()

	/**
	 * An `input` that is not a string is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsANonStringInputPath(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/input/');

		$this->node->validateConfig(['mapping' => 'demo-mapping', 'input' => ['payload']]);
	}//end testValidateRejectsANonStringInputPath()

	/**
	 * An unknown `onError` policy is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsUnknownOnErrorPolicy(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/onError/');

		$this->node->validateConfig(['mapping' => 'demo-mapping', 'onError' => 'explode']);

	}//end testValidateRejectsUnknownOnErrorPolicy()

	/**
	 * An `input` path that resolves to no object raises — nothing is mapped.
	 *
	 * @return void
	 */
	public function testUnresolvableInputPathRaises(): void {
		$this->givenOwner();

		$this->mappingService->expects($this->never())->method('executeMapping');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/did not resolve/');

		$this->node->execute(new FlowNodeCall(
			[['json' => ['name' => 'no payload key here']]],
			['mapping' => 'demo-mapping', 'input' => 'payload.data'],
			$this->context()
		));

	}//end testUnresolvableInputPathRaises()

	/**
	 * A run whose context names no step falls back to the node id in error state.
	 *
	 * @return void
	 */
	public function testUnnamedStepFallsBackToTheNodeId(): void {
		$this->givenOwner();

		$this->mappingService->method('executeMapping')
			->willThrowException(new RuntimeException('unmappable'));

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['name' => 'bad']]],
			['mapping' => 'demo-mapping', 'onError' => 'continue'],
			['triggeredBy' => 'alice']
		));

		$this->assertSame('openconnector.apply-mapping', $out[0]['json'][FlowNodeSupport::ERROR_KEY]['step']);

	}//end testUnnamedStepFallsBackToTheNodeId()

	/**
	 * Every item is mapped in one execution, and the result replaces the record.
	 *
	 * @return void
	 */
	public function testMapsEveryItemReplacingTheRecord(): void {
		$this->givenOwner();

		$inputsSeen = [];
		$this->mappingService->expects($this->exactly(2))
			->method('executeMapping')
			->willReturnCallback(
				static function ($mapping, array $input) use (&$inputsSeen): array {
					$inputsSeen[] = ['mapping' => $mapping, 'input' => $input];

					return ['mapped' => $input['name']];
				}
			);

		$out = $this->node->execute(new FlowNodeCall(
			[
				['json' => ['name' => 'first', 'extra' => true]],
				['json' => ['name' => 'second']],
			],
			['mapping' => 'demo-mapping'],
			$this->context()
		));

		$this->assertCount(2, $out);
		$this->assertSame(['mapped' => 'first'], $out[0]['json']);
		$this->assertSame(['mapped' => 'second'], $out[1]['json']);
		$this->assertSame(['item' => 0], $out[0]['pairedItem']);
		$this->assertSame(['item' => 1], $out[1]['pairedItem']);
		$this->assertSame('demo-mapping', $inputsSeen[0]['mapping']);
		$this->assertSame(['name' => 'first', 'extra' => true], $inputsSeen[0]['input']);

	}//end testMapsEveryItemReplacingTheRecord()

	/**
	 * `input` scopes what is mapped and `output` routes the result beside it.
	 *
	 * @return void
	 */
	public function testInputPathAndOutputKeyModes(): void {
		$this->givenOwner();

		$this->mappingService->expects($this->once())
			->method('executeMapping')
			->willReturnCallback(
				function ($mapping, array $input): array {
					$this->assertSame(['a' => 1], $input);

					return ['b' => 2];
				}
			);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['raw' => ['a' => 1], 'keep' => 'me']]],
			['mapping' => 'demo-mapping', 'input' => 'raw', 'output' => 'mapped'],
			$this->context()
		));

		$this->assertCount(1, $out);
		$this->assertSame(['b' => 2], $out[0]['json']['mapped']);
		$this->assertSame('me', $out[0]['json']['keep']);
		$this->assertSame(['a' => 1], $out[0]['json']['raw']);

	}//end testInputPathAndOutputKeyModes()

	/**
	 * A mapping that refuses an item leaves the record as it was and marks it `_rejected` with the reason.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-call-paging-and-refusals/specs/flow-sync-steps/spec.md#requirement-a-refused-item-reaches-the-contracts-last-error-req-fng-004
	 */
	public function testARefusingMappingMarksTheItemRejected(): void {
		$this->givenOwner();
		$this->mappingService->method('executeMapping')->willReturnOnConsecutiveCalls(
			['_rejected' => ['reason' => 'no project key']],
			['b' => 2]
		);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['raw' => ['a' => 1]]], ['json' => ['raw' => ['a' => 2]]]],
			['mapping' => 'demo-mapping', 'output' => 'mapped'],
			$this->context()
		));

		$this->assertSame(['reason' => 'no project key', 'mapping' => 'demo-mapping', 'step' => 'step-map'], $out[0]['json']['_rejected']);
		$this->assertArrayNotHasKey('mapped', $out[0]['json'], 'a refused item is not shaped like a mapped one');
		$this->assertSame(['a' => 1], $out[0]['json']['raw']);
		$this->assertSame(['b' => 2], $out[1]['json']['mapped']);
		$this->assertArrayNotHasKey('_rejected', $out[1]['json']);

	}//end testARefusingMappingMarksTheItemRejected()

	/**
	 * Under `continue` a failed item carries explicit error state and the page goes on.
	 *
	 * @return void
	 */
	public function testContinuePolicyWritesErrorState(): void {
		$this->givenOwner();

		$this->mappingService->method('executeMapping')->willReturnCallback(
			static function ($mapping, array $input): array {
				if (($input['name'] ?? null) === 'bad') {
					throw new RuntimeException('unmappable');
				}

				return ['mapped' => $input['name']];
			}
		);

		$out = $this->node->execute(new FlowNodeCall(
			[
				['json' => ['name' => 'bad']],
				['json' => ['name' => 'good']],
			],
			['mapping' => 'demo-mapping', 'onError' => 'continue'],
			$this->context()
		));

		$this->assertCount(2, $out);
		$this->assertSame('mapping', $out[0]['json'][FlowNodeSupport::ERROR_KEY]['kind']);
		$this->assertStringContainsString('unmappable', $out[0]['json'][FlowNodeSupport::ERROR_KEY]['message']);
		$this->assertSame('bad', $out[0]['json']['name']);
		$this->assertSame(['mapped' => 'good'], $out[1]['json']);

	}//end testContinuePolicyWritesErrorState()

	/**
	 * A failed item is logged with its step, mapping and position in the page.
	 *
	 * @return void
	 */
	public function testAFailedItemIsLoggedWithItsPosition(): void {
		$this->givenOwner();

		$this->mappingService->method('executeMapping')->willReturnCallback(
			static function ($mapping, array $input): array {
				if (($input['name'] ?? null) === 'bad') {
					throw new RuntimeException('unmappable');
				}

				return ['mapped' => $input['name']];
			}
		);

		$this->logger->expects($this->once())->method('error')->with(
			$this->stringContains('unmappable'),
			$this->callback(static fn (array $context): bool => $context['item'] === 1 && $context['mapping'] === 'demo-mapping')
		);

		$this->node->execute(new FlowNodeCall(
			[
				['json' => ['name' => 'good']],
				['json' => ['name' => 'bad']],
			],
			['mapping' => 'demo-mapping', 'onError' => 'continue'],
			$this->context()
		));

	}//end testAFailedItemIsLoggedWithItsPosition()

	/**
	 * Under the default `stop` policy a failed item raises.
	 *
	 * @return void
	 */
	public function testStopPolicyRaises(): void {
		$this->givenOwner();

		$this->mappingService->method('executeMapping')
			->willThrowException(new RuntimeException('unmappable'));

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/unmappable/');

		$this->node->execute(new FlowNodeCall(
			[['json' => ['name' => 'bad']]],
			['mapping' => 'demo-mapping'],
			$this->context()
		));

	}//end testStopPolicyRaises()

	/**
	 * An empty input list maps nothing and returns nothing.
	 *
	 * @return void
	 */
	public function testEmptyInputMapsNothing(): void {
		$this->mappingService->expects($this->never())->method('executeMapping');

		$this->assertSame([], $this->node->execute(new FlowNodeCall([], ['mapping' => 'demo-mapping'], $this->context())));

	}//end testEmptyInputMapsNothing()

	/**
	 * A templated mapping maps each item with the mapping its record names, looked up once per name.
	 *
	 * @return void
	 */
	public function testTemplatedMappingPicksTheMappingPerItem(): void {
		$this->givenOwner();
		$mappings = $this->givenBoardMappings();

		$looked = [];
		$this->mappingService->method('findMapping')->willReturnCallback(
			static function (string $reference) use ($mappings, &$looked): ?ObjectEntity {
				$looked[] = $reference;

				return ($mappings[$reference] ?? null);
			}
		);
		$this->mappingService->expects($this->exactly(3))->method('executeMapping')->willReturnCallback(
			static function ($mapping, array $input): array {
				return ['board' => $mapping->getUuid(), 'title' => $input['title']];
			}
		);

		$out = $this->node->execute(new FlowNodeCall(
			[
				['json' => ['channel' => 'werk-nl', 'title' => 'A']],
				['json' => ['channel' => 'linkedin', 'title' => 'B']],
				['json' => ['channel' => 'werk-nl', 'title' => 'C']],
			],
			['mapping' => 'jobboard-{{ json.channel }}'],
			$this->context()
		));

		$this->assertSame(['jobboard-werk-nl', 'jobboard-linkedin'], $looked);
		$this->assertSame(['board' => 'werk-nl-mapping', 'title' => 'A'], $out[0]['json']);
		$this->assertSame(['board' => 'linkedin-mapping', 'title' => 'B'], $out[1]['json']);
		$this->assertSame(['board' => 'werk-nl-mapping', 'title' => 'C'], $out[2]['json']);

	}//end testTemplatedMappingPicksTheMappingPerItem()

	/**
	 * Under `continue`, an item whose board has no mapping fails alone and names it.
	 *
	 * @return void
	 */
	public function testUnresolvedTemplatedMappingFailsOnlyItsItem(): void {
		$this->givenOwner();
		$mappings = $this->givenBoardMappings();
		$this->mappingService->method('findMapping')->willReturnCallback(
			static function (string $reference) use ($mappings): ?ObjectEntity {
				return ($mappings[$reference] ?? null);
			}
		);
		$this->mappingService->expects($this->once())->method('executeMapping')->willReturn(['mapped' => true]);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['channel' => 'indeed']], ['json' => ['channel' => 'linkedin']]],
			['mapping' => 'jobboard-{{ json.channel }}', 'onError' => 'continue'],
			$this->context()
		));

		$failed = $out[0]['json'][FlowNodeSupport::ERROR_KEY];
		$this->assertSame('jobboard-indeed', $failed['mapping']);
		$this->assertSame('No mapping configured: "jobboard-indeed". This item is not mapped.', $failed['message']);
		$this->assertSame(['mapped' => true], $out[1]['json']);

	}//end testUnresolvedTemplatedMappingFailsOnlyItsItem()

	/**
	 * Under `stop`, an unresolved per-item mapping raises with its name.
	 *
	 * @return void
	 */
	public function testUnresolvedTemplatedMappingRaisesUnderStop(): void {
		$this->givenOwner();
		$this->mappingService->method('findMapping')->willReturn(null);
		$this->mappingService->expects($this->never())->method('executeMapping');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('No mapping configured: "jobboard-indeed"');

		$this->node->execute(new FlowNodeCall(
			[['json' => ['channel' => 'indeed']]],
			['mapping' => 'jobboard-{{ json.channel }}', 'onError' => 'stop'],
			$this->context()
		));

	}//end testUnresolvedTemplatedMappingRaisesUnderStop()

	/**
	 * A plain mapping reference is passed through by name and never looked up first.
	 *
	 * @return void
	 */
	public function testPlainMappingReferenceIsPassedByName(): void {
		$this->givenOwner();
		$this->mappingService->expects($this->never())->method('findMapping');
		$this->mappingService->expects($this->once())->method('executeMapping')
			->with('demo-mapping', ['a' => 1])
			->willReturn(['b' => 1]);

		$out = $this->node->execute(new FlowNodeCall([['json' => ['a' => 1]]], ['mapping' => 'demo-mapping'], $this->context()));

		$this->assertSame(['b' => 1], $out[0]['json']);

	}//end testPlainMappingReferenceIsPassedByName()

	/**
	 * Two job board mappings keyed by their reference.
	 *
	 * @return array<string, ObjectEntity> The mappings.
	 */
	private function givenBoardMappings(): array {
		$mappings = [];
		foreach (['werk-nl', 'linkedin'] as $board) {
			$mapping = new ObjectEntity();
			$mapping->setUuid($board . '-mapping');
			$mappings['jobboard-' . $board] = $mapping;
		}

		return $mappings;
	}//end givenBoardMappings()

	/**
	 * A run context naming an owner and a step.
	 *
	 * @return array<string, mixed> The context.
	 */
	private function context(): array {
		return ['triggeredBy' => 'alice', 'stepId' => 'step-map'];
	}//end context()

	/**
	 * Make the user manager resolve the run owner.
	 *
	 * @return IUser The owner double.
	 */
	private function givenOwner(): IUser {
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$this->userManager->method('get')->willReturn($owner);

		return $owner;
	}//end givenOwner()
}//end class
