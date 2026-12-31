<?php

/**
 * Unit tests for AdminFileOperationDefaults.
 *
 * Pins the shared palette metadata and the operation-string decoding.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\WorkflowEngine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\WorkflowEngine;

use OCA\Integriq\WorkflowEngine\AdminFileOperationDefaults;
use OCP\IURLGenerator;
use OCP\WorkflowEngine\IManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the AdminFileOperationDefaults trait through a minimal host class.
 */
#[CoversNothing]
final class AdminFileOperationDefaultsTest extends TestCase {

	/**
	 * Build a host class that uses the trait.
	 *
	 * @param IURLGenerator $urlGenerator The generator the trait reads.
	 *
	 * @return object The host.
	 */
	private function host(IURLGenerator $urlGenerator): object {
		return new class ($urlGenerator) {
			use AdminFileOperationDefaults;

			public function __construct(private readonly IURLGenerator $urlGenerator) {
			}

			public function decode(string $operation): ?array {
				return $this->decodeOperationJson($operation);
			}
		};
	}//end host()

	/**
	 * The operation acts on the workflow engine's file entity.
	 *
	 * @return void
	 */
	public function testEntityIsTheFileEntity(): void {
		$host = $this->host($this->createMock(IURLGenerator::class));

		$this->assertSame('OCA\\WorkflowEngine\\Entity\\File', $host->getEntityId());
	}//end testEntityIsTheFileEntity()

	/**
	 * The icon is the app icon from the url generator.
	 *
	 * @return void
	 */
	public function testIconIsTheAppIcon(): void {
		$generator = $this->createMock(IURLGenerator::class);
		$generator->expects($this->once())->method('imagePath')->with('integriq', 'app.svg')->willReturn('/img/app.svg');

		$this->assertSame('/img/app.svg', $this->host($generator)->getIcon());
	}//end testIconIsTheAppIcon()

	/**
	 * Only the admin scope is offered.
	 *
	 * @return void
	 */
	public function testOnlyAdminScopeIsAvailable(): void {
		$host = $this->host($this->createMock(IURLGenerator::class));

		$this->assertTrue($host->isAvailableForScope(IManager::SCOPE_ADMIN));
		$this->assertFalse($host->isAvailableForScope(IManager::SCOPE_USER));
	}//end testOnlyAdminScopeIsAvailable()

	/**
	 * A JSON object decodes; anything else is null.
	 *
	 * @return void
	 */
	public function testDecodeReturnsObjectsAndNullOtherwise(): void {
		$host = $this->host($this->createMock(IURLGenerator::class));

		$this->assertSame(['a' => 1], $host->decode('{"a":1}'));
		$this->assertNull($host->decode('not json'));
		$this->assertNull($host->decode('"text"'));
		$this->assertNull($host->decode('42'));
	}//end testDecodeReturnsObjectsAndNullOtherwise()
}//end class
