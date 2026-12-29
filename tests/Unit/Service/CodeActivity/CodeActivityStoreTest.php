<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CodeActivity;

use OCA\Integriq\Service\CodeActivity\CodeActivityStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;

/**
 * Events are saved once each, under a stable id, without their issue keys.
 */
final class CodeActivityStoreTest extends TestCase {

	/**
	 * Saving writes the stored fields to the codeActivity schema under the
	 * event's stable id; an event without a user is not written.
	 *
	 * @return void
	 */
	public function testEventsAreSavedUnderAStableId(): void {
		$objects = $this->createMock(ObjectService::class);
		$saved   = [];
		$objects->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved) {
				$saved[] = $args;

				return $this->createMock(ObjectEntity::class);
			}
		);

		$event = ['userId' => 'alice', 'kind' => 'commit', 'url' => 'u', 'occurredAt' => 't', 'repository' => 'o/r', 'title' => 'x', 'caseUuid' => null, 'issueKeys' => ['github:o/r#1']];
		$ids   = (new CodeActivityStore($objects))->record([$event, ['userId' => ' ', 'kind' => 'commit']]);

		$this->assertCount(1, $saved);
		$this->assertSame([CodeActivityStore::idOf($event)], $ids);
		$object  = ($saved[0]['object'] ?? $saved[0][0]);
		$options = ($saved[0]['options'] ?? $saved[0][1]);
		$this->assertArrayNotHasKey('issueKeys', $object);
		$this->assertSame('alice', $object['userId']);
		$this->assertInstanceOf(ObjectSaveOptions::class, $options);
		$this->assertSame($ids[0], $options->uuid);
		$this->assertSame(CodeActivityStore::SCHEMA, $options->target->schema);
	}//end testEventsAreSavedUnderAStableId()

	/**
	 * The same event gives the same id; another person or moment does not.
	 *
	 * @return void
	 */
	public function testTheIdIsStableAndDistinct(): void {
		$event = ['userId' => 'alice', 'kind' => 'commit', 'url' => 'u', 'occurredAt' => 't'];
		$id    = CodeActivityStore::idOf($event);

		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
		$this->assertSame($id, CodeActivityStore::idOf($event));
		$this->assertNotSame($id, CodeActivityStore::idOf(['userId' => 'bob'] + $event));
		$this->assertNotSame($id, CodeActivityStore::idOf(['occurredAt' => 't2'] + $event));
	}//end testTheIdIsStableAndDistinct()
}//end class
