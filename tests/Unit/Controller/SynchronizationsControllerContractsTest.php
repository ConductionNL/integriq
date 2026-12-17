<?php

/**
 * Wire-contract tests for SynchronizationsController::contracts().
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/synchronization-engine/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SynchronizationsController;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\SynchronizationContractKeys;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * `GET /api/synchronizations/contracts/{id}` lists one synchronization's contracts.
 *
 * A synchronization is an OpenRegister object, so the id in the route is a
 * UUID. The filter handed to OpenRegister is asserted, not just the status: an
 * empty 200 is also what a filter on the wrong value returns.
 *
 * @spec openspec/specs/synchronization-engine/spec.md
 */
class SynchronizationsControllerContractsTest extends TestCase {

	private const UUID = '9b2f3c1e-6a7d-4e0b-8c1f-2d3e4f5a6b7c';

	private const SLUG = 'xxllnc-convenanten';

	/**
	 * The controller over stored contracts, of which OpenRegister returns those whose `synchronizationId` the filter names.
	 *
	 * @param array<int, array<string, string>> $stored The stored contracts.
	 * @param array<int, string> $identifiers The identifiers of the requested synchronization.
	 *
	 * @return SynchronizationsController
	 */
	private function makeController(array $stored, array $identifiers): SynchronizationsController {
		$orObjectService = $this->createMock(OrObjectService::class);
		$orObjectService->expects($this->once())
			->method('findAll')
			->willReturnCallback(
				function (array $config, bool $_rbac = true, bool $_multitenancy = true) use ($stored): array {
					$this->assertSame('integriq', $config['filters']['register']);
					$this->assertSame('synchronization_contract', $config['filters']['schema']);
					$this->assertTrue($_rbac);
					$this->assertTrue($_multitenancy);

					$named = (array)$config['filters']['synchronizationId'];
					$found = array_filter($stored, static fn (array $row): bool => in_array($row['synchronizationId'], $named, true));
					return array_values(array_map(fn (array $row) => ObjectServiceMockBuilder::objectEntity($this, $row), $found));
				}
			);

		$contractKeys = $this->createMock(SynchronizationContractKeys::class);
		$contractKeys->method('widen')->willReturnCallback(
			function (array $filters) use ($identifiers): array {
				// The route's id is what gets widened.
				$this->assertSame(self::UUID, $filters['synchronizationId']);
				return array_merge($filters, ['synchronizationId' => $identifiers]);
			}
		);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		return new SynchronizationsController(
			'integriq',
			$this->createMock(IRequest::class),
			$orObjectService,
			$this->createMock(SynchronizationService::class),
			$l,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$this->createMock(IUserSession::class),
			$this->createMock(ActionAuthService::class),
			$contractKeys
		);
	}//end makeController()

	/**
	 * The contracts under the slug and under the UUID come back as rows, another synchronization's do not.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function testContractsListsThoseUnderTheSlugAndTheUuid(): void {
		$engine = ['synchronizationId' => self::UUID, 'originId' => 'pw-1-c', 'targetId' => 'target-1'];
		$flow = ['synchronizationId' => self::SLUG, 'originId' => 'pw-2-c', 'targetId' => 'target-2'];
		$other = ['synchronizationId' => 'another-synchronization', 'originId' => 'pw-3-c', 'targetId' => 'target-3'];

		$response = $this->makeController([$engine, $flow, $other], [self::UUID, self::SLUG])->contracts(self::UUID);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['results' => [$engine, $flow]], $response->getData());
	}//end testContractsListsThoseUnderTheSlugAndTheUuid()

	/**
	 * A synchronization that only runs as a flow has a contract list too.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function testContractsListsAFlowOnlySynchronization(): void {
		$flow = ['synchronizationId' => self::SLUG, 'originId' => 'pw-2-c', 'targetId' => 'target-2'];

		$response = $this->makeController([$flow], [self::UUID, self::SLUG])->contracts(self::UUID);

		$this->assertSame(['results' => [$flow]], $response->getData());
	}//end testContractsListsAFlowOnlySynchronization()
}//end class
