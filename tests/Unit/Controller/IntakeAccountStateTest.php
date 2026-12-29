<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit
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

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\IntakeAccountState;
use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The admin section's one-line state of an intake account, and its field error.
 */
#[CoversClass(\OCA\Integriq\Controller\IntakeAccountState::class)]
class IntakeAccountStateTest extends TestCase {

	/**
	 * The state over a connection that resolves or refuses the account.
	 *
	 * @param string|null $refusal The refusal reason, or null to resolve.
	 *
	 * @return IntakeAccountState
	 */
	private function state(?string $refusal): IntakeAccountState {
		$connection = $this->createMock(PortalConnectionInterface::class);
		if ($refusal === null) {
			$user = $this->createMock(IUser::class);
			$user->method('getDisplayName')->willReturn('Intake Bot');
			$connection->method('resolveAccount')->with('bot')->willReturn($user);
		} else {
			$connection->method('resolveAccount')->willThrowException(new DsoConnectionUnavailableException($refusal, 'refused'));
		}

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		return new IntakeAccountState(connection: $connection, l: $l10n);
	}//end state()

	/**
	 * No account, a resolved one, a disabled one and an unknown one each describe themselves.
	 *
	 * @return void
	 */
	public function testDescribe(): void {
		$this->assertSame(['state' => 'none', 'displayName' => ''], $this->state(null)->describe(''));
		$this->assertSame(['state' => 'ok', 'displayName' => 'Intake Bot'], $this->state(null)->describe('bot'));
		$this->assertSame(
			['state' => 'disabled', 'displayName' => 'bot'],
			$this->state(DsoConnectionUnavailableException::ACCOUNT_DISABLED)->describe('bot')
		);
		$this->assertSame(
			['state' => 'unknown', 'displayName' => 'bot'],
			$this->state(DsoConnectionUnavailableException::ACCOUNT_UNKNOWN)->describe('bot')
		);
	}//end testDescribe()

	/**
	 * The field error names a disabled or missing account, and is null for a usable one.
	 *
	 * @return void
	 */
	public function testUnresolvable(): void {
		$this->assertNull($this->state(null)->unresolvable('bot'));
		$this->assertSame('Account bot is disabled.', $this->state(DsoConnectionUnavailableException::ACCOUNT_DISABLED)->unresolvable('bot'));
		$this->assertSame('Account bot does not exist.', $this->state(DsoConnectionUnavailableException::ACCOUNT_UNKNOWN)->unresolvable('bot'));
	}//end testUnresolvable()
}//end class
