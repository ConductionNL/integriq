<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use DateTime;
use OCA\Integriq\EventListener\DeliveryPackageDeliverListener;
use OCA\Integriq\Service\Publication\DeliveryPackageDelivery;
use OCA\Integriq\Service\Publication\SavedObjectSchema;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A built package moved to delivered is sent (REQ-WOOM-006).
 */
#[CoversClass(\OCA\Integriq\EventListener\DeliveryPackageDeliverListener::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\SavedObjectSchema::class)]
class DeliveryPackageDeliverListenerTest extends TestCase {

	/**
	 * How many deliveries were sent.
	 *
	 * @var int
	 */
	private int $sent = 0;

	/**
	 * The listener over a delivery that answers the given outcome.
	 *
	 * @param array{reference: string, error: string} $outcome    The delivery's outcome.
	 * @param string                                  $schemaSlug The saved object's schema slug.
	 *
	 * @return DeliveryPackageDeliverListener
	 */
	private function listener(array $outcome, string $schemaSlug = 'publication_delivery_package'): DeliveryPackageDeliverListener {
		$registerMapper = $this->createMock(originalClassName: RegisterMapper::class);
		$schemaMapper = $this->createMock(originalClassName: SchemaMapper::class);
		$registerMapper->method('find')->willReturn($this->slugged(slug: 'integriq'));
		$schemaMapper->method('find')->willReturn($this->slugged(slug: $schemaSlug));

		$delivery = $this->createMock(originalClassName: DeliveryPackageDelivery::class);
		$delivery->method('deliver')->willReturnCallback(
			function () use ($outcome): array {
				$this->sent++;
				return $outcome;
			}
		);

		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-11-29T13:00:00+00:00'));

		return new DeliveryPackageDeliverListener(
			delivery: $delivery,
			saved: new SavedObjectSchema(registerMapper: $registerMapper, schemaMapper: $schemaMapper, logger: new NullLogger()),
			time: $time,
		);
	}//end listener()

	/**
	 * Something with a slug.
	 *
	 * @param string $slug The slug.
	 *
	 * @return object
	 */
	private function slugged(string $slug): object {
		return new class($slug) {
			/**
			 * @param string $slug The slug.
			 */
			public function __construct(private string $slug) {
			}

			/**
			 * @return string
			 */
			public function getSlug(): string {
				return $this->slug;
			}
		};
	}//end slugged()

	/**
	 * A move of the package from one state to another.
	 *
	 * @param string $from The stored state.
	 * @param string $to   The saved state.
	 *
	 * @return ObjectUpdatingEvent
	 */
	private function move(string $from, string $to): ObjectUpdatingEvent {
		$entities = [];
		foreach ([$to, $from] as $state) {
			$entity = new ObjectEntity();
			$entity->setUuid('package-1');
			$entity->setRegister(1);
			$entity->setSchema(2);
			$entity->setObject(['status' => $state, 'versions' => ['v1'], 'sourceSlug' => 'national-register']);
			$entities[] = $entity;
		}

		return new ObjectUpdatingEvent($entities[0], $entities[1]);
	}//end move()

	/**
	 * GIVEN a built package and a configured source WHEN it is delivered and
	 * the register accepts it THEN it is delivered and carries the reference.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#scenario-a-delivered-package-keeps-the-remote-reference
	 *
	 * @return void
	 */
	public function testAnAcceptedPackageIsDelivered(): void {
		$event = $this->move(from: 'built', to: 'delivered');

		$this->listener(outcome: ['reference' => 'CVDR123', 'error' => ''])->handle($event);

		$this->assertSame(
			expected: ['remoteReference' => 'CVDR123', 'validationErrors' => [], 'deliveredAt' => '2026-11-29T13:00:00+00:00'],
			actual: $event->getModifiedData()
		);
		$this->assertSame(expected: 1, actual: $this->sent);
	}//end testAnAcceptedPackageIsDelivered()

	/**
	 * A delivery the register does not accept saves the package refused.
	 *
	 * @return void
	 */
	public function testARefusedDeliveryIsRecorded(): void {
		$event = $this->move(from: 'built', to: 'delivered');

		$this->listener(outcome: ['reference' => '', 'error' => 'Schema invalid'])->handle($event);

		$modified = $event->getModifiedData();
		$this->assertSame(expected: 'refused', actual: $modified['status']);
		$this->assertSame(expected: '', actual: $modified['remoteReference']);
		$this->assertSame(expected: 'Schema invalid', actual: $modified['validationErrors'][0]['message']);
	}//end testARefusedDeliveryIsRecorded()

	/**
	 * Only the built-to-delivered move of a package sends anything.
	 *
	 * @return void
	 */
	public function testOnlyTheDeliveryMoveSends(): void {
		$accepted = ['reference' => 'CVDR123', 'error' => ''];
		foreach ([['draft', 'built'], ['delivered', 'delivered'], ['built', 'refused']] as [$from, $to]) {
			$event = $this->move(from: $from, to: $to);
			$this->listener(outcome: $accepted)->handle($event);
			$this->assertSame(expected: [], actual: $event->getModifiedData());
		}

		$other = $this->move(from: 'built', to: 'delivered');
		$this->listener(outcome: $accepted, schemaSlug: 'something_else')->handle($other);
		$this->assertSame(expected: [], actual: $other->getModifiedData());

		$created = new ObjectCreatingEvent(new ObjectEntity());
		$this->listener(outcome: $accepted)->handle($created);
		$this->assertSame(expected: [], actual: $created->getModifiedData());

		$this->assertSame(expected: 0, actual: $this->sent);
	}//end testOnlyTheDeliveryMoveSends()
}//end class
