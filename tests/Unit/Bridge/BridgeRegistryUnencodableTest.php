<?php

/**
 * BridgeRegistry when the bridge list cannot be encoded.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Bridge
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

namespace OCA\Integriq\Tests\Unit\Bridge;

use OCA\Integriq\Bridge\BridgeRegistry;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A bridge list that cannot be encoded is never written over the stored one.
 */
#[CoversClass(BridgeRegistry::class)]
final class BridgeRegistryUnencodableTest extends TestCase {

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	public function testAnUnencodableBridgeListIsRefusedAndNothingIsWritten(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('{"old":{"id":"old","state":"active"}}');
		$appConfig->expects($this->never())->method('setValueString');
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn('a-bridge-token');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('info');
		FunctionShadow::override('json_encode', static fn (): bool => false);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Bridge registry could not be encoded: ');

		(new BridgeRegistry($appConfig, $random, $logger))->register('new-bridge');
	}//end testAnUnencodableBridgeListIsRefusedAndNothingIsWritten()
}//end class
