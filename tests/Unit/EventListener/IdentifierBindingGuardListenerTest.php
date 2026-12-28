<?php

/**
 * Tests for IdentifierBindingGuardListener.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\IdentifierBindingGuardListener;
use OCA\Integriq\Service\Publication\SavedObjectSchema;
use OCA\Integriq\Service\Publication\PublicationBindingTable;
use OCA\Integriq\Tests\Unit\Service\Publication\PublicationBindingWorld;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

require_once __DIR__ . '/../Service/Publication/PublicationBindingWorld.php';

/**
 * One body, one active identifier (REQ-WOOM-005).
 */
#[CoversClass(\OCA\Integriq\EventListener\IdentifierBindingGuardListener::class)]
#[CoversClass(\OCA\Integriq\Service\Publication\SavedObjectSchema::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\PublicationBindingTable::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\EngineObjectReader::class)]
class IdentifierBindingGuardListenerTest extends TestCase {
	use PublicationBindingWorld;

	/**
	 * The guard, with the saved object resolving to the given schema slug.
	 *
	 * @param string $schemaSlug The saved object's schema slug.
	 * @param bool   $resolvable Whether the register and schema resolve.
	 *
	 * @return IdentifierBindingGuardListener
	 */
	private function guard(string $schemaSlug = 'organisation_identifier_binding', bool $resolvable = true): IdentifierBindingGuardListener {
		$registerMapper = $this->createMock(originalClassName: RegisterMapper::class);
		$schemaMapper = $this->createMock(originalClassName: SchemaMapper::class);
		if ($resolvable === false) {
			$registerMapper->method('find')->willThrowException(new RuntimeException('gone'));
		} else {
			$registerMapper->method('find')->willReturn($this->slugged(slug: 'integriq'));
			$schemaMapper->method('find')->willReturn($this->slugged(slug: $schemaSlug));
		}

		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		return new IdentifierBindingGuardListener(
			table: $this->table(),
			saved: new SavedObjectSchema(registerMapper: $registerMapper, schemaMapper: $schemaMapper, logger: new NullLogger()),
			l10n: $l10n,
		);
	}//end guard()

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
	 * An unsaved binding row.
	 *
	 * @param string              $uuid The uuid.
	 * @param array<string,mixed> $data The row.
	 *
	 * @return ObjectEntity
	 */
	private function row(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setRegister(1);
		$entity->setSchema(2);
		$entity->setObject($data + ['identifier' => 'gm0001']);

		return $entity;
	}//end row()

	/**
	 * GIVEN an active binding for the council WHEN a second active one is saved
	 * THEN the save is refused and names the existing binding.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#scenario-one-body-one-identifier
	 *
	 * @return void
	 */
	public function testOneBodyOneIdentifier(): void {
		$this->store(schema: PublicationBindingTable::SCHEMA_IDENTIFIER, uuid: 'first', data: ['body' => 'council', 'identifier' => 'gm0000']);
		$event = new ObjectCreatingEvent($this->row(uuid: 'second', data: ['body' => 'council']));

		$this->guard()->handle($event);

		$this->assertTrue(condition: $event->isPropagationStopped());
		$this->assertSame(expected: 'organisation_identifier_body_taken', actual: $event->getErrors()['code']);
		$this->assertSame(expected: 409, actual: $event->getErrors()['status']);
		$this->assertSame(expected: 'first', actual: $event->getErrors()['existing']);
		$this->assertStringContainsString(needle: 'first', haystack: $event->getErrors()['message']);
	}//end testOneBodyOneIdentifier()

	/**
	 * Editing the active binding itself, adding an inactive one, binding another
	 * body or replacing a deactivated one all pass.
	 *
	 * @return void
	 */
	public function testWhatIsNotASecondActiveBindingPasses(): void {
		$first = $this->store(
			schema: PublicationBindingTable::SCHEMA_IDENTIFIER,
			uuid: 'first',
			data: ['body' => 'council', 'identifier' => 'gm0000']
		);
		$this->store(
			schema: PublicationBindingTable::SCHEMA_IDENTIFIER,
			uuid: 'old',
			data: ['body' => 'executive', 'identifier' => 'gm0009', 'isActive' => false]
		);

		$events = [
			new ObjectUpdatingEvent($this->row(uuid: 'first', data: ['body' => 'council', 'identifier' => 'gm0002']), $first),
			new ObjectCreatingEvent($this->row(uuid: 'draft', data: ['body' => 'council', 'isActive' => false])),
			new ObjectCreatingEvent($this->row(uuid: 'other', data: ['body' => 'committee'])),
			new ObjectCreatingEvent($this->row(uuid: 'new', data: ['body' => 'executive'])),
			new ObjectCreatingEvent($this->row(uuid: 'blank', data: ['body' => ' '])),
		];
		foreach ($events as $event) {
			$this->guard()->handle($event);
			$this->assertFalse(condition: $event->isPropagationStopped());
		}
	}//end testWhatIsNotASecondActiveBindingPasses()

	/**
	 * Another schema, an unresolvable object and another event are not judged.
	 *
	 * @return void
	 */
	public function testOtherObjectsAreNotJudged(): void {
		$this->store(schema: PublicationBindingTable::SCHEMA_IDENTIFIER, uuid: 'first', data: ['body' => 'council', 'identifier' => 'gm0000']);

		$elsewhere = new ObjectCreatingEvent($this->row(uuid: 'second', data: ['body' => 'council']));
		$this->guard(schemaSlug: 'publication_category_binding')->handle($elsewhere);
		$unresolved = new ObjectCreatingEvent($this->row(uuid: 'second', data: ['body' => 'council']));
		$this->guard(resolvable: false)->handle($unresolved);
		$this->guard()->handle(new \OCP\EventDispatcher\Event());

		$this->assertFalse(condition: $elsewhere->isPropagationStopped());
		$this->assertFalse(condition: $unresolved->isPropagationStopped());
		$this->assertSame(expected: [], actual: $this->reads);
	}//end testOtherObjectsAreNotJudged()
}//end class
