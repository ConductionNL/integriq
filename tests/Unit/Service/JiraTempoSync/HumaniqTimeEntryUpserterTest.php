<?php

/**
 * Tests for HumaniqTimeEntryUpserter.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\HumaniqTimeEntryUpserter;
use OCA\Integriq\Service\JiraTempoSync\OpenRegisterObjectUpserter;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles\FakeTimeEntryRequestedEvent;
use OCA\OpenRegister\Service\ObjectService;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * REQ-JTS-018: a full time entry is booked through humaniq's command under the
 * sync's id; dry runs, other targets and a humaniq without the command's
 * keep-in-step support go to OpenRegister.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-hours-are-booked-through-humaniqs-command-req-jts-018
 */
class HumaniqTimeEntryUpserterTest extends TestCase {

	/**
	 * The entry's id.
	 */
	private const ENTRY_ID = '5b0c1f7e-3d2a-5c1b-9e8f-0a1b2c3d4e5f';

	/**
	 * The requests dispatched.
	 *
	 * @var list<FakeTimeEntryRequestedEvent>
	 */
	private array $dispatched = [];

	/**
	 * A full entry goes to humaniq as a request under its id; the answer becomes the change.
	 *
	 * @return void
	 */
	public function testAFullEntryIsBookedThroughTheCommand(): void {
		$upserter = $this->upserter(answer: ['created' => true, 'updated' => false], objectsCalled: false);

		$change = $upserter->upsert(target: ['register' => 'humaniq', 'schema' => 'timeEntry', 'dryRun' => false], payload: self::entry());

		self::assertSame(expected: 'created', actual: $change);
		self::assertCount(expectedCount: 1, haystack: $this->dispatched);
		self::assertSame(expected: 'integriq', actual: $this->dispatched[0]->sourceApp);
		self::assertSame(
			expected: [
				'id'               => self::ENTRY_ID,
				'employeeId'       => 'emp-uuid',
				'date'             => '2026-12-18',
				'hours'            => 1.5,
				'origin'           => 'migration',
				'billable'         => false,
				'domainObjectType' => 'dossiq:case',
				'domainObjectRef'  => 'case-uuid',
			],
			actual: $this->dispatched[0]->request
		);

		self::assertSame(expected: 'updated', actual: $this->upserter(answer: ['created' => false, 'updated' => true], objectsCalled: false)->upsert(target: ['register' => 'humaniq', 'schema' => 'timeEntry', 'dryRun' => false], payload: self::entry()));
		self::assertSame(expected: 'unchanged', actual: $this->upserter(answer: ['created' => false, 'updated' => false], objectsCalled: false)->upsert(target: ['register' => 'humaniq', 'schema' => 'timeEntry', 'dryRun' => false], payload: self::entry()));
	}//end testAFullEntryIsBookedThroughTheCommand()

	/**
	 * The reconcile's source-status mark goes as an id-only request (humaniq REQ-TEC-016).
	 *
	 * @return void
	 */
	public function testTheMarkIsAnIdOnlyRequest(): void {
		$change = $this->upserter(answer: ['created' => false, 'updated' => true], objectsCalled: false)
			->upsert(target: ['register' => 'humaniq', 'schema' => 'timeEntry', 'dryRun' => false], payload: ['@self' => ['id' => self::ENTRY_ID], 'sourceStatus' => 'removed-in-tempo']);

		self::assertSame(expected: 'updated', actual: $change);
		self::assertSame(expected: ['id' => self::ENTRY_ID, 'sourceStatus' => 'removed-in-tempo'], actual: $this->dispatched[0]->request);
	}//end testTheMarkIsAnIdOnlyRequest()

	/**
	 * A refusal, or no answer at all, is a failed write.
	 *
	 * @return void
	 */
	public function testARefusalFailsTheWrite(): void {
		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'refused');

