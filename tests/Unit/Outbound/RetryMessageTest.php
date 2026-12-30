<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\RetryMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Outbound\RetryMessage::class)]
final class RetryMessageTest extends TestCase {

	public function testAnOptOutContextThatIsNoArrayIsAskedAsService(): void {
		$message = new RetryMessage(uuid: 'u-1', record: ['context' => ['optOut' => 'broken']]);

		$this->assertSame('service', $message->optOutCategory());
		$this->assertSame(['caseRef' => '', 'sourceApp' => 'integriq', 'correlationId' => 'u-1'], $message->optOutOptions());
	}

	public function testTheFirstDecisionIsReused(): void {
		$message = new RetryMessage(
			uuid: 'u-2',
			record: ['sourceApp' => 'pipelinq', 'correlationId' => 'c', 'context' => ['optOut' => ['category' => 'marketing', 'caseRef' => 'Z1']]]
		);

		$this->assertSame('marketing', $message->optOutCategory());
		$this->assertSame(['caseRef' => 'Z1', 'sourceApp' => 'pipelinq', 'correlationId' => 'c'], $message->optOutOptions());
	}
}
