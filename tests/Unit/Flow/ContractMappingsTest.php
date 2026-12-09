<?php

/**
 * ContractMappings when the mapping lookup throws.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ContractMappings;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Service\MappingServiceInterface;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A failing lookup is logged and then refused as a missing mapping.
 */
#[CoversClass(ContractMappings::class)]
final class ContractMappingsTest extends TestCase {

	/**
	 * The lookup error is logged with the step and mapping, and the step is refused.
	 *
	 * @return void
	 */
	public function testAFailingLookupIsLoggedAndRefused(): void {
		$mappings = $this->createMock(MappingServiceInterface::class);
		$mappings->method('findMapping')->willThrowException(new RuntimeException('db gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'[openconnector.contract] The mapping lookup failed.',
			['step' => 'step-1', 'mapping' => 'm-1', 'exception' => 'db gone']
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('The mapping "m-1" of step "step-1" could not be found.');

		(new ContractMappings(mappingService: $mappings, l10n: $l10n, logger: $logger))
			->resolve(config: ['hashMapping' => ' m-1 '], key: 'hashMapping', stepId: 'step-1');
	}//end testAFailingLookupIsLoggedAndRefused()
}//end class
