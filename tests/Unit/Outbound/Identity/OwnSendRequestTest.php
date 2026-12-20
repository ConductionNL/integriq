<?php

/**
 * OwnSendRequest: the asking app and the inReplyTo option.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Outbound\Identity\OwnSendRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An own sender's decision request.
 */
#[CoversClass(OwnSendRequest::class)]
final class OwnSendRequestTest extends TestCase {

	/**
	 * A fresh request asks as integriq, with no recipients, options or reply.
	 *
	 * @return void
	 */
	public function testAFreshRequestAsksAsIntegriq(): void {
		$request = new OwnSendRequest(channel: 'email', category: 'newsletter');

		$this->assertSame('email', $request->channel);
		$this->assertSame('newsletter', $request->category);
		$this->assertSame('integriq', $request->sourceApp);
		$this->assertSame([], $request->recipients);
		$this->assertSame([], $request->options);
		$this->assertNull($request->inReplyTo());
	}//end testAFreshRequestAsksAsIntegriq()

	/**
	 * Options naming another app make that app the asker and are kept whole.
	 *
	 * @return void
	 */
	public function testOptionsNamingAnotherAppMakeItTheAsker(): void {
		$request = new OwnSendRequest(channel: 'sms', category: 'reminder');
		$options = ['sourceApp' => 'pipelinq', 'correlationId' => 'c-1', 'inReplyTo' => 'msg-7'];
		$request->withOptions(options: $options);

		$this->assertSame('pipelinq', $request->sourceApp);
		$this->assertSame($options, $request->options);
		$this->assertSame('msg-7', $request->inReplyTo());
	}//end testOptionsNamingAnotherAppMakeItTheAsker()

	/**
	 * Options without a sourceApp put the asker back to integriq.
	 *
	 * @return void
	 */
	public function testOptionsWithoutASourceAppAskAsIntegriq(): void {
		$request = new OwnSendRequest(channel: 'email', category: 'notice');
		$request->withOptions(options: ['sourceApp' => 'dossiq']);
		$request->withOptions(options: ['correlationId' => 'c-2']);

		$this->assertSame('integriq', $request->sourceApp);
		$this->assertSame(['correlationId' => 'c-2'], $request->options);
	}//end testOptionsWithoutASourceAppAskAsIntegriq()

	/**
	 * An empty inReplyTo is no reply; a numeric one comes back as a string.
	 *
	 * @return void
	 */
	public function testAnEmptyInReplyToIsNoReplyAndANumberBecomesAString(): void {
		$request = new OwnSendRequest(channel: 'email', category: 'notice');
		$request->withOptions(options: ['inReplyTo' => '']);
		$this->assertNull($request->inReplyTo());

		$request->withOptions(options: ['inReplyTo' => 42]);
		$this->assertSame('42', $request->inReplyTo());
	}//end testAnEmptyInReplyToIsNoReplyAndANumberBecomesAString()
}//end class
