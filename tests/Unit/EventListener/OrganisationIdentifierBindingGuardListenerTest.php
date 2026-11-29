<?php

/**
 * Tests for OrganisationIdentifierBindingGuardListener.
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

use OCA\Integriq\EventListener\OrganisationIdentifierBindingGuardListener;
use OCA\Integriq\Service\Publication\PublicationBindingTable;
use OCA\Integriq\Tests\Unit\Service\Publication\PublicationBindingWorld;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

require_once __DIR__ . '/../Service/Publication/PublicationBindingWorld.php';

/**
 * One body, one active identifier (REQ-WOOM-005).
 *
 * @covers \OCA\Integriq\EventListener\OrganisationIdentifierBindingGuardListener
 * @uses   \OCA\Integriq\Service\Publication\PublicationBindingTable
 */
class OrganisationIdentifierBindingGuardListenerTest extends TestCase {
	use PublicationBindingWorld;

	/**
	 * The guard, with the saved object resolving to the given schema slug.
	 *
	 * @param string $schemaSlug The saved object's schema slug.
	 * @param bool   $resolvable Whether the register and schema resolve.
	 *
	 * @return OrganisationIdentifierBindingGuardListener
	 */
	private function guard(string $schemaSlug = 'organisation_identifier_binding', bool $resolvable = true): OrganisationIdentifierBindingGuardListener {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		if ($resolvable === false) {
			$registerMapper->method('find')->willThrowException(new RuntimeException('gone'));
		} else {
			$registerMapper->method('find')->willReturn($this->slugged('integriq'));
			$schemaMapper->method('find')->willReturn($this->slugged($schemaSlug));
		}

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		return new OrganisationIdentifierBindingGuardListener(
			table: $this->table(),
			registerMapper: $registerMapper,
			schemaMapper: $schemaMapper,
			l10n: $l10n,
			logger: new NullLogger(),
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
	 * @return void
	 */
	public function testOneBodyOneIdentifier(): void {
		$this->store(PublicationBindingTable::SCHEMA_IDENTIFIER, 'first', ['body' => 'council', 'identifier' => 'gm0000']);
		$event = new ObjectCreatingEvent($this->row('second', ['body' => 'council']));

		$this->guard()->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame('organisation_identifier_body_taken', $event->getErrors()['code']);
		$this->assertSame(409, $event->getErrors()['status']);
		$this->assertSame('first', $event->getErrors()['existing']);
		$this->assertStringContainsString('first', $event->getErrors()['message']);
	}//end testOneBodyOneIdentifier()

	/**
	 * Editing the active binding itself, adding an inactive one, binding another
	 * body or replacing a deactivated one all pass.
	 *
	 * @return void
	 */
	public function testWhatIsNotASecondActiveBindingPasses(): void {
		$first = $this->store(PublicationBindingTable::SCHEMA_IDENTIFIER, 'first', ['body' => 'council', 'identifier' => 'gm0000']);
		$this->store(PublicationBindingTable::SCHEMA_IDENTIFIER, 'old', ['body' => 'executive', 'identifier' => 'gm0009', 'isActive' => false]);

		$events = [
			new ObjectUpdatingEvent($this->row('first', ['body' => 'council', 'identifier' => 'gm0002']), $first),
			new ObjectCreatingEvent($this->row('draft', ['body' => 'council', 'isActive' => false])),
			new ObjectCreatingEvent($this->row('other', ['body' => 'committee'])),
			new ObjectCreatingEvent($this->row('new', ['body' => 'executive'])),
			new ObjectCreatingEvent($this->row('blank', ['body' => ' '])),
		];
		foreach ($events as $event) {
			$this->guard()->handle($event);
			$this->assertFalse($event->isPropagationStopped());
		}
	}//end testWhatIsNotASecondActiveBindingPasses()

	/**
	 * Another schema, an unresolvable object and another event are not judged.
	 *
	 * @return void
	 */
	public function testOtherObjectsAreNotJudged(): void {
		$this->store(PublicationBindingTable::SCHEMA_IDENTIFIER, 'first', ['body' => 'council', 'identifier' => 'gm0000']);

		$elsewhere = new ObjectCreatingEvent($this->row('second', ['body' => 'council']));
		$this->guard(schemaSlug: 'publication_category_binding')->handle($elsewhere);
		$unresolved = new ObjectCreatingEvent($this->row('second', ['body' => 'council']));
		$this->guard(resolvable: false)->handle($unresolved);
		$this->guard()->handle(new \OCP\EventDispatcher\Event());

		$this->assertFalse($elsewhere->isPropagationStopped());
		$this->assertFalse($unresolved->isPropagationStopped());
		$this->assertSame([], $this->reads);
	}//end testOtherObjectsAreNotJudged()
}//end class
