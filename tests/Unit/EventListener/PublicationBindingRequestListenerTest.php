<?php

/**
 * Tests for PublicationBindingRequestListener.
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

use OCA\Integriq\Event\MappingExecutionRequestedEvent;
use OCA\Integriq\EventListener\MappingExecutionRequestedListener;
use OCA\Integriq\EventListener\PublicationBindingRequestListener;
use OCA\Integriq\Service\MappingServiceInterface;
use OCA\Integriq\Service\Publication\PublicationBindingTable;
use OCA\Integriq\Tests\Unit\Service\Publication\PublicationBindingWorld;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../Service/Publication/PublicationBindingWorld.php';

/**
 * The scenarios of REQ-WOOM-004 and REQ-WOOM-005, through the event.
 */
#[CoversClass(\OCA\Integriq\EventListener\PublicationBindingRequestListener::class)]
#[CoversClass(\OCA\Integriq\EventListener\MappingExecutionRequestedListener::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\PublicationBindingTable::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\EngineObjectReader::class)]
#[UsesClass(\OCA\Integriq\Event\MappingExecutionRequestedEvent::class)]
class PublicationBindingRequestListenerTest extends TestCase {
	use PublicationBindingWorld;

	/**
	 * Run a request through the listener.
	 *
	 * @param string              $slug  The slug.
	 * @param array<string,mixed> $input The input.
	 * @param string              $app   The asking app.
	 *
	 * @return MappingExecutionRequestedEvent
	 */
	private function ask(string $slug, array $input, string $app = 'decidiq'): MappingExecutionRequestedEvent {
		$event = new MappingExecutionRequestedEvent(mappingSlug: $slug, input: $input, sourceApp: $app, correlationId: 'c-1');
		(new PublicationBindingRequestListener(table: $this->table(), logger: new NullLogger()))->handle($event);

		return $event;
	}//end ask()

	/**
	 * GIVEN an active binding of decision to besluiten callable by decidiq
	 * WHEN decidiq asks for the category of a decision THEN it gets besluiten and its label.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#scenario-decidiq-asks-for-the-category-of-a-decision
	 *
	 * @return void
	 */
	public function testDecidiqAsksForTheCategoryOfADecision(): void {
		$this->store(
			schema: PublicationBindingTable::SCHEMA_CATEGORY,
			uuid: 'b-1',
			data: ['objectSchema' => 'decision', 'category' => 'besluiten', 'label' => 'Besluiten', 'callableBy' => ['decidiq']]
		);

		$event = $this->ask(slug: 'publication-category', input: ['schema' => 'decision', 'object' => ['title' => 'Raadsbesluit']]);

		$this->assertSame(expected: ['category' => 'besluiten', 'label' => 'Besluiten', 'binding' => 'b-1'], actual: $event->getOutput());
		$this->assertNull(actual: $event->getRefusal());
	}//end testDecidiqAsksForTheCategoryOfADecision()

	/**
	 * GIVEN no active binding for motion WHEN decidiq asks THEN it is refused not-found.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#scenario-an-unbound-type-gets-no-category
	 *
	 * @return void
	 */
	public function testAnUnboundTypeGetsNoCategory(): void {
		$this->store(
			schema: PublicationBindingTable::SCHEMA_CATEGORY,
			uuid: 'b-1',
			data: ['objectSchema' => 'decision', 'category' => 'besluiten', 'callableBy' => ['decidiq']]
		);
		$this->store(
			schema: PublicationBindingTable::SCHEMA_CATEGORY,
			uuid: 'b-2',
			data: ['objectSchema' => 'motion', 'category' => 'moties', 'callableBy' => ['decidiq'], 'isActive' => false]
		);

		$event = $this->ask(slug: 'publication-category', input: ['schema' => 'motion']);

		$this->assertNull(actual: $event->getOutput());
		$this->assertSame(expected: 'not-found', actual: $event->getRefusal()['code']);
	}//end testAnUnboundTypeGetsNoCategory()

