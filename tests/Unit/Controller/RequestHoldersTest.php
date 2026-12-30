<?php

/**
 * Unit tests for the small request holders the promotion, approval, trace and
 * digital-post controllers pass between their steps.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/environments-and-promotion/spec.md#requirement-promotion-requires-explicit-confirmation-and-the-same-action-matrix-authorization-as-exportimport-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\ApprovalDecision;
use OCA\Integriq\Controller\DigitalPostAccountChange;
use OCA\Integriq\Controller\PromotionRequest;
use OCA\Integriq\Controller\TracePageWindow;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * Tests the request holders keep what a controller step writes into them.
 */
class RequestHoldersTest extends TestCase
{
	/**
	 * A promotion request names its configuration and target and starts with no bindings.
	 *
	 * @return void
	 */
	public function testPromotionRequestKeepsItsTargetAndStartsWithoutBindings(): void
	{
		$request = new PromotionRequest(configurationId: 'cfg-1', targetEnvironmentSlug: 'acceptance');

		self::assertSame('cfg-1', $request->configurationId);
		self::assertSame('acceptance', $request->targetEnvironmentSlug);
		self::assertSame([], $request->credentialBindings);
	}//end testPromotionRequestKeepsItsTargetAndStartsWithoutBindings()

	/**
	 * Bindings written to a request are kept, and a second request does not share them.
	 *
	 * @return void
	 */
	public function testPromotionRequestKeepsItsOwnBindings(): void
	{
		$request = new PromotionRequest(configurationId: 'cfg-1', targetEnvironmentSlug: 'production');
		$request->credentialBindings = [['source' => 'a', 'target' => 'b']];
		$other = new PromotionRequest(configurationId: 'cfg-2', targetEnvironmentSlug: 'production');

		self::assertSame([['source' => 'a', 'target' => 'b']], $request->credentialBindings);
		self::assertSame([], $other->credentialBindings);
	}//end testPromotionRequestKeepsItsOwnBindings()

	/**
	 * An approval decision carries the deciding user and the request decided on.
	 *
	 * @return void
	 */
	public function testApprovalDecisionCarriesUserAndRequest(): void
	{
		$user    = $this->createMock(IUser::class);
		$request = new ObjectEntity();
		$request->setUuid('req-1');

		$decision = new ApprovalDecision(user: $user, approvalRequest: $request);

		self::assertSame($user, $decision->user);
		self::assertSame($request, $decision->approvalRequest);
		self::assertSame('req-1', $decision->approvalRequest->getUuid());
	}//end testApprovalDecisionCarriesUserAndRequest()

	/**
	 * A trace page window keeps an explicit limit and offset, and an absent one as null.
	 *
	 * @return void
	 */
	public function testTracePageWindowKeepsLimitAndOffsetOrNull(): void
	{
		$window = new TracePageWindow(limit: 25, offset: 50);
		$open   = new TracePageWindow(limit: null, offset: null);

		self::assertSame(25, $window->limit);
		self::assertSame(50, $window->offset);
		self::assertNull($open->limit);
		self::assertNull($open->offset);
	}//end testTracePageWindowKeepsLimitAndOffsetOrNull()

	/**
	 * A digital post account change starts without warnings and keeps the warnings written to it.
	 *
	 * @return void
	 */
	public function testDigitalPostAccountChangeCollectsWarnings(): void
	{
		$consumer = new ObjectEntity();
		$change   = new DigitalPostAccountChange(userId: 'alice', consumer: $consumer);

		self::assertSame([], $change->warnings);
		$change->warnings[] = 'no mailbox';

		self::assertSame('alice', $change->userId);
		self::assertSame($consumer, $change->consumer);
		self::assertSame(['no mailbox'], $change->warnings);
	}//end testDigitalPostAccountChangeCollectsWarnings()

	/**
	 * A digital post account change may have no consumer yet.
	 *
	 * @return void
	 */
	public function testDigitalPostAccountChangeAllowsNoConsumer(): void
	{
		$change = new DigitalPostAccountChange(userId: 'bob', consumer: null);

		self::assertNull($change->consumer);
		self::assertSame('bob', $change->userId);
	}//end testDigitalPostAccountChangeAllowsNoConsumer()
}//end class
