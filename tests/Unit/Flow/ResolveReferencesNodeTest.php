<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Flow\ResolveReferencesNode;
use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use UnexpectedValueException;

/**
 * `openconnector.resolve-references` rewrites embedded origin ids through the
 * legacy walk, on the object at `position`, item by item (#1968).
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
 */
class ResolveReferencesNodeTest extends TestCase {

	/**
	 * The legacy service double.
	 *
	 * @var SynchronizationServiceInterface&MockObject
	 */
	private $service;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * The node under test.
	 *
	 * @var ResolveReferencesNode
	 */
	private ResolveReferencesNode $node;

	/**
	 * Build the node over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->service = $this->createMock(SynchronizationServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				return ($parameters === [] || is_array($parameters) === false) ? $text : vsprintf($text, $parameters);
			}
		);

		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('admin');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturn($owner);

		$this->node = new ResolveReferencesNode(
			syncService: $this->service,
			flowOwner: new FlowOwner(userManager: $userManager, userSession: $this->createMock(IUserSession::class), l10n: $l10n),
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->logger
		);
	}//end setUp()

	/**
	 * Run the node.
	 *
	 * @param array $items  The items.
	 * @param array $config The step config.
	 *
	 * @return array The output.
	 */
	private function resolve(array $items, array $config): array {
		return $this->node->execute(new FlowNodeCall($items, $config, ['triggeredBy' => 'admin', 'stepId' => 'references']));
	}//end run()

	public function testTheObjectAtThePositionIsRewrittenThroughTheLegacyWalk(): void {
		$seen = [];
		$this->service->method('replaceRelatedOriginIds')->willReturnCallback(
			static function (array $object, array $config, bool $replaceIdWithTargetId) use (&$seen): array {
				$seen[] = [$object, $config, $replaceIdWithTargetId];
				$object['parent'] = 'target-of-' . $object['parent'];

				return $object;
			}
		);

		$out = $this->resolve(
			[
				['json' => ['target' => ['parent' => 'p-1'], 'contract' => ['outcome' => 'create']], 'binary' => ['f' => 'x']],
				['json' => ['contract' => ['outcome' => 'skip']]],
			],
			['position' => 'target', 'references' => ['parent' => 'true'], 'replaceId' => true]
		);

		$this->assertSame([[['parent' => 'p-1'], ['parent' => 'true'], true]], $seen);
		$this->assertSame('target-of-p-1', $out[0]['json']['target']['parent']);
		$this->assertSame(['outcome' => 'create'], $out[0]['json']['contract']);
		$this->assertSame(['f' => 'x'], $out[0]['binary']);

		// An item with no object at the position passes unchanged.
		$this->assertSame(['contract' => ['outcome' => 'skip']], $out[1]['json']);
		$this->assertCount(2, $out);
	}//end testTheObjectAtThePositionIsRewrittenThroughTheLegacyWalk()

	public function testAFailedLookupStopsByDefaultAndIsCarriedUnderContinue(): void {
		$this->service->method('replaceRelatedOriginIds')->willThrowException(new RuntimeException('contract store down'));
		$items = [['json' => ['target' => ['parent' => 'p-1']]]];
		$this->logger->expects($this->atLeastOnce())->method('error')->with(
			$this->stringContains('contract store down'),
			$this->callback(static fn (array $context): bool => $context['step'] === 'references' && $context['item'] === 0)
		);

		$out = $this->resolve($items, ['position' => 'target', 'references' => ['parent' => 'true'], 'onError' => 'continue']);
		$this->assertSame('references', $out[0]['json'][FlowNodeSupport::ERROR_KEY]['kind']);
		$this->assertSame('The references could not be resolved: contract store down', $out[0]['json'][FlowNodeSupport::ERROR_KEY]['message']);
		$this->assertSame('references', $out[0]['json'][FlowNodeSupport::ERROR_KEY]['step']);
		$this->assertSame(['parent' => 'p-1'], $out[0]['json']['target']);

		$this->expectException(FlowNodeException::class);
		$this->resolve($items, ['position' => 'target', 'references' => ['parent' => 'true']]);
	}//end testAFailedLookupStopsByDefaultAndIsCarriedUnderContinue()

	public function testNoItemsAnswersNothingBeforeTheConfigIsRead(): void {
		$this->service->expects($this->never())->method('replaceRelatedOriginIds');

		// An empty page short-circuits: not even a config that would be refused is looked at.
		$this->assertSame([], $this->resolve([], ['position' => 'target']));
	}//end testNoItemsAnswersNothingBeforeTheConfigIsRead()

	public function testTheConfigIsChecked(): void {
		$this->assertSame(FlowNodeIds::RESOLVE_REFERENCES, $this->node->getId());
		$this->assertSame(['position', 'references', 'replaceId', 'onError'], $this->node->configKeys());

		$this->node->validateConfig(['position' => 'target', 'references' => ['a' => 'true'], 'replaceId' => false]);

		foreach ([
			['references' => ['a' => 'true']],
			['position' => 'target'],
			['position' => 'target', 'references' => ['true']],
			['position' => 'target', 'references' => ['a' => 'true'], 'replaceId' => 'yes'],
		] as $config) {
			try {
				$this->node->validateConfig($config);
				$this->fail('Accepted ' . json_encode($config));
			} catch (UnexpectedValueException $refused) {
				$this->assertNotSame('', $refused->getMessage());
			}
		}
	}//end testTheConfigIsChecked()
}//end class
