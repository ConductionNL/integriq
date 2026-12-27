<?php

/**
 * Unit tests for the mapping lookup, its allowlist and the runtime function.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-mapping-formats-and-lookups/specs/mapping-and-search/spec.md#requirement-a-mapping-can-look-up-a-value-in-an-allowed-register-schema-req-mfl-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Twig;

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\MappingServiceInterface;
use OCA\Integriq\Service\SourceMappingServiceInterface;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\Integriq\Service\LookupAllowlist;
use OCA\Integriq\Service\MappingLookup;
use OCA\Integriq\Twig\MappingListRuntime;
use OCA\Integriq\Twig\MappingRuntime;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A lookup reads one allowed schema, refuses the rest, and does not pick between two matches.
 */
#[CoversClass(MappingLookup::class)]
#[CoversClass(LookupAllowlist::class)]
#[UsesClass(MappingRuntime::class)]
#[CoversClass(MappingListRuntime::class)]
class MappingLookupTest extends TestCase {

	/**
	 * The queries that reached OpenRegister.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $queries = [];

	/**
	 * The stored app config.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * Logged warnings.
	 *
	 * @var list<string>
	 */
	private array $logged = [];

	/**
	 * An allowlist over in-memory app config.
	 *
	 * @return LookupAllowlist
	 */
	private function allowlist(): LookupAllowlist {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => ($this->config[$key] ?? $default));
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		return new LookupAllowlist(appConfig: $appConfig, logger: $this->createMock(LoggerInterface::class));
	}//end allowlist()

	/**
	 * The lookup over a register holding the given gemeenten.
	 *
	 * @param list<array<string, mixed>> $gemeenten The objects.
	 *
	 * @return MappingLookup
	 */
	private function lookup(array $gemeenten): MappingLookup {
		$allowlist = $this->allowlist();
		$allowlist->add(schema: 'codelijsten/gemeenten', principal: 'admin');

		$openRegister = $this->createMock(ObjectService::class);
		$openRegister->method('findAll')->willReturnCallback(
			function (array $config = [], bool $_rbac = true, bool $_multitenancy = true) use ($gemeenten): array {
				$this->queries[] = ['config' => $config, 'rbac' => $_rbac];
				$filters = $config['filters'];
				unset($filters['register'], $filters['schema']);
				$results = [];
				foreach ($gemeenten as $gemeente) {
					if (array_intersect_assoc($filters, $gemeente) === $filters) {
						$entity = new ObjectEntity();
						$entity->setObject($gemeente);
						$results[] = $entity;
					}
				}

				return ['results' => array_slice($results, 0, $config['limit'])];
			}
		);
		$objects = $this->createMock(SourceMappingServiceInterface::class);
		$objects->method('getOpenRegisters')->willReturn($openRegister);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->logged[] = $message;
		});

		return new MappingLookup(allowlist: $allowlist, objectService: $objects, logger: $logger);
	}//end lookup()

	/**
	 * A gemeentecode becomes a name; an unknown code is the default; the answer is cached.
	 *
	 * @return void
	 */
	public function testACodeBecomesItsName(): void {
		$lookup = $this->lookup(gemeenten: [['code' => '0363', 'naam' => 'Amsterdam', 'provincie' => ['naam' => 'Noord-Holland']], ['code' => '0599', 'naam' => 'Rotterdam']]);

		self::assertSame('Amsterdam', $lookup->lookup(schema: 'codelijsten/gemeenten', filters: ['code' => '0363'], field: 'naam', default: ''));
		self::assertSame('Amsterdam', $lookup->lookup(schema: 'codelijsten/gemeenten', filters: ['code' => '0363'], field: 'naam', default: ''));
		self::assertSame('Noord-Holland', $lookup->lookup(schema: 'codelijsten/gemeenten', filters: ['code' => '0363'], field: 'provincie.naam'));
		self::assertSame('onbekend', $lookup->lookup(schema: 'codelijsten/gemeenten', filters: ['code' => '9999'], field: 'naam', default: 'onbekend'));

		self::assertCount(2, $this->queries, 'one query per distinct question');
		self::assertSame(['register' => 'codelijsten', 'schema' => 'gemeenten', 'code' => '0363'], $this->queries[0]['config']['filters']);
		self::assertSame(2, $this->queries[0]['config']['limit']);
		self::assertFalse($this->queries[0]['rbac']);
	}//end testACodeBecomesItsName()

	/**
	 * Without OpenRegister an allowed lookup fails saying so.
	 *
	 * @return void
	 */
	public function testALookupWithoutOpenRegisterFails(): void {
		$allowlist = $this->allowlist();
		$allowlist->add(schema: 'codelijsten/gemeenten', principal: 'admin');
		$objects = $this->createMock(SourceMappingServiceInterface::class);
		$objects->method('getOpenRegisters')->willReturn(null);
		$lookup = new MappingLookup(allowlist: $allowlist, objectService: $objects, logger: $this->createMock(LoggerInterface::class));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('lookup() needs OpenRegister, which is not installed.');
		$lookup->lookup(schema: 'codelijsten/gemeenten', filters: ['code' => '0363'], field: 'naam');
	}//end testALookupWithoutOpenRegisterFails()

	/**
	 * A schema off the allowlist fails naming it, and nothing is read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-a-schema-off-the-allowlist-is-refused
	 */
	public function testASchemaOffTheAllowlistIsRefused(): void {
		$lookup = $this->lookup(gemeenten: [['code' => '0363', 'naam' => 'Amsterdam']]);

		try {
			$lookup->lookup(schema: 'hr/medewerkers', filters: ['code' => '0363'], field: 'naam');
			self::fail('the lookup was not refused');
		} catch (RuntimeException $e) {
			self::assertStringContainsString('"hr/medewerkers"', $e->getMessage());
		}

		self::assertSame([], $this->queries);
	}//end testASchemaOffTheAllowlistIsRefused()

	/**
	 * Two matches give the default and a warning naming the filters.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-two-matches-do-not-pick-one
	 */
	public function testTwoMatchesDoNotPickOne(): void {
		$lookup = $this->lookup(gemeenten: [['code' => '0363', 'naam' => 'Amsterdam'], ['code' => '0363', 'naam' => 'Amsterdam (oud)']]);

		self::assertSame('', $lookup->lookup(schema: 'codelijsten/gemeenten', filters: ['code' => '0363'], field: 'naam', default: ''));
		self::assertCount(1, $lookup->warnings());
		self::assertStringContainsString('{"code":"0363"}', $lookup->warnings()[0]);
		self::assertCount(1, $this->logged);
	}//end testTwoMatchesDoNotPickOne()

	/**
	 * lookupAll() answers the field of every match, null for a row without it, and asks once.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/staff-timetable-sync/spec.md#requirement-a-new-or-departing-employee-reaches-untis-without-a-manual-step-req-hrs-001
	 */
	public function testLookupAllAnswersEveryMatch(): void {
		$lookup = $this->lookup(
			gemeenten: [['provincie' => 'NH', 'naam' => 'Amsterdam'], ['provincie' => 'ZH', 'naam' => 'Rotterdam'], ['provincie' => 'NH']]
		);

		$noordHolland = $lookup->lookupAll(schema: 'codelijsten/gemeenten', filters: ['provincie' => 'NH'], field: 'naam');
		self::assertSame(expected: ['Amsterdam', null], actual: $noordHolland);
		$askedAgain = $lookup->lookupAll(schema: 'codelijsten/gemeenten', filters: ['provincie' => 'NH'], field: 'naam');
		self::assertSame(expected: $noordHolland, actual: $askedAgain);
		self::assertSame(expected: [], actual: $lookup->lookupAll(schema: 'codelijsten/gemeenten', filters: ['provincie' => 'GR'], field: 'naam'));

		self::assertCount(expectedCount: 2, haystack: $this->queries, message: 'one query per distinct question');
		self::assertSame(expected: (MappingLookup::MAX_ALL + 1), actual: $this->queries[0]['config']['limit']);
		self::assertFalse(condition: $this->queries[0]['rbac']);
		self::assertSame(expected: [], actual: $lookup->warnings());
	}//end testLookupAllAnswersEveryMatch()

	/**
	 * More matches than the limit refuse the answer instead of returning a cut list.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/staff-timetable-sync/spec.md#requirement-a-nightly-run-repairs-drift-without-making-teachers-inactive-on-a-partial-read-req-hrs-004
	 */
	public function testLookupAllRefusesAPartialList(): void {
		$lookup = $this->lookup(
			gemeenten: [['provincie' => 'NH', 'naam' => 'Amsterdam'], ['provincie' => 'NH', 'naam' => 'Haarlem'], ['provincie' => 'NH', 'naam' => 'Zaanstad']]
		);

		$all = $lookup->lookupAll(schema: 'codelijsten/gemeenten', filters: ['provincie' => 'NH'], field: 'naam', limit: 3);
		self::assertCount(expectedCount: 3, haystack: $all);

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'found more than 2 objects');
		$lookup->lookupAll(schema: 'codelijsten/gemeenten', filters: ['provincie' => 'NH'], field: 'naam', limit: 2);
	}//end testLookupAllRefusesAPartialList()

	/**
	 * lookupAll() keeps the allowlist and the single-value filter rule of lookup().
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-mapping-formats-and-lookups/specs/mapping-and-search/spec.md#requirement-a-mapping-can-look-up-a-value-in-an-allowed-register-schema-req-mfl-004
	 */
	public function testLookupAllKeepsTheGuards(): void {
		$lookup = $this->lookup(gemeenten: [['code' => '0363', 'naam' => 'Amsterdam']]);

		try {
			$lookup->lookupAll(schema: 'hr/medewerkers', filters: [], field: 'naam');
			self::fail(message: 'the lookup was not refused');
		} catch (RuntimeException $e) {
			self::assertStringContainsString(needle: 'lookupAll() may not read "hr/medewerkers"', haystack: $e->getMessage());
		}

		try {
			$lookup->lookupAll(schema: 'codelijsten/gemeenten', filters: ['code' => ['$ne' => '']], field: 'naam');
			self::fail(message: 'the nested filter was not refused');
		} catch (RuntimeException $e) {
			self::assertStringContainsString(needle: 'the filter "code" must be a single value', haystack: $e->getMessage());
		}

		self::assertSame(expected: [], actual: $this->queries);
	}//end testLookupAllKeepsTheGuards()

	/**
	 * The list runtime refuses without a lookup service, and passes the question through with one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/staff-timetable-sync/spec.md#requirement-a-new-or-departing-employee-reaches-untis-without-a-manual-step-req-hrs-001
	 */
	public function testTheListRuntimeRefusesWithoutTheService(): void {
		$runtime = new MappingListRuntime(lookup: $this->lookup(gemeenten: [['code' => '0363', 'naam' => 'Amsterdam']]));
		self::assertSame(expected: ['Amsterdam'], actual: $runtime->lookupAll(schema: 'codelijsten/gemeenten', filters: ['code' => '0363'], field: 'naam'));

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'lookupAll() may not read "codelijsten/gemeenten": lookups are not available here.');
		(new MappingListRuntime())->lookupAll(schema: 'codelijsten/gemeenten', filters: [], field: 'naam');
	}//end testTheListRuntimeRefusesWithoutTheService()

	/**
	 * A filter that is not a single value is refused before anything is read.
	 *
	 * @return void
	 */
	public function testANestedFilterIsRefused(): void {
		$lookup = $this->lookup(gemeenten: []);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('the filter "code" must be a single value');
		$lookup->lookup(schema: 'codelijsten/gemeenten', filters: ['code' => ['$ne' => '']], field: 'naam');
	}//end testANestedFilterIsRefused()

	/**
	 * The allowlist takes one exact register/schema, records who added it, and refuses patterns.
	 *
	 * @return void
	 */
	public function testTheAllowlistRecordsWhoAddedASchema(): void {
		$allowlist = $this->allowlist();

		self::assertSame(['added' => true, 'reason' => ''], $allowlist->add(schema: ' codelijsten/gemeenten ', principal: 'admin'));
		self::assertFalse($allowlist->add(schema: 'codelijsten/gemeenten', principal: 'admin')['added']);
		self::assertFalse($allowlist->add(schema: 'codelijsten/*', principal: 'admin')['added']);
		self::assertFalse($allowlist->add(schema: 'gemeenten', principal: 'admin')['added']);
		self::assertFalse($allowlist->add(schema: 'codelijsten/landen', principal: ' ')['added']);

		$entries = $allowlist->entries();
		self::assertSame(['codelijsten/gemeenten'], array_keys($entries));
		self::assertSame('admin', $entries['codelijsten/gemeenten']['addedBy']);
		self::assertNotSame('', $entries['codelijsten/gemeenten']['addedAt']);
		self::assertTrue($allowlist->allows(schema: 'codelijsten/gemeenten'));
		self::assertFalse($allowlist->allows(schema: 'Codelijsten/gemeenten'));

		self::assertTrue($allowlist->remove(schema: 'codelijsten/gemeenten'));
		self::assertFalse($allowlist->remove(schema: 'codelijsten/gemeenten'));
		self::assertSame([], $allowlist->entries());

		$this->config[LookupAllowlist::CONFIG_KEY] = '{broken';
		self::assertSame([], $allowlist->entries());
	}//end testTheAllowlistRecordsWhoAddedASchema()

	/**
	 * The runtime function delegates, and refuses when it has no lookup.
	 *
	 * @return void
	 */
	public function testTheRuntimeFunction(): void {
		$args = [
			'mappingService' => $this->createMock(MappingServiceInterface::class),
			'callService' => $this->createMock(CallServiceInterface::class),
			'fileService' => $this->createMock(FileService::class),
			'objectService' => $this->createMock(SourceMappingServiceInterface::class),
			'synchronizationContractService' => $this->createMock(SynchronizationContractServiceInterface::class),
		];

		$runtime = new MappingRuntime(...$args, lookup: $this->lookup(gemeenten: [['code' => '0363', 'naam' => 'Amsterdam']]));
		self::assertSame('Amsterdam', $runtime->lookup(schema: 'codelijsten/gemeenten', filters: ['code' => '0363'], field: 'naam', default: ''));

		$this->expectException(RuntimeException::class);
		(new MappingRuntime(...$args))->lookup(schema: 'codelijsten/gemeenten', filters: [], field: 'naam');
	}//end testTheRuntimeFunction()
}//end class
