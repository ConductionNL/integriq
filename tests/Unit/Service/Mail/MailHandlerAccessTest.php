<?php

/**
 * Tests for MailHandlerAccess: a mailbox's handler group reads that mailbox's mail.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Mail
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Mail;

use OCA\Integriq\Service\Mail\MailHandlerAccess;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
 */
class MailHandlerAccessTest extends TestCase {

	/**
	 * The lockdown block as the register import writes it.
	 *
	 * @var array<string, array<int, mixed>>
	 */
	private const LOCKED = ['create' => [], 'read' => [], 'update' => [], 'delete' => []];

	/**
	 * Each source with a handler group gets one read rule matched on its uuid; writes stay closed.
	 *
	 * @return void
	 */
	public function testHandlerGroupReadsOnlyItsOwnMailbox(): void {
		$block = MailHandlerAccess::authorizationFor(
			current: self::LOCKED,
			sources: [
				['uuid' => 'src-b', 'configuration' => ['handlerGroup' => 'post-burgerzaken']],
				['uuid' => 'src-a', 'configuration' => ['handlerGroup' => ' post-vergunningen ']],
			]
		);

		$this->assertSame(
			[
				['group' => 'post-burgerzaken', 'match' => ['sourceId' => 'src-b']],
				['group' => 'post-vergunningen', 'match' => ['sourceId' => 'src-a']],
			],
			$block['read']
		);
		$this->assertSame([], $block['create']);
		$this->assertSame([], $block['update']);
		$this->assertSame([], $block['delete']);
	}//end testHandlerGroupReadsOnlyItsOwnMailbox()

	/**
	 * A mailbox without a usable handler group adds no rule; reserved groups never open a mailbox.
	 *
	 * @return void
	 */
	public function testNoGroupOrReservedGroupAddsNoRule(): void {
		$block = MailHandlerAccess::authorizationFor(
			current: self::LOCKED,
			sources: [
				['uuid' => 'src-1', 'configuration' => []],
				['uuid' => 'src-2', 'configuration' => ['handlerGroup' => '']],
				['uuid' => 'src-3', 'configuration' => ['handlerGroup' => 'authenticated']],
				['uuid' => 'src-4', 'configuration' => ['handlerGroup' => 'public']],
				['uuid' => '', 'configuration' => ['handlerGroup' => 'x']],
				['uuid' => 'src-5', 'configuration' => ['handlerGroup' => ['not', 'a', 'string']]],
			]
		);

		$this->assertSame(self::LOCKED, $block);
	}//end testNoGroupOrReservedGroupAddsNoRule()

	/**
	 * Keys other than the four verbs are kept, and a rewritten block is stable.
	 *
	 * @return void
	 */
	public function testOtherKeysAreKeptAndTheResultIsStable(): void {
		$current = self::LOCKED + ['publish' => ['admin']];
		$sources = [['uuid' => 'src-a', 'configuration' => ['handlerGroup' => 'g']]];

		$once = MailHandlerAccess::authorizationFor(current: $current, sources: $sources);
		$twice = MailHandlerAccess::authorizationFor(current: $once, sources: $sources);

		$this->assertSame(['admin'], $once['publish']);
		$this->assertSame($once, $twice);
	}//end testOtherKeysAreKeptAndTheResultIsStable()

	/**
	 * Only a source of type mailbox triggers a rewrite.
	 *
	 * @return void
	 */
	public function testIsMailboxSource(): void {
		$this->assertTrue(MailHandlerAccess::isMailboxSource(object: ['type' => 'mailbox']));
		$this->assertFalse(MailHandlerAccess::isMailboxSource(object: ['type' => 'api']));
		$this->assertFalse(MailHandlerAccess::isMailboxSource(object: []));
	}//end testIsMailboxSource()
}//end class
