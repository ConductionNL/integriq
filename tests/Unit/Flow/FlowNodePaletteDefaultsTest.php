<?php

/**
 * FlowNodePaletteDefaults: the id, icon and scopes every flow node gets from the trait.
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
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowNodePaletteDefaults;
use OCP\IURLGenerator;
use OCP\WorkflowEngine\IManager;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

/**
 * The trait is exercised through a small host class that supplies the constants and the URL generator.
 */
#[CoversTrait(FlowNodePaletteDefaults::class)]
class FlowNodePaletteDefaultsTest extends TestCase {

	/**
	 * A host class using the trait, with a mocked URL generator.
	 *
	 * @param IURLGenerator $urls The URL generator the host holds.
	 *
	 * @return object The host.
	 */
	private function host(IURLGenerator $urls): object {
		return new class($urls) {
			use FlowNodePaletteDefaults;

			private const NODE_ID = 'integriq.test-node';

			private const PALETTE_ICON = ['integriq', 'flow-test.svg'];

			/**
			 * Hold the generator the trait reads.
			 *
			 * @param IURLGenerator $urlGenerator The URL generator.
			 */
			public function __construct(private IURLGenerator $urlGenerator) {
			}//end __construct()
		};
	}//end host()

	/**
	 * The id is the host's NODE_ID.
	 *
	 * @return void
	 */
	public function testTheIdIsTheHostsNodeId(): void {
		$host = $this->host($this->createMock(IURLGenerator::class));

		$this->assertSame('integriq.test-node', $host->getId());
	}//end testTheIdIsTheHostsNodeId()

	/**
	 * The icon is the image path of the host's app and file.
	 *
	 * @return void
	 */
	public function testTheIconIsTheImagePathOfTheHostsPaletteIcon(): void {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->expects($this->once())->method('imagePath')->with('integriq', 'flow-test.svg')->willReturn('/img/flow-test.svg');

		$this->assertSame('/img/flow-test.svg', $this->host($urls)->getIcon());
	}//end testTheIconIsTheImagePathOfTheHostsPaletteIcon()

	/**
	 * A node is offered to admin and user scope and to no other.
	 *
	 * @return void
	 */
	public function testANodeIsOfferedToAdminAndUserScopeOnly(): void {
		$host = $this->host($this->createMock(IURLGenerator::class));

		$this->assertTrue($host->isAvailableForScope(IManager::SCOPE_ADMIN));
		$this->assertTrue($host->isAvailableForScope(IManager::SCOPE_USER));
		$this->assertFalse($host->isAvailableForScope(99));
	}//end testANodeIsOfferedToAdminAndUserScopeOnly()
}//end class
