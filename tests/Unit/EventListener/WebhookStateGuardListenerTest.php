<?php

/**
 * Tests for WebhookStateGuardListener.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\WebhookStateGuardListener;
use OCA\Integriq\Service\SourceWebhook\WebhookStateWrites;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A configuration PATCH of a source keeps its webhook registration state on OpenRegister's save path.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-configuration-write-keeps-the-webhook-registration-state
 */
class WebhookStateGuardListenerTest extends TestCase {
	private const STATE = ['ids' => ['issue' => '7'], 'fingerprint' => 'abc'];

	/**
	 * The registration's own writes.
	 *
	 * @var WebhookStateWrites
	 */
	private WebhookStateWrites $writes;

	/**
	 * Fresh writes per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->writes = new WebhookStateWrites();
	}//end setUp()

	/**
	 * A configuration PATCH that leaves the state out saves the stored state back.
	 *
	 * @return void
	 */
	public function testAConfigurationPatchKeepsTheState(): void {
		$event = self::update(saved: ['configuration' => ['location' => 'https://provider.example/5']]);

		$this->guard(schema: 'source')->handle($event);

		self::assertSame(
			['configuration' => ['location' => 'https://provider.example/5', 'webhook' => ['state' => self::STATE]]],
			$event->getModifiedData()
		);
	}//end testAConfigurationPatchKeepsTheState()

	/**
	 * The registration's own write of the state stands.
	 *
	 * @return void
	 */
	public function testTheRegistrationsOwnWriteStands(): void {
		$event = self::update(saved: ['configuration' => ['webhook' => ['state' => ['ids' => [], 'fingerprint' => '']]]]);

		$this->writes->during(uuid: 'source-uuid', write: fn () => $this->guard(schema: 'source')->handle($event));

		self::assertSame([], $event->getModifiedData());
	}//end testTheRegistrationsOwnWriteStands()

	/**
	 * An object of another schema, or one whose schema cannot be resolved, is left alone.
	 *
	 * @return void
	 */
	public function testOtherObjectsAreLeftAlone(): void {
		$event = self::update(saved: ['configuration' => []]);
		$this->guard(schema: 'endpoint')->handle($event);
		self::assertSame([], $event->getModifiedData());

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willThrowException(new RuntimeException('gone'));
		$guard = new WebhookStateGuardListener($this->writes, $registerMapper, $this->createMock(SchemaMapper::class), new NullLogger());
		$guard->handle($event);
		self::assertSame([], $event->getModifiedData());
	}//end testOtherObjectsAreLeftAlone()

	/**
	 * An update of a source with the given new data over a stored, registered source.
	 *
	 * @param array<string, mixed> $saved The new data.
	 *
	 * @return ObjectUpdatingEvent
	 */
	private static function update(array $saved): ObjectUpdatingEvent {
		$old = self::source(data: ['configuration' => ['webhook' => ['state' => self::STATE]]]);
		return new ObjectUpdatingEvent(newObject: self::source(data: $saved), oldObject: $old);
	}//end update()

	/**
	 * A source object.
	 *
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private static function source(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('source-uuid');
		$entity->setRegister('1');
		$entity->setSchema('2');
		$entity->setObject($data);
		return $entity;
	}//end source()

	/**
	 * The guard, with the object's schema resolving to the given slug.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return WebhookStateGuardListener
	 */
	private function guard(string $schema): WebhookStateGuardListener {
		$slug = static fn (string $value): object => new class($value) {
			/**
			 * @param string $value The slug.
			 */
			public function __construct(private string $value) {
			}

			/**
			 * @return string The slug.
			 */
			public function getSlug(): string {
				return $this->value;
			}
		};
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($slug('integriq'));
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($slug($schema));

		return new WebhookStateGuardListener($this->writes, $registerMapper, $schemaMapper, new NullLogger());
	}//end guard()
}//end class
