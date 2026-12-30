<?php

/**
 * Unit tests for RecordProvenanceController::links: the read right on the object is checked first.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\RecordProvenanceController;
use OCA\Integriq\Service\RecordProvenanceService;
use OCA\Integriq\Service\ContractLinks;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * 404 for an object outside the caller's rights, the links (possibly empty) otherwise.
 *
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
 */
final class RecordProvenanceLinksTest extends TestCase {

	/**
	 * Build the controller.
	 *
	 * @param OrObjectService $objects The object service.
	 * @param ContractLinks   $links   The links service.
	 *
	 * @return RecordProvenanceController
	 */
	private function controller(OrObjectService $objects, ContractLinks $links): RecordProvenanceController {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new RecordProvenanceController(
			appName: 'integriq',
			request: $this->createMock(IRequest::class),
			provenance: $this->createMock(RecordProvenanceService::class),
			objectService: $objects,
			l: $l10n,
			logger: $this->createMock(LoggerInterface::class),
			links: $links,
		);
	}//end controller()

	/**
	 * A readable object answers with its links, read for that object's uuid.
	 *
	 * @return void
	 */
	public function testAReadableObjectAnswersWithItsLinks(): void {
		$record = $this->createMock(ObjectEntity::class);
		$record->method('getUuid')->willReturn('case-82');
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->once())->method('find')->willReturnCallback(function (...$args) use ($record): ObjectEntity {
			$this->assertSame('case-82', $args[0]);
			$this->assertTrue($args[2]);
			$this->assertTrue($args[3]);
			return $record;
		});
		$entry = ['synchronization' => ['id' => 's', 'name' => 'Jira cases'], 'source' => ['id' => 'x', 'name' => 'Jira'], 'originId' => 'J-7', 'originKey' => null, 'originUrl' => null];
		$links = $this->createMock(ContractLinks::class);
		$links->expects($this->once())->method('forTarget')->with('case-82')->willReturn([$entry]);

		$response = $this->controller(objects: $objects, links: $links)->links(uuid: 'case-82');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['results' => [$entry]], $response->getData());
	}//end testAReadableObjectAnswersWithItsLinks()

	/**
	 * An unlinked object answers with an empty list and status 200.
	 *
	 * @return void
	 */
	public function testAnUnlinkedObjectAnswersWithAnEmptyList(): void {
		$record = $this->createMock(ObjectEntity::class);
		$record->method('getUuid')->willReturn('case-0');
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('find')->willReturn($record);
		$links = $this->createMock(ContractLinks::class);
		$links->method('forTarget')->willReturn([]);

		$response = $this->controller(objects: $objects, links: $links)->links(uuid: 'case-0');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['results' => []], $response->getData());
	}//end testAnUnlinkedObjectAnswersWithAnEmptyList()

	/**
	 * An object the caller cannot read is a 404, and no contract is read.
	 *
	 * @return void
	 */
	public function testAnUnreadableObjectIsNotFound(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('find')->willThrowException(new DoesNotExistException('not found'));
		$links = $this->createMock(ContractLinks::class);
		$links->expects($this->never())->method('forTarget');

		$response = $this->controller(objects: $objects, links: $links)->links(uuid: 'case-secret');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testAnUnreadableObjectIsNotFound()

	/**
	 * Scenario: a key lookup answers only the objects the caller may read.
	 *
	 * @return void
	 */
	public function testAKeyLookupKeepsTheObjectsTheCallerMayRead(): void {
		$record = $this->createMock(ObjectEntity::class);
		$record->method('getUuid')->willReturn('case-82');
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->exactly(2))->method('find')->willReturnCallback(function (...$args) use ($record): ObjectEntity {
			$this->assertTrue($args[2]);
			$this->assertTrue($args[3]);
			if ($args[0] === 'case-secret') {
				throw new DoesNotExistException('not found');
			}

			return $record;
		});
		$links = $this->createMock(ContractLinks::class);
		$links->expects($this->once())->method('objectsForKey')->with('CON-1845')->willReturn(['case-82', 'case-secret']);

		$response = $this->controller(objects: $objects, links: $links)->byKey(key: 'CON-1845');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['results' => ['case-82']], $response->getData());
	}//end testAKeyLookupKeepsTheObjectsTheCallerMayRead()
}//end class
