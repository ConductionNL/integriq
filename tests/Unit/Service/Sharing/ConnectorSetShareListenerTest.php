<?php

/**
 * Tests for the listener that offers the connector set as a shareable configuration type.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Sharing
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Sharing;

use OCA\Integriq\Service\Sharing\ConnectorSetShareableType;
use OCA\Integriq\Service\Sharing\ConnectorSetShareListener;
use OCA\OpenRegister\Service\Config\RegisterShareableConfigTypesEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The listener registers its one type on OpenRegister's shareable-types event and ignores every other event.
 *
 * @spec openspec/specs/configuration-export-import/spec.md
 */
#[CoversClass(ConnectorSetShareListener::class)]
class ConnectorSetShareListenerTest extends TestCase {

	/**
	 * The shareable-types event gets the connector set type, once.
	 *
	 * @return void
	 */
	public function testRegistersTheConnectorSetType(): void {
		$type     = $this->createStub(type: ConnectorSetShareableType::class);
		$listener = new ConnectorSetShareListener(type: $type);
		$event    = new RegisterShareableConfigTypesEvent();

		$listener->handle(event: $event);

		$this->assertSame(expected: [$type], actual: $event->types);
	}//end testRegistersTheConnectorSetType()

	/**
	 * Another event is left alone.
	 *
	 * @return void
	 */
	public function testIgnoresOtherEvents(): void {
		$listener = new ConnectorSetShareListener(type: $this->createStub(type: ConnectorSetShareableType::class));
		$event    = $this->createMock(type: Event::class);
		$event->expects($this->never())->method($this->anything());

		$listener->handle(event: $event);

		$this->assertInstanceOf(expected: Event::class, actual: $event);
	}//end testIgnoresOtherEvents()
}//end class
