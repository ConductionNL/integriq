<?php

/**
 * Unit tests for SeededSourceCleanup, the repair step and the occ command around it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Source
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Source;

use OCA\Integriq\Command\CleanSeededSources as CleanSeededSourcesCommand;
use OCA\Integriq\Repair\CleanSeededSources;
use OCA\Integriq\Service\Source\SeededSourceCleanup;
use OCA\Integriq\Service\Source\SeededSourceSweep;
use OCA\Integriq\Service\Source\SeededSourceSlugs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Removed, kept when referenced, kept when touched, and a dry run that removes nothing.
 */
class SeededSourceCleanupTest extends TestCase {

	/**
	 * OpenRegister's object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objects;

	/**
	 * The objects per schema the mocked findAll answers with.
	 *
	 * @var array<string,list<array<string,mixed>>>
	 */
	private array $store = [];

	/**
	 * The uuids deleteObject was called with.
	 *
	 * @var list<string>
	 */
	private array $deleted = [];

	/**
	 * Wire a findAll that filters the store by schema and property, and a deleteObject that records.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store   = [
			'source'          => [
				$this->source(slug: 'twilio-sms', uuid: 'uuid-twilio'),
				$this->source(slug: 'deepl', uuid: 'uuid-deepl'),
				$this->source(slug: 'my-own-api', uuid: 'uuid-own'),
			],
			'call_log'        => [],
			'synchronization' => [],
			'flow'            => [],
			'endpoint'        => [],
			'mapping'         => [],
		];
		$this->objects = $this->createMock(type: ObjectService::class);
		$this->objects->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				$filters = $config['filters'];
				$rows    = $this->store[$filters['schema']];
				unset($filters['register'], $filters['schema']);
				foreach ($filters as $field => $value) {
					$rows = array_values(array_filter($rows, static fn (array $row): bool => ($row[$field] ?? null) === $value));
				}

				return ['results' => $rows];
			}
		);
		$this->objects->method('deleteObject')->willReturnCallback(
			function (ObjectDeletion $deletion): bool {
				$this->deleted[] = $deletion->uuid;
				return true;
			}
		);
	}//end setUp()

	/**
	 * A seeded source as the register import left it: disabled and never saved since.
	 *
	 * @param string $slug The slug.
	 * @param string $uuid The uuid.
	 *
	 * @return array<string,mixed>
	 */
	private function source(string $slug, string $uuid): array {
		return [
			'id'        => $uuid,
			'uuid'      => $uuid,
			'slug'      => $slug,
			'name'      => ucfirst($slug),
			'isEnabled' => false,
			'@self'     => ['id' => $uuid, 'created' => '2026-12-01T10:00:00+00:00', 'updated' => '2026-12-01T10:00:00+00:00'],
		];
	}//end source()

	/**
	 * The service over the mocked store, with twilio-sms and deepl as the seeded slugs.
	 *
	 * @param LoggerInterface|null $logger The logger, a mock when null.
	 *
	 * @return SeededSourceCleanup
	 */
	private function cleanup(?LoggerInterface $logger = null): SeededSourceCleanup {
		$container = $this->createMock(type: ContainerInterface::class);
		$container->method('get')->willReturn($this->objects);
		$seeded = $this->createMock(type: SeededSourceSlugs::class);
		$seeded->method('slugs')->willReturn(['deepl', 'twilio-sms']);

		$logger ??= $this->createMock(type: LoggerInterface::class);

		return new SeededSourceCleanup(sweep: new SeededSourceSweep(container: $container, seeded: $seeded, logger: $logger));
	}//end cleanup()

