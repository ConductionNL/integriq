<?php

/**
 * The digital post setup check names itself and survives a missing OpenRegister.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\SetupCheck
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\SetupCheck;

use OCA\Integriq\Service\DigitalPost\DigitalPostAccountInterface;
use OCA\Integriq\SetupCheck\DigitalPostAccountCheck;
use OCP\IL10N;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Covers the metadata and the unavailable paths of DigitalPostAccountCheck.
 */
#[CoversClass(DigitalPostAccountCheck::class)]
final class DigitalPostAccountCheckTest extends TestCase {

	/**
	 * A translator that formats its parameters in.
	 *
	 * @return IL10N
	 */
	private function l10n(): IL10N {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return $l;
	}//end l10n()

	/**
	 * The check is a system check with a translated name.
	 *
	 * @return void
	 */
	public function testCategoryAndName(): void {
		$check = new DigitalPostAccountCheck($this->createMock(ContainerInterface::class), $this->l10n());

		$this->assertSame('system', $check->getCategory());
		$this->assertSame('Integriq: digital post account', $check->getName());
	}//end testCategoryAndName()

	/**
	 * Without the account service the check passes and says why.
	 *
	 * @return void
	 */
	public function testMissingAccountServicePasses(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no OpenRegister'));

		$result = (new DigitalPostAccountCheck($container, $this->l10n()))->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertSame('Digital post needs OpenRegister, which is not available.', $result->getDescription());
	}//end testMissingAccountServicePasses()

	/**
	 * An unconfigured account with an unreachable object service reads as "no source".
	 *
	 * @return void
	 */
	public function testUnreachableObjectServiceMeansNoSource(): void {
		$account = $this->createMock(DigitalPostAccountInterface::class);
		$account->method('describe')->willReturn(
			['configured' => false, 'userId' => '', 'state' => 'unset', 'displayName' => '', 'message' => 'No account.']
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => $id === DigitalPostAccountInterface::class ? $account : throw new RuntimeException('no ' . $id)
		);

		$result = (new DigitalPostAccountCheck($container, $this->l10n()))->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertSame('No digital post source is configured.', $result->getDescription());
	}//end testUnreachableObjectServiceMeansNoSource()
}//end class