		$this->upserter(answer: null, objectsCalled: false, refusal: ['code' => 'refused'])->upsert(target: ['register' => 'humaniq', 'schema' => 'timeEntry', 'dryRun' => false], payload: self::entry());
	}//end testARefusalFailsTheWrite()

	/**
	 * A dry run, a mark without a date, another target and an older humaniq go to OpenRegister.
	 *
	 * @return void
	 */
	public function testEverythingElseGoesToOpenRegister(): void {
		self::assertSame(expected: 'unchanged', actual: $this->upserter(answer: null, objectsCalled: true)->upsert(target: ['register' => 'humaniq', 'schema' => 'timeEntry', 'dryRun' => true], payload: self::entry()));
		self::assertSame(expected: 'unchanged', actual: $this->upserter(answer: null, objectsCalled: true)->upsert(target: ['register' => 'humaniq', 'schema' => 'timeEntry', 'dryRun' => false], payload: ['@self' => ['id' => self::ENTRY_ID], 'hours' => 1.5]));
		self::assertSame(expected: 'unchanged', actual: $this->upserter(answer: null, objectsCalled: true)->upsert(target: ['register' => 'dossiq', 'schema' => 'case', 'dryRun' => false], payload: self::entry()));
		self::assertSame(expected: 'unchanged', actual: $this->upserter(answer: null, objectsCalled: true, support: 'OCA\Humaniq\Service\NotInstalled')->upsert(target: ['register' => 'humaniq', 'schema' => 'timeEntry', 'dryRun' => false], payload: self::entry()));
		self::assertSame(expected: [], actual: $this->dispatched);
	}//end testEverythingElseGoesToOpenRegister()

	/**
	 * The upserter under test.
	 *
	 * @param array<string, mixed>|null $answer        Humaniq's answer.
	 * @param bool                      $objectsCalled Whether OpenRegister is expected to be read.
	 * @param array<string, mixed>|null $refusal       Humaniq's refusal.
	 * @param string                    $support       The class that proves keep-in-step support.
	 *
	 * @return HumaniqTimeEntryUpserter The upserter.
	 */
	private function upserter(?array $answer, bool $objectsCalled, ?array $refusal=null, string $support=self::class): HumaniqTimeEntryUpserter {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->expects($objectsCalled ? $this->atLeastOnce() : $this->never())->method('find')->willReturn(self::stored());

		$dispatcher = $this->createMock(originalClassName: IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (FakeTimeEntryRequestedEvent $event) use ($answer, $refusal): void {
				$event->result      = $answer;
				$event->refusal     = $refusal;
				$this->dispatched[] = $event;
			}
		);

		return new HumaniqTimeEntryUpserter(
			objects: new OpenRegisterObjectUpserter(objectService: $objects),
			dispatcher: $dispatcher,
			eventClass: FakeTimeEntryRequestedEvent::class,
			supportClass: $support
		);
	}//end upserter()

	/**
	 * A stored object equal to every payload of these tests.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity The entity.
	 */
	private static function stored(): \OCA\OpenRegister\Db\ObjectEntity {
		$entity = new \OCA\OpenRegister\Db\ObjectEntity();
		$entity->setObject(array_diff_key(self::entry(), ['@self' => true]) + ['sourceStatus' => 'removed-in-tempo']);
		return $entity;
	}//end stored()

	/**
	 * A mapped Tempo worklog, as TempoWorklogMapper writes it.
	 *
	 * @return array<string, mixed> The payload.
	 */
	private static function entry(): array {
		return [
			'@self'            => ['id' => self::ENTRY_ID],
			'employeeId'       => 'emp-uuid',
			'date'             => '2026-12-18',
			'hours'            => 1.5,
			'description'      => null,
			'origin'           => 'migration',
			'billable'         => false,
			'projectId'        => null,
			'allocationKey'    => null,
			'domainObjectType' => 'dossiq:case',
			'domainObjectRef'  => 'case-uuid',
		];
	}//end entry()
}//end class
