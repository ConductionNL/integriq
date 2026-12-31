<?php

/**
 * OutboundSendGate::compose(): the body that leaves, with the decision's unsubscribe material.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\Identity\MessageComposer;
use OCA\Integriq\Outbound\Identity\OptOutRegistry;
use OCA\Integriq\Outbound\MessageRecorder;
use OCA\Integriq\Outbound\OutboundSendGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The gate composes without quoting and passes the decision, channel and case to the composer.
 */
#[CoversClass(OutboundSendGate::class)]
final class OutboundSendGateComposeTest extends TestCase {

	/**
	 * The composer is asked once, without quoting or history, and only body, link and headers come back.
	 *
	 * @return void
	 */
	public function testComposeAsksTheComposerAndReturnsBodyLinkAndHeaders(): void {
		$decision = ['decision' => 'allow', 'token' => 't-1'];
		$composer = $this->createMock(MessageComposer::class);
		$composer->expects($this->once())
			->method('compose')
			->with(
				['quotingLevel' => 'none'],
				'Hello',
				[],
				['decision' => $decision, 'channel' => 'email', 'caseRef' => 'case-9']
			)
			->willReturn([
				'body' => 'Hello + unsubscribe',
				'unsubscribeLink' => 'https://example.com/u/t-1',
				'headers' => ['List-Unsubscribe' => '<https://example.com/u/t-1>'],
				'extra' => 'not passed on',
			]);

		$gate = new OutboundSendGate(
			optOuts: $this->createMock(OptOutRegistry::class),
			composer: $composer,
			recorder: $this->createMock(MessageRecorder::class),
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame(
			[
				'body' => 'Hello + unsubscribe',
				'unsubscribeLink' => 'https://example.com/u/t-1',
				'headers' => ['List-Unsubscribe' => '<https://example.com/u/t-1>'],
			],
			$gate->compose(body: 'Hello', decision: $decision, channel: 'email', caseRef: 'case-9')
		);
	}//end testComposeAsksTheComposerAndReturnsBodyLinkAndHeaders()

	/**
	 * Without a case, an empty case reference is passed.
	 *
	 * @return void
	 */
	public function testWithoutACaseAnEmptyReferenceIsPassed(): void {
		$composer = $this->createMock(MessageComposer::class);
		$composer->expects($this->once())
			->method('compose')
			->with($this->anything(), 'Hi', [], ['decision' => [], 'channel' => 'sms', 'caseRef' => ''])
			->willReturn(['body' => 'Hi', 'unsubscribeLink' => null, 'headers' => []]);

		$gate = new OutboundSendGate(
			optOuts: $this->createMock(OptOutRegistry::class),
			composer: $composer,
			recorder: $this->createMock(MessageRecorder::class),
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame(
			['body' => 'Hi', 'unsubscribeLink' => null, 'headers' => []],
			$gate->compose(body: 'Hi', decision: [], channel: 'sms')
		);
	}//end testWithoutACaseAnEmptyReferenceIsPassed()
}//end class
