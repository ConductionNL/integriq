<?php

/**
 * Tail coverage tests for ApprovalRequestNode.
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

use OCA\Integriq\Flow\ApprovalRequestNode;
use OCA\Integriq\Service\ApprovalService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowNodeResumeState;
use OCA\OpenRegister\Service\Flow\FlowResumeState;
use OCA\OpenRegister\Service\Flow\FlowSuspension;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * Covers the ttlSeconds guard and the heartbeat floor.
 */
#[CoversClass(\OCA\Integriq\Flow\ApprovalRequestNode::class)]
class ApprovalRequestNodeTail2Test extends TestCase {

	private $approvalService;

	private ApprovalRequestNode $node;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->approvalService = $this->createMock(ApprovalService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => (is_array($parameters) === true && $parameters !== []) ? vsprintf($text, $parameters) : $text
		);

		$this->node = new ApprovalRequestNode(
			approvalService: $this->approvalService,
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * A ttlSeconds that is not a positive number is refused.
	 *
	 * @return void
	 */
	public function testValidateConfigRejectsNonPositiveTtl(): void {
		foreach (['soon', 0, -5] as $ttl) {
			try {
				$this->node->validateConfig(['question' => 'Publish?', 'approverGroup' => 'stewards', 'ttlSeconds' => $ttl]);
				$this->fail('Expected an UnexpectedValueException for ' . var_export($ttl, true));
			} catch (UnexpectedValueException $e) {
				$this->assertSame('The "ttlSeconds" field must be a positive number of seconds when set.', $e->getMessage());
			}
		}

		$this->node->validateConfig(['question' => 'Publish?', 'approverGroup' => 'stewards', 'ttlSeconds' => 60]);
		$this->addToAssertionCount(1);
	}//end testValidateConfigRejectsNonPositiveTtl()

	/**
	 * A heartbeat shorter than the floor is raised to five minutes.
	 *
	 * @return void
	 */
	public function testHeartbeatBelowTheFloorIsRaised(): void {
		$config = ['question' => 'Publish?', 'approverGroup' => 'stewards', 'heartbeatMinutes' => 1];
		$record = new ObjectEntity();
		$record->setUuid('req-1');
		$record->setObject(['status' => 'pending', 'expiresAt' => '2999-01-01T00:00:00+00:00']);
		$this->approvalService->method('suspendForEngineRun')->willReturn($record);

		$state = new FlowResumeState();
		$context = [
			'x-openregister-attribution-run' => 'run-uuid-1',
			'triggeredBy' => 'alice',
			FlowNodeResumeState::CONTEXT_KEY => $state->forNode(nodeId: 'approve-1'),
		];

		$before = time();
		try {
			$this->node->execute(new FlowNodeCall(items: [['json' => []]], config: $config, context: $context));
			$this->fail('Expected a FlowSuspension');
		} catch (FlowSuspension $suspension) {
			$wait = $suspension->getResumeAt()->getTimestamp() - $before;
			$this->assertGreaterThanOrEqual(299, $wait);
			$this->assertLessThanOrEqual(305, $wait);
		}
	}//end testHeartbeatBelowTheFloorIsRaised()
}//end class
