<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CodeActivity;

use OCA\Integriq\BackgroundJob\CodeActivityRetentionJob;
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

	/**
	 * Retention asks for events before the cutoff and deletes each one found.
	 *
	 * @return void
	 */
	public function testEventsBeforeTheCutoffAreRemoved(): void {
		$objects = $this->createMock(ObjectService::class);
		$config  = null;
		$objects->method('findAll')->willReturnCallback(
			function (array $cfg) use (&$config): array {
				$config = $cfg;

				return ['results' => [['id' => 'old-1'], ['@self' => ['id' => 'old-2']], ['no' => 'id']]];
			}
		);
		$deleted = [];
		$objects->method('deleteObject')->willReturnCallback(
			function ($deletion) use (&$deleted): bool {
				$deleted[] = $deletion->uuid;

				return true;
			}
		);

		$removed = (new CodeActivityStore($objects))->removeOlderThan('2026-10-01T00:00:00+00:00', 10);

		$this->assertSame(2, $removed);
		$this->assertSame(['old-1', 'old-2'], $deleted);
		$this->assertSame(['lt' => '2026-10-01T00:00:00+00:00'], $config['filters']['occurredAt']);
		$this->assertSame(CodeActivityStore::SCHEMA, $config['filters']['schema']);
		$this->assertSame(10, $config['limit']);
	}//end testEventsBeforeTheCutoffAreRemoved()

	/**
	 * The cutoff is ninety days before now.
	 *
	 * @return void
	 */
	public function testTheCutoffIsNinetyDaysBack(): void {
		$this->assertSame('2026-10-01T00:00:00+00:00', CodeActivityRetentionJob::cutoff(strtotime('2026-12-30T00:00:00Z')));
	}//end testTheCutoffIsNinetyDaysBack()
}//end class
