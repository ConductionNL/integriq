<?php

/**
 * Tests for MappingActionDispatch, the value carrier of one mapping dispatch.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Event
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

namespace OCA\Integriq\Tests\Unit\Service\Event;

use OCA\Integriq\Service\Event\MappingActionDispatch;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-outbound-submission-to-call-mapping-dispatch-req-004
 */
class MappingActionDispatchTest extends TestCase {

	/**
	 * The constructor keeps the message and the action it was given.
	 *
	 * @return void
	 */
	public function testConstructorKeepsMessageAndAction(): void {
		$message = new ObjectEntity();
		$action  = ['kind' => 'mapping', 'mappingId' => 'm1', 'sourceId' => 's1', 'endpoint' => '/x'];

		$dispatch = new MappingActionDispatch(message: $message, action: $action);

		$this->assertSame($message, $dispatch->message);
		$this->assertSame($action, $dispatch->action);
	}//end testConstructorKeepsMessageAndAction()

	/**
	 * Nothing is resolved yet on a fresh dispatch.
	 *
	 * @return void
	 */
	public function testResolvedValuesStartEmpty(): void {
		$dispatch = new MappingActionDispatch(message: new ObjectEntity(), action: []);

		$this->assertSame([], $dispatch->retryPolicy);
		$this->assertNull($dispatch->mapping);
		$this->assertNull($dispatch->source);
		$this->assertSame(0, $dispatch->formId);
		$this->assertSame(0, $dispatch->submissionId);
	}//end testResolvedValuesStartEmpty()

	/**
	 * Each stage can record what it resolved on the dispatch.
	 *
	 * @return void
	 */
	public function testResolvedValuesCanBeRecorded(): void {
		$dispatch = new MappingActionDispatch(message: new ObjectEntity(), action: []);
		$mapping  = new ObjectEntity();
		$source   = new ObjectEntity();

		$dispatch->mapping      = $mapping;
		$dispatch->source       = $source;
		$dispatch->formId       = 7;
		$dispatch->submissionId = 42;
		$dispatch->retryPolicy  = ['maxAttempts' => 3];

		$this->assertSame($mapping, $dispatch->mapping);
		$this->assertSame($source, $dispatch->source);
		$this->assertSame(7, $dispatch->formId);
		$this->assertSame(42, $dispatch->submissionId);
		$this->assertSame(['maxAttempts' => 3], $dispatch->retryPolicy);
	}//end testResolvedValuesCanBeRecorded()

	/**
	 * The message and action cannot be replaced after construction.
	 *
	 * @return void
	 */
	public function testMessageAndActionAreReadonly(): void {
		$dispatch = new MappingActionDispatch(message: new ObjectEntity(), action: []);

		$this->expectException(exception: \Error::class);
		$dispatch->action = ['kind' => 'other'];
	}//end testMessageAndActionAreReadonly()
}//end class
