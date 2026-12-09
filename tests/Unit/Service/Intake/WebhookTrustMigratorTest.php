<?php

/**
 * WebhookTrustMigrator over a source listing with a stray row and no raw read.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Intake;

use OCA\Integriq\Service\Dso\DsoConnectionAlerts;
use OCA\Integriq\Service\Intake\WebhookConnection;
use OCA\Integriq\Service\Intake\WebhookProfiles;
use OCA\Integriq\Service\Intake\WebhookTrustMigrator;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A row that is not a source is passed over; when the raw read finds nothing
 * the listed source's own data carries the trust.
 */
#[CoversClass(WebhookTrustMigrator::class)]
final class WebhookTrustMigratorTest extends TestCase {

	/**
	 * The listed source's secret becomes the consumer's trust.
	 *
	 * @return void
	 */
	public function testTheListedSourceIsUsedWhenTheRawReadFindsNothing(): void {
		$source = new ObjectEntity();
		$source->setUuid('source-peppol');
		$source->setObject(['type' => 'peppol', 'isEnabled' => true, 'configuration' => ['webhookSignature' => ['secret' => 'whsec_listed']]]);

		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturn(['results' => ['not-a-source', $source]]);
		$objects->expects($this->once())->method('find')->willReturn(null);
		$saved = null;
		$objects->expects($this->once())->method('saveObject')->willReturnCallback(
			static function (array $object) use (&$saved): ObjectEntity {
				$saved = $object;
				return new ObjectEntity();
			}
		);

		$webhooks = $this->createMock(WebhookConnection::class);
		$webhooks->method('findConsumers')->willReturn([]);
		$alerts = $this->createMock(DsoConnectionAlerts::class);
		$alerts->expects($this->once())->method('notify')->with(DsoConnectionAlerts::REASON_CHOOSE_ACCOUNT, 'peppol');

		$migrated = (new WebhookTrustMigrator(webhooks: $webhooks, objectService: $objects, alerts: $alerts))->migrate(profile: WebhookProfiles::peppol());

		$this->assertTrue($migrated);
		$this->assertSame('whsec_listed', $saved['authorizationConfiguration']['secret']);
		$this->assertSame('', $saved['userId']);
	}//end testTheListedSourceIsUsedWhenTheRawReadFindsNothing()
}//end class
