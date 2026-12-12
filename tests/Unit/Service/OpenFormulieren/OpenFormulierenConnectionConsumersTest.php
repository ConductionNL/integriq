<?php

/**
 * The Open Formulieren connection finds its consumers through the shared mechanism.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenFormulieren
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenFormulieren;

use OCA\Integriq\Service\Intake\WebhookConnection;
use OCA\Integriq\Service\Intake\WebhookProfile;
use OCA\Integriq\Service\OpenFormulieren\ActiveMappingDestinations;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * findConsumers() asks the shared mechanism with the Open Formulieren profile.
 */
#[CoversClass(OpenFormulierenConnection::class)]
class OpenFormulierenConnectionConsumersTest extends TestCase {

	/**
	 * The consumers come from the shared mechanism, asked with the Open Formulieren profile.
	 *
	 * @return void
	 */
	public function testConsumersAreFoundWithTheOpenFormulierenProfile(): void {
		$consumer = new ObjectEntity();
		$webhooks = $this->createMock(WebhookConnection::class);
		$webhooks->expects($this->once())->method('findConsumers')
			->with($this->callback(static fn (WebhookProfile $profile): bool => $profile->authorizationType === OpenFormulierenConnection::AUTHORIZATION_TYPE))
			->willReturn([$consumer]);

		$connection = new OpenFormulierenConnection(
			webhooks: $webhooks,
			objectService: $this->createMock(ORObjectService::class),
			destinations: $this->createMock(ActiveMappingDestinations::class)
		);

		$this->assertSame([$consumer], $connection->findConsumers());

	}//end testConsumersAreFoundWithTheOpenFormulierenProfile()
}//end class