	/**
	 * Untouched seeded sources are removed and logged; a source an administrator made is never looked at.
	 *
	 * @return void
	 */
	public function testUntouchedSeededSourcesAreRemoved(): void {
		$logger = $this->createMock(type: LoggerInterface::class);
		$logger->expects($this->exactly(count: 2))->method('info')->with($this->stringStartsWith(prefix: '[integriq] removed untouched seeded source '));

		$report = $this->cleanup(logger: $logger)->run(apply: true);

		$this->assertTrue(condition: $report['complete']);
		$this->assertSame(expected: ['uuid-twilio', 'uuid-deepl'], actual: $this->deleted);
		$this->assertSame(expected: 2, actual: $report['removed']);
		$this->assertSame(expected: 0, actual: $report['failed']);
		$this->assertSame(expected: [], actual: $report['kept']);
	}//end testUntouchedSeededSourcesAreRemoved()

	/**
	 * A source a synchronization, flow, endpoint or mapping names stays, whichever of its ids it uses.
	 *
	 * @return void
	 */
	public function testAReferencedSourceIsKept(): void {
		$this->store['synchronization'][] = ['sourceId' => 'uuid-twilio'];
		$this->store['flow'][]            = ['nodes' => [['config' => ['source' => 'deepl']]]];

		$report = $this->cleanup()->run(apply: true);

		$this->assertSame(expected: [], actual: $this->deleted);
		$this->assertSame(
			expected: [['slug' => 'twilio-sms', 'reason' => 'referenced'], ['slug' => 'deepl', 'reason' => 'referenced']],
			actual: $report['kept']
		);
	}//end testAReferencedSourceIsKept()

	/**
	 * A source that was enabled, called or saved after seeding stays, with that reason.
	 *
	 * @return void
	 */
	public function testATouchedSourceIsKept(): void {
		$this->store['source'][0]['@self']['updated'] = '2026-12-02T09:00:00+00:00';
		$this->store['source'][1]['isEnabled']        = true;
		$this->store['source'][]                      = $this->source(slug: 'deepl', uuid: 'uuid-deepl-2');
		$this->store['call_log'][]                    = ['sourceId' => 'uuid-deepl-2'];

		$report = $this->cleanup()->run(apply: true);

		$this->assertSame(expected: [], actual: $this->deleted);
		$this->assertSame(
			expected: [['slug' => 'twilio-sms', 'reason' => 'edited'], ['slug' => 'deepl', 'reason' => 'enabled'], ['slug' => 'deepl', 'reason' => 'called']],
			actual: $report['kept']
		);
	}//end testATouchedSourceIsKept()

	/**
	 * A dry run lists the candidates and removes nothing.
	 *
	 * @return void
	 */
	public function testADryRunRemovesNothing(): void {
		$report = $this->cleanup()->run(apply: false);

		$this->assertSame(expected: [], actual: $this->deleted);
		$this->assertSame(expected: ['twilio-sms', 'deepl'], actual: array_column($report['candidates'], 'slug'));
		$this->assertSame(expected: 0, actual: $report['removed']);
	}//end testADryRunRemovesNothing()

	/**
	 * A read that fails stops the clean-up before it removes anything.
	 *
	 * @return void
	 */
	public function testAFailedReadRemovesNothing(): void {
		$objects = $this->createMock(type: ObjectService::class);
		$objects->method('findAll')->willThrowException(new RuntimeException('database gone'));
		$objects->expects($this->never())->method('deleteObject');
		$this->objects = $objects;

		$report = $this->cleanup()->run(apply: true);

		$this->assertFalse(condition: $report['complete']);
		$this->assertSame(expected: [], actual: $report['candidates']);
	}//end testAFailedReadRemovesNothing()

	/**
	 * A failing call-log lookup counts as called, so the source stays.
	 *
	 * @return void
	 */
	public function testAFailingCallLogLookupKeepsTheSource(): void {
		$objects = $this->createMock(type: ObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				if ($config['filters']['schema'] === 'call_log') {
					throw new RuntimeException('no call log');
				}

				return ['results' => $this->store[$config['filters']['schema']]];
			}
		);
		$objects->expects($this->never())->method('deleteObject');
		$this->objects = $objects;

		$report = $this->cleanup()->run(apply: true);

