<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use DateTime;
use OCA\Integriq\EventListener\DeliveryPackageBuildListener;
use OCA\Integriq\Service\Publication\SavedObjectSchema;
use OCA\Integriq\Tests\Unit\Service\Publication\DeliveryPackageWorld;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../Service/Publication/DeliveryPackageWorld.php';

/**
 * A package moved to built is checked on the save path (REQ-WOOM-006).
 */
#[CoversClass(\OCA\Integriq\EventListener\DeliveryPackageBuildListener::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\DeliveryPackageBuild::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\EngineObjectReader::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\SavedObjectSchema::class)]
class DeliveryPackageBuildListenerTest extends TestCase {

	use DeliveryPackageWorld;

	/**
	 * Hold one sealed and one concept version.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->hold(versions: ['sealed' => ['status' => 'in-effect'], 'concept' => ['status' => 'draft']]);
	}//end setUp()

	/**
	 * The listener, with the saved object resolving to the given schema slug.
	 *
	 * @param string $schemaSlug The saved object's schema slug.
	 *
	 * @return DeliveryPackageBuildListener
	 */
	private function listener(string $schemaSlug = 'publication_delivery_package'): DeliveryPackageBuildListener {
		$registerMapper = $this->createMock(originalClassName: RegisterMapper::class);
		$schemaMapper = $this->createMock(originalClassName: SchemaMapper::class);
		$registerMapper->method('find')->willReturn($this->slugged(slug: 'integriq'));
		$schemaMapper->method('find')->willReturn($this->slugged(slug: $schemaSlug));

		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-11-29T12:00:00+00:00'));

		return new DeliveryPackageBuildListener(
			build: $this->build(),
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
	 * A package entity.
	 *
	 * @param array<string,mixed> $data The package.
	 *
	 * @return ObjectEntity
	 */
	private function package(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('package-1');
		$entity->setRegister(1);
		$entity->setSchema(2);
		$entity->setObject($data);

		return $entity;
	}//end package()

	/**
	 * GIVEN a draft package that references an unsealed version WHEN it is
	 * built THEN it is saved refused, with an error naming the version.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#scenario-a-package-without-a-sealed-version-is-refused
	 *
	 * @return void
	 */
	public function testAnUnsealedVersionRefusesTheBuild(): void {
		$event = new ObjectUpdatingEvent(
			$this->package(data: ['status' => 'built', 'versions' => ['sealed', 'concept']]),
			$this->package(data: ['status' => 'draft', 'versions' => ['sealed', 'concept']])
		);

		$this->listener()->handle($event);

		$modified = $event->getModifiedData();
		$this->assertFalse(condition: $event->isPropagationStopped());
		$this->assertSame(expected: 'refused', actual: $modified['status']);
		$this->assertSame(expected: ['concept'], actual: array_column($modified['validationErrors'], 'version'));
	}//end testAnUnsealedVersionRefusesTheBuild()

	/**
	 * A package created as built from sealed versions builds: errors cleared,
	 * builtAt stamped, status left as built.
	 *
	 * @return void
	 */
	public function testSealedVersionsBuild(): void {
		$event = new ObjectCreatingEvent($this->package(data: ['status' => 'built', 'versions' => ['sealed'], 'validationErrors' => [['code' => 'old']]]));

		$this->listener()->handle($event);

		$this->assertSame(expected: ['validationErrors' => [], 'builtAt' => '2026-11-29T12:00:00+00:00'], actual: $event->getModifiedData());
	}//end testSealedVersionsBuild()

	/**
	 * A package without a version is refused at build.
	 *
	 * @return void
	 */
	public function testAPackageWithoutAVersionIsRefused(): void {
		$event = new ObjectCreatingEvent($this->package(data: ['status' => 'built']));

		$this->listener()->handle($event);

		$this->assertSame(expected: 'refused', actual: $event->getModifiedData()['status']);
		$this->assertSame(expected: 'no-versions', actual: $event->getModifiedData()['validationErrors'][0]['code']);
	}//end testAPackageWithoutAVersionIsRefused()

	/**
	 * Drafts, packages already built, other schemas and other events are left alone.
	 *
	 * @return void
	 */
	public function testWhatIsNotABuildIsLeftAlone(): void {
		$draft = new ObjectCreatingEvent($this->package(data: ['status' => 'draft', 'versions' => ['concept']]));
		$this->listener()->handle($draft);
		$this->assertSame(expected: [], actual: $draft->getModifiedData());

		$rebuilt = new ObjectUpdatingEvent(
			$this->package(data: ['status' => 'built', 'versions' => ['concept']]),
			$this->package(data: ['status' => 'built', 'versions' => ['sealed']])
		);
		$this->listener()->handle($rebuilt);
		$this->assertSame(expected: [], actual: $rebuilt->getModifiedData());

		$other = new ObjectCreatingEvent($this->package(data: ['status' => 'built', 'versions' => ['concept']]));
		$this->listener(schemaSlug: 'something_else')->handle($other);
		$this->assertSame(expected: [], actual: $other->getModifiedData());

		$this->listener()->handle(new Event());
		$this->assertSame(expected: [], actual: $this->reads);
	}//end testWhatIsNotABuildIsLeftAlone()
}//end class
