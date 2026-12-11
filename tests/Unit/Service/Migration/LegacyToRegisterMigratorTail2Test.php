<?php

/**
 * LegacyToRegisterMigrator: the ADR-007 plaintext-credentials precondition.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Migration;

use LogicException;
use OCA\Integriq\Service\Migration\LegacyToRegisterMigrator;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IDBConnection;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Once an EncryptionService exists, the verbatim credential copy is refused.
 */
#[CoversClass(LegacyToRegisterMigrator::class)]
class LegacyToRegisterMigratorTail2Test extends TestCase {

	/**
	 * Declaring the EncryptionService (in a process of its own, since a class
	 * cannot be unloaded) makes the precondition throw, naming the spec to revise.
	 *
	 * @return void
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testAnEncryptionServiceRefusesTheVerbatimCopy(): void {
		eval('namespace OCA\\Integriq\\Service; class EncryptionService {}');

		$migrator = new LegacyToRegisterMigrator(
			db: $this->createMock(IDBConnection::class),
			appConfig: $this->createMock(IAppConfig::class),
			logger: $this->createMock(LoggerInterface::class),
			secureRandom: $this->createMock(ISecureRandom::class)
		);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('EncryptionService class has been introduced');
		(new ReflectionMethod($migrator, 'assertPlaintextCredentialsState'))->invoke($migrator);
	}//end testAnEncryptionServiceRefusesTheVerbatimCopy()
}//end class
