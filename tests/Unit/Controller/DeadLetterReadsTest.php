<?php

/**
 * Unit tests for DeadLetterReads, the read side of the dead-letter controller.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\DeadLetterReads;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The listing's default status, row preview and window, and the detail's 404.
 */
#[CoversClass(DeadLetterReads::class)]
#[UsesClass(\OCA\Integriq\Controller\TimeWindow::class)]
final class DeadLetterReadsTest extends TestCase {

	/** @var OrObjectService&MockObject */
	private OrObjectService $objects;

	/**
	 * A fresh object service per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(OrObjectService::class);
	}//end setUp()

	/**
	 * The reads over one request.
	 *
	 * @param array<string, mixed> $params The request parameters.
	 *
	 * @return DeadLetterReads
	 */
	private function reads(array $params = []): DeadLetterReads {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => (array_key_exists($key, $params) === true ? $params[$key] : $default)
		);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		return new DeadLetterReads(orObjectService: $this->objects, request: $request, l: $l);
	}//end reads()

	/**
	 * A dead-letter entity with the given data.
	 *
	 * @param array<string, mixed> $data The entry's data.
	 *
	 * @return object
	 */
	private static function entry(array $data): object {
		return new class($data) {
			public function __construct(private readonly array $data) {
			}

			public function getObject(): array {
				return $this->data;
			}

			public function getCreated(): ?\DateTimeInterface {
				return null;
			}
		};
	}//end entry()

	/**
	 * With no status asked for, the listing asks for failed entries only.
	 *
	 * @return void
	 */
	public function testTheListingDefaultsToFailedEntries(): void {
		$this->objects->expects($this->once())->method('findAll')->with(
			$this->callback(static fn (array $config): bool => ($config['filters']['status'] ?? null) === ['failed'])
		)->willReturn(['results' => [], 'total' => 0]);

		$this->assertSame(['results' => [], 'total' => 0], $this->reads()->list()->getData());
	}//end testTheListingDefaultsToFailedEntries()

	/**
	 * A long error is cut to a 200 character preview that ends in an ellipsis, and rows outside the statuses are left out.
	 *
	 * @return void
	 */
	public function testTheListingPreviewsTheErrorAndSkipsOtherStatuses(): void {
		$this->objects->method('findAll')->willReturn(['results' => [
			self::entry(['status' => 'failed', 'error' => str_repeat('x', 300), 'created' => '2026-06-15T12:00:00Z']),
			self::entry(['status' => 'discarded', 'error' => 'gone', 'created' => '2026-06-15T12:00:00Z']),
		], 'total' => 2]);

		$data = $this->reads()->list()->getData();

		$this->assertCount(1, $data['results']);
		$this->assertSame(str_repeat('x', 200) . '…', $data['results'][0]['errorPreview']);
		$this->assertSame(2, $data['total']);
	}//end testTheListingPreviewsTheErrorAndSkipsOtherStatuses()

	/**
	 * Rows created before the requested lower bound are left out.
	 *
	 * @return void
	 */
	public function testTheListingKeepsOnlyRowsInsideTheWindow(): void {
		$this->objects->method('findAll')->willReturn(['results' => [
			self::entry(['status' => 'failed', 'created' => '2026-01-01T00:00:00Z']),
			self::entry(['status' => 'failed', 'created' => '2026-06-15T12:00:00Z']),
		]]);

		$data = $this->reads(params: ['from' => '2026-03-01T00:00:00Z'])->list()->getData();

		$this->assertCount(1, $data['results']);
		$this->assertSame('2026-06-15T12:00:00Z', $data['results'][0]['created']);
	}//end testTheListingKeepsOnlyRowsInsideTheWindow()

	/**
	 * An entry that does not exist is a 404 with the translated message.
	 *
	 * @return void
	 */
	public function testAMissingEntryIsA404(): void {
		$this->objects->method('find')->willThrowException(new DoesNotExistException('nope'));

		$response = $this->reads()->detail(id: 'missing');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Entry not found'], $response->getData());
	}//end testAMissingEntryIsA404()
}//end class
