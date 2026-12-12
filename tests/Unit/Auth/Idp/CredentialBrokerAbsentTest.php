<?php

/**
 * The three credential-broker seams when OpenRegister's broker class is not loaded.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Adapters\Digikoppeling\PkiOverheidCredentialResolver;
use OCA\Integriq\Auth\Idp\IdpConsumerSecretResolver;
use OCA\Integriq\Auth\Idp\IdpSecretSeam;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Without the broker class no seam asks the container for it.
 */
#[CoversClass(IdpConsumerSecretResolver::class)]
#[CoversClass(IdpSecretSeam::class)]
#[CoversClass(PkiOverheidCredentialResolver::class)]
final class CredentialBrokerAbsentTest extends TestCase {

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A container that must never be asked for anything.
	 *
	 * @return ContainerInterface
	 */
	private function untouchedContainer(): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		return $container;
	}//end untouchedContainer()

	public function testEverySeamResolvesNoBrokerWithoutTheBrokerClass(): void {
		$asked = 0;
		FunctionShadow::override('class_exists', static function (array $args, callable $real) use (&$asked): bool {
			if (ltrim((string)$args[0], '\\') === 'OCA\\OpenRegister\\Service\\Credential\\CredentialBrokerService') {
				$asked++;
				return false;
			}

			return $real(...$args);
		});
		$logger = $this->createMock(LoggerInterface::class);
		$seams = [
			new IdpConsumerSecretResolver($this->untouchedContainer(), $logger),
			new IdpSecretSeam($this->createMock(IAppManager::class), $this->untouchedContainer(), $logger),
			new PkiOverheidCredentialResolver($this->untouchedContainer()),
		];

		foreach ($seams as $seam) {
			$this->assertNull((new ReflectionMethod($seam, 'resolveBroker'))->invoke($seam), $seam::class);
		}

		$this->assertSame(3, $asked);
	}//end testEverySeamResolvesNoBrokerWithoutTheBrokerClass()
}//end class
