<?php

/**
 * Unit tests for TeamsReply.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Intake\\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/intake-channels/spec.md#requirement-a-teams-message-arrives-as-an-intake-channel-req-ic-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Intake\Adapter;

use OCA\Integriq\Intake\Adapter\TeamsReply;
use OCA\Integriq\Intake\InboundMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A reply in progress keeps the message and text it was built with and starts
 * without a destination, which the adapter fills in once it has checked it.
 */
#[CoversClass(TeamsReply::class)]
class TeamsReplyTest extends TestCase {

	/**
	 * The message and the text come back as given.
	 *
	 * @return void
	 */
	public function testItKeepsTheMessageAndTheReplyText(): void {
		$message = new InboundMessage(channelId: 'teams', externalId: 'm-1', correspondent: ['id' => 'u-1'], text: 'hello');

		$reply = new TeamsReply(message: $message, text: 'thanks');

		$this->assertSame(expected: $message, actual: $reply->message);
		$this->assertSame(expected: 'thanks', actual: $reply->text);
	}//end testItKeepsTheMessageAndTheReplyText()

	/**
	 * Until the adapter checks the destination, no address, token or conversation is set.
	 *
	 * @return void
	 */
	public function testTheDestinationStartsEmptyAndCanBeFilledIn(): void {
		$reply = new TeamsReply(
			message: new InboundMessage(channelId: 'teams', externalId: 'm-1', correspondent: [], text: ''),
			text: 'x'
		);

		$this->assertSame(expected: '', actual: $reply->serviceUrl);
		$this->assertSame(expected: '', actual: $reply->token);
		$this->assertSame(expected: '', actual: $reply->conversationId);
		$this->assertSame(expected: [], actual: $reply->configuration);

		$reply->serviceUrl = 'https://smba.trafficmanager.net/emea/';
		$reply->token = 't';
		$this->assertSame(expected: 'https://smba.trafficmanager.net/emea/', actual: $reply->serviceUrl);
		$this->assertSame(expected: 't', actual: $reply->token);
	}//end testTheDestinationStartsEmptyAndCanBeFilledIn()
}//end class