	/**
	 * A binding that does not list the asking app refuses it.
	 *
	 * @return void
	 */
	public function testAnAppOutsideCallableByIsRefused(): void {
		$this->store(
			schema: PublicationBindingTable::SCHEMA_CATEGORY,
			uuid: 'b-1',
			data: ['objectSchema' => 'decision', 'category' => 'besluiten', 'callableBy' => ['decidiq']]
		);
		$this->store(schema: PublicationBindingTable::SCHEMA_IDENTIFIER, uuid: 'id-1', data: ['body' => 'council', 'identifier' => 'gm0000']);

		$this->assertSame(
			expected: 'not-allowed',
			actual: $this->ask(slug: 'publication-category', input: ['schema' => 'decision'], app: 'opencatalogi')->getRefusal()['code']
		);
		$this->assertSame(
			expected: 'not-allowed',
			actual: $this->ask(slug: 'organisation-identifier', input: ['body' => 'council'])->getRefusal()['code']
		);
	}//end testAnAppOutsideCallableByIsRefused()

	/**
	 * GIVEN the council bound to gm0000 WHEN decidiq asks for its identifier THEN it gets gm0000.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#scenario-a-publication-names-its-body
	 *
	 * @return void
	 */
	public function testAPublicationNamesItsBody(): void {
		$this->store(
			schema: PublicationBindingTable::SCHEMA_IDENTIFIER,
			uuid: 'id-1',
			data: ['body' => 'council', 'identifier' => 'gm0000', 'label' => 'Gemeenteraad', 'callableBy' => ['decidiq']]
		);

		$event = $this->ask(slug: 'organisation-identifier', input: ['body' => 'council']);

		$this->assertSame(expected: ['identifier' => 'gm0000', 'label' => 'Gemeenteraad', 'binding' => 'id-1'], actual: $event->getOutput());
		$this->assertSame(
			expected: 'not-found',
			actual: $this->ask(slug: 'organisation-identifier', input: ['body' => 'executive'])->getRefusal()['code']
		);
	}//end testAPublicationNamesItsBody()

	/**
	 * Any other slug and any other event are left alone, and nothing is read.
	 *
	 * @return void
	 */
	public function testOtherRequestsAreLeftAlone(): void {
		$event = $this->ask(slug: 'woo-index-publication', input: []);
		(new PublicationBindingRequestListener(table: $this->table(), logger: new NullLogger()))->handle(new Event());

		$this->assertNull(actual: $event->getOutput());
		$this->assertNull(actual: $event->getRefusal());
		$this->assertSame(expected: [], actual: $this->reads);
	}//end testOtherRequestsAreLeftAlone()

	/**
	 * A failing read is refused as failed, not thrown at the asking app.
	 *
	 * @return void
	 */
	public function testAFailingReadIsRefusedAsFailed(): void {
		$table = $this->createMock(originalClassName: PublicationBindingTable::class);
		$table->method('categoryFor')->willThrowException(new \RuntimeException('store down'));
		$event = new MappingExecutionRequestedEvent(mappingSlug: 'publication-category', input: ['schema' => 'decision'], sourceApp: 'decidiq');

		(new PublicationBindingRequestListener(table: $table, logger: new NullLogger()))->handle($event);

		$this->assertSame(expected: 'failed', actual: $event->getRefusal()['code']);
	}//end testAFailingReadIsRefusedAsFailed()

	/**
	 * The mapping listener does not look up a request already answered or refused.
	 *
	 * @return void
	 */
	public function testTheMappingListenerLeavesAnAnsweredRequest(): void {
		$mappings = $this->createMock(originalClassName: MappingServiceInterface::class);
		$mappings->expects($this->never())->method('findMapping');
		$listener = new MappingExecutionRequestedListener(mappingService: $mappings, logger: new NullLogger());

		$answered = new MappingExecutionRequestedEvent(mappingSlug: 'publication-category', input: [], sourceApp: 'decidiq');
		$answered->setOutput(['category' => 'besluiten']);
		$refused = new MappingExecutionRequestedEvent(mappingSlug: 'organisation-identifier', input: [], sourceApp: 'decidiq');
		$refused->refuse(reason: 'No active binding.', code: 'not-found');

		$listener->handle($answered);
		$listener->handle($refused);

		$this->assertSame(expected: ['category' => 'besluiten'], actual: $answered->getOutput());
		$this->assertSame(expected: 'not-found', actual: $refused->getRefusal()['code']);
	}//end testTheMappingListenerLeavesAnAnsweredRequest()
}//end class