		$this->assertSame(expected: ['called', 'called'], actual: array_column($report['kept'], 'reason'));
	}//end testAFailingCallLogLookupKeepsTheSource()

	/**
	 * An app config double that keeps booleans in memory.
	 *
	 * @param array<string,bool> $values The stored values, shared by reference.
	 *
	 * @return IAppConfig
	 */
	private function appConfig(array &$values): IAppConfig {
		$config = $this->createMock(type: IAppConfig::class);
		$config->method('getValueBool')->willReturnCallback(
			static function (string $app, string $key, bool $default = false) use (&$values): bool {
				return $values[$key] ?? $default;
			}
		);
		$config->method('setValueBool')->willReturnCallback(
			static function (string $app, string $key, bool $value) use (&$values): bool {
				$values[$key] = $value;
				return true;
			}
		);

		return $config;
	}//end appConfig()

	/**
	 * The repair step removes for real, names each removed source and records that it ran.
	 *
	 * @return void
	 */
	public function testTheRepairStepRemovesAndReports(): void {
		$values = [];
		$output = $this->createMock(type: IOutput::class);
		$output->expects($this->exactly(count: 2))->method('info')->with($this->stringStartsWith(prefix: 'Integriq: removing untouched seeded source '));

		(new CleanSeededSources(cleanup: $this->cleanup(), appConfig: $this->appConfig(values: $values)))->run(output: $output);

		$this->assertSame(expected: ['uuid-twilio', 'uuid-deepl'], actual: $this->deleted);
		$this->assertSame(expected: [CleanSeededSources::MARKER_KEY => true], actual: $values);
	}//end testTheRepairStepRemovesAndReports()

	/**
	 * A source an administrator instantiates from a template after the clean-up ran stays on the next repair,
	 * although it looks exactly like an untouched seed.
	 *
	 * @return void
	 */
	public function testASourceInstantiatedAfterTheCleanUpSurvivesTheNextRepair(): void {
		$values = [];
		$repair = new CleanSeededSources(cleanup: $this->cleanup(), appConfig: $this->appConfig(values: $values));
		$repair->run(output: $this->createMock(type: IOutput::class));
		$this->deleted = [];

		$this->store['source'] = [$this->source(slug: 'deepl', uuid: 'uuid-instantiated')];
		$repair->run(output: $this->createMock(type: IOutput::class));

		$this->assertSame(expected: [], actual: $this->deleted);
	}//end testASourceInstantiatedAfterTheCleanUpSurvivesTheNextRepair()

	/**
	 * A run that could not read OpenRegister removes nothing and leaves the marker unset, so the next upgrade tries again.
	 *
	 * @return void
	 */
	public function testAnIncompleteRunLeavesTheMarkerUnset(): void {
		$values  = [];
		$objects = $this->createMock(type: ObjectService::class);
		$objects->method('findAll')->willThrowException(new RuntimeException(message: 'database gone'));
		$this->objects = $objects;

		$repair = new CleanSeededSources(cleanup: $this->cleanup(), appConfig: $this->appConfig(values: $values));
		$repair->run(output: $this->createMock(type: IOutput::class));

		$this->assertSame(expected: [], actual: $values);
	}//end testAnIncompleteRunLeavesTheMarkerUnset()

	/**
	 * A full page of a referring schema counts as an incomplete read: a reference past it could be missed, so nothing is removed.
	 *
	 * @return void
	 */
	public function testAFullPageIsAnIncompleteRead(): void {
		$this->store['mapping'] = array_fill(start_index: 0, count: 10000, value: ['name' => 'filler']);

		$report = $this->cleanup()->run(apply: true);

		$this->assertFalse(condition: $report['complete']);
		$this->assertSame(expected: [], actual: $this->deleted);
	}//end testAFullPageIsAnIncompleteRead()

	/**
	 * The occ command with --dry-run prints what it would remove and what it keeps, and removes nothing.
	 *
	 * @return void
	 */
	public function testTheCommandDryRunListsAndRemovesNothing(): void {
		$this->store['endpoint'][] = ['source' => 'uuid-deepl'];
		$values = [];
		$tester = new CommandTester(new CleanSeededSourcesCommand(cleanup: $this->cleanup(), appConfig: $this->appConfig(values: $values)));

		$exit = $tester->execute(['--dry-run' => true]);

		$this->assertSame(expected: 0, actual: $exit);
		$this->assertSame(expected: [], actual: $this->deleted);
		$display = $tester->getDisplay();
		$this->assertStringContainsString(needle: 'keep    deepl (referenced)', haystack: $display);
		$this->assertStringContainsString(needle: 'would remove twilio-sms (Twilio-sms)', haystack: $display);
		$this->assertStringContainsString(needle: 'Dry run: 1 source(s) would be removed, 1 kept.', haystack: $display);
	}//end testTheCommandDryRunListsAndRemovesNothing()

	/**
	 * Without --apply the occ command only lists, whatever the marker says.
	 *
	 * @return void
	 */
	public function testTheCommandListsByDefault(): void {
		$values = [];
		$tester = new CommandTester(new CleanSeededSourcesCommand(cleanup: $this->cleanup(), appConfig: $this->appConfig(values: $values)));

		$this->assertSame(expected: 0, actual: $tester->execute([]));
		$this->assertSame(expected: [], actual: $this->deleted);
		$this->assertStringContainsString(needle: 'Dry run: 2 source(s) would be removed, 0 kept.', haystack: $tester->getDisplay());
	}//end testTheCommandListsByDefault()

	/**
	 * With --apply, before the upgrade clean-up ran, the occ command removes, and fails when a removal fails.
	 *
	 * @return void
	 */
	public function testTheCommandRemovesWithApplyAndFailsOnAFailedRemoval(): void {
		$values = [];
		$tester = new CommandTester(new CleanSeededSourcesCommand(cleanup: $this->cleanup(), appConfig: $this->appConfig(values: $values)));
		$this->assertSame(expected: 0, actual: $tester->execute(['--apply' => true]));
		$this->assertStringContainsString(needle: 'Removed 2 source(s), 0 failed, 0 kept.', haystack: $tester->getDisplay());

		$objects = $this->createMock(type: ObjectService::class);
		$objects->method('findAll')->willReturnCallback(fn (array $config = []): array => ['results' => $this->store[$config['filters']['schema']]]);
		$objects->method('deleteObject')->willThrowException(new RuntimeException('locked'));
		$this->objects = $objects;
		$tester        = new CommandTester(new CleanSeededSourcesCommand(cleanup: $this->cleanup(), appConfig: $this->appConfig(values: $values)));

		$this->assertSame(expected: 1, actual: $tester->execute(['--apply' => true]));
		$this->assertStringContainsString(needle: 'Removed 0 source(s), 2 failed, 0 kept.', haystack: $tester->getDisplay());
	}//end testTheCommandRemovesWithApplyAndFailsOnAFailedRemoval()

	/**
	 * After the upgrade clean-up ran, --apply is refused, so a source instantiated from a template stays; --force overrides.
	 *
	 * @return void
	 */
	public function testTheCommandRefusesToRemoveAfterTheCleanUpRan(): void {
		$values = [SeededSourceCleanup::MARKER_KEY => true];
		$tester = new CommandTester(new CleanSeededSourcesCommand(cleanup: $this->cleanup(), appConfig: $this->appConfig(values: $values)));

		$this->assertSame(expected: 1, actual: $tester->execute(['--apply' => true]));
		$this->assertSame(expected: [], actual: $this->deleted);
		$this->assertStringContainsString(needle: 'The upgrade clean-up already ran', haystack: $tester->getDisplay());

		$this->assertSame(expected: 0, actual: $tester->execute(['--apply' => true, '--force' => true]));
		$this->assertSame(expected: ['uuid-twilio', 'uuid-deepl'], actual: $this->deleted);
	}//end testTheCommandRefusesToRemoveAfterTheCleanUpRan()
}//end class
