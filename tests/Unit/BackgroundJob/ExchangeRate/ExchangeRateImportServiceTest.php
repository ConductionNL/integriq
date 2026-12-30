<?php

/**
 * Unit tests for ExchangeRateImportService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\BackgroundJob\ExchangeRate
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-21-sources-ecb-exchange-rates/specs/exchange-rate-source/spec.md#requirement-the-ecb-reference-rates-are-stored-every-working-day-req-fx-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\BackgroundJob\ExchangeRate;

use OCA\Integriq\BackgroundJob\ExchangeRate\EcbReferenceRateParser;
use OCA\Integriq\BackgroundJob\ExchangeRate\ExchangeRateImportService;
use OCA\Integriq\Service\EventServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Runs the import against an in-memory object store and an HTTP client that
 * answers with the stored ECB files under tests/fixtures/ecb/. No network.
 *
 * @spec openspec/changes/archive/2026-11-21-sources-ecb-exchange-rates/specs/exchange-rate-source/spec.md#requirement-the-ecb-reference-rates-are-stored-every-working-day-req-fx-001
 */
class ExchangeRateImportServiceTest extends TestCase {

	/**
	 * Directory of the stored ECB files.
	 *
	 * @var string
	 */
	private const FIXTURES = __DIR__ . '/../../../fixtures/ecb/';

	/**
	 * Daily file URL of the seeded source.
	 *
	 * @var string
	 */
	private const DAILY = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';

	/**
	 * History file URL of the seeded source.
	 *
	 * @var string
	 */
	private const HISTORY = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist-90d.xml';

	/**
	 * Stored exchange_rate rows.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $rows = [];

	/**
	 * Every save call, with its register, schema and rbac flag.
	 *
	 * @var list<array{register: ?string, schema: ?string, rbac: bool}>
	 */
	private array $saves = [];

	/**
	 * Emitted CloudEvents.
	 *
	 * @var list<array{type: string, subject: ?string, data: array}>
	 */
	private array $events = [];

	/**
	 * URLs the HTTP client was asked for.
	 *
	 * @var list<string>
	 */
	private array $fetched = [];

	/**
	 * The seeded source object, or null when it is missing.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $source = null;

	/**
	 * When true, find() answers null instead of the source.
	 *
	 * @var bool
	 */
	private bool $findAnswersNull = false;

	/**
	 * When set, the HTTP client throws this instead of answering.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $clientFailure = null;

	/**
	 * When set, emitting the CloudEvent throws this.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $emitFailure = null;

	/**
	 * Seed the source as the register fragment ships it.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$fragment = json_decode(
			(string)file_get_contents(__DIR__ . '/../../../../lib/Settings/register.d/ecb-exchange-rates-source.json'),
			true
		);
		$this->source = $fragment['components']['objects'][0];

	}//end setUp()

	/**
	 * Build the service on the in-memory store and the fixture-backed client.
	 *
	 * @param int                  $status HTTP status the client answers with.
	 * @param LoggerInterface|null $logger The logger, a NullLogger when null.
	 *
	 * @return ExchangeRateImportService
	 */
	private function makeService(int $status = 200, ?LoggerInterface $logger = null): ExchangeRateImportService {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			function ($id) {
				if ($this->findAnswersNull === true) {
					return null;
				}

				if ($this->source === null || $id !== ExchangeRateImportService::SOURCE_SLUG) {
					throw new DoesNotExistException('not found');
				}

				$entity = new ObjectEntity();
				$entity->setObject($this->source);
				return $entity;
			}
		);
		$objectService->method('findAll')->willReturnCallback(
			function (array $config = []) {
				$filters = ($config['filters'] ?? []);
				$results = [];
				foreach ($this->rows as $row) {
					if (isset($filters['rateDate']) === true && $row['rateDate'] !== $filters['rateDate']) {
						continue;
					}

					if (isset($filters['source']) === true && $row['source'] !== $filters['source']) {
						continue;
					}

					$entity = new ObjectEntity();
					$entity->setObject($row);
					$results[] = $entity;
				}

				return ['results' => $results];
			}
		);
		$objectService->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->rows[]  = $object;
				$this->saves[] = ['register' => $register, 'schema' => $schema, 'rbac' => $_rbac];
				$entity = new ObjectEntity();
				$entity->setObject($object);
				return $entity;
			}
		);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(
			function (string $uri) use ($status) {
				$this->fetched[] = $uri;
				if ($this->clientFailure !== null) {
					throw $this->clientFailure;
				}

				$file     = ($uri === self::HISTORY) ? 'eurofxref-hist-90d.xml' : 'eurofxref-daily.xml';
				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn($status);
				$response->method('getBody')->willReturn((string)file_get_contents(self::FIXTURES . $file));
				return $response;
			}
		);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$eventService = $this->createMock(EventServiceInterface::class);
		$eventService->method('emitCloudEvent')->willReturnCallback(
			function (string $type, string $source, ?string $subject, array $data) {
				if ($this->emitFailure !== null) {
					throw $this->emitFailure;
				}

				$this->events[] = ['type' => $type, 'subject' => $subject, 'data' => $data];
				return [];
			}
		);

		return new ExchangeRateImportService(
			$objectService,
			$clientService,
			new EcbReferenceRateParser(),
			$eventService,
			($logger ?? new NullLogger())
		);

	}//end makeService()

	/**
	 * Store one day of rates directly, as an earlier run would have.
	 *
	 * @return void
	 */
	private function seedDailyRates(): void {
		$this->makeService()->storeRates(
			(new EcbReferenceRateParser())->parse((string)file_get_contents(self::FIXTURES . 'eurofxref-daily.xml'))
		);
		$this->events  = [];
		$this->saves   = [];
		$this->fetched = [];

	}//end seedDailyRates()

	/**
	 * The rates are stored once, under one organisation, and every signed-in account reads them: the read
	 * rule carries the crossOrganisation marker (openregister rbac-cross-organisation-is-explicit), so a
	 * caller in another organisation still finds the rate. Writes stay with the admin group.
	 *
	 * @return void
	 */
	public function testEverySignedInAccountReadsTheRatesInEveryOrganisation(): void {
		$fragment = json_decode(
			json: (string) file_get_contents(filename: __DIR__ . '/../../../../lib/Settings/register.d/ecb-exchange-rates-source.json'),
			associative: true
		);

		$this->assertSame(
			expected: [
				'create' => [],
				'read'   => [['group' => 'authenticated', 'crossOrganisation' => true]],
				'update' => [],
				'delete' => [],
			],
			actual: $fragment['components']['schemas']['exchange_rate']['authorization']
		);

	}//end testEverySignedInAccountReadsTheRatesInEveryOrganisation()

	/**
	 * Scenario "the daily run stores Friday's rates": two runs, one rate per
	 * currency for the date and one published event.
	 *
	 * @spec openspec/specs/exchange-rate-source/spec.md#scenario-the-daily-run-stores-fridays-rates
	 *
	 * @return void
	 */
	public function testTwoDailyRunsStoreEachCurrencyOnce(): void {
		$this->seedDailyRates();
		$this->rows = array_values(array_filter($this->rows, static fn (array $row): bool => $row['currency'] !== 'USD'));

		$first  = $this->makeService()->importFromSource();
		$second = $this->makeService()->importFromSource();

		$this->assertSame([self::DAILY, self::DAILY], $this->fetched);
		$this->assertSame(['status' => 'stored', 'stored' => 1, 'dates' => []], $first);
		$this->assertSame(['status' => 'stored', 'stored' => 0, 'dates' => []], $second);
		$this->assertCount(29, $this->rows);
		$this->assertSame([], $this->events, 'Completing a date already announced emits nothing.');

	}//end testTwoDailyRunsStoreEachCurrencyOnce()

	/**
	 * A new date is stored as exchange_rate objects in register integriq, in
	 * system context, and announced once: two runs, 29 rates for the date and one event naming it.
	 *
	 * @spec openspec/specs/exchange-rate-source/spec.md#scenario-the-daily-run-stores-fridays-rates
	 *
	 * @return void
	 */
	public function testNewDateIsStoredAndAnnouncedOnce(): void {
		$this->seedDailyRates();
		$this->rows = [['baseCurrency' => 'EUR', 'currency' => 'USD', 'rateDate' => '2026-10-29', 'rate' => 1.1, 'source' => 'ecb']];

		$result = $this->makeService()->importFromSource();
		$this->makeService()->importFromSource();

		$this->assertSame(['2026-10-30'], $result['dates']);
		$this->assertSame(29, $result['stored']);
		$this->assertCount(30, $this->rows);
		$this->assertCount(1, $this->events);
		$this->assertSame('nl.conduction.fx.rates.published', $this->events[0]['type']);
		$this->assertSame('2026-10-30', $this->events[0]['data']['rateDate']);
		$this->assertSame('ecb', $this->events[0]['data']['source']);
		$this->assertContains('USD', $this->events[0]['data']['currencies']);
		$this->assertCount(29, $this->events[0]['data']['currencies']);

		$usd = array_values(array_filter($this->rows, static fn (array $row): bool => $row['currency'] === 'USD' && $row['rateDate'] === '2026-10-30'));
		$this->assertSame(
			[['baseCurrency' => 'EUR', 'currency' => 'USD', 'rateDate' => '2026-10-30', 'rate' => 1.1172, 'source' => 'ecb']],
			$usd
		);
		foreach ($this->saves as $save) {
			$this->assertSame(['register' => 'integriq', 'schema' => 'exchange_rate', 'rbac' => false], $save);
		}

	}//end testNewDateIsStoredAndAnnouncedOnce()

	/**
	 * The first run against an empty store reads the history file.
	 *
	 * @return void
	 */
	public function testFirstRunFillsFromTheHistoryFile(): void {
		$result = $this->makeService()->importFromSource();

		$this->assertSame([self::HISTORY], $this->fetched);
		$this->assertSame(['2026-10-30', '2026-10-29', '2026-10-28'], $result['dates']);
		$this->assertSame(87, $result['stored']);
		$this->assertCount(3, $this->events);

		$this->makeService()->importFromSource();
		$this->assertSame([self::HISTORY, self::DAILY], $this->fetched, 'Later runs read the daily file.');
		$this->assertCount(87, $this->rows);

	}//end testFirstRunFillsFromTheHistoryFile()

	/**
	 * A disabled or missing source fetches nothing.
	 *
	 * @return void
	 */
	public function testDisabledOrMissingSourceIsSkipped(): void {
		$this->source['isEnabled'] = false;
		$this->assertSame(['status' => 'skipped', 'stored' => 0, 'dates' => []], $this->makeService()->importFromSource());

		$this->source = null;
		$this->assertSame(['status' => 'skipped', 'stored' => 0, 'dates' => []], $this->makeService()->importFromSource());

		$this->assertSame([], $this->fetched);
		$this->assertSame([], $this->rows);

	}//end testDisabledOrMissingSourceIsSkipped()

	/**
	 * A failed fetch throws and keeps the stored rates.
	 *
	 * @return void
	 */
	public function testFailedFetchKeepsStoredRates(): void {
		$this->seedDailyRates();
		$before = $this->rows;

		try {
			$this->makeService(503)->importFromSource();
			$this->fail('A 503 must not pass as an empty file.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString('HTTP 503', $exception->getMessage());
		}

		$this->assertSame($before, $this->rows);
		$this->assertSame([], $this->events);

	}//end testFailedFetchKeepsStoredRates()
	/**
	 * A source without any location logs a warning and fetches nothing.
	 *
	 * @return void
	 */
	public function testSourceWithoutLocationIsSkippedWithAWarning(): void {
		$this->source['location'] = '';
		unset($this->source['configuration']['historyLocation']);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('[ExchangeRateImport] source ' . ExchangeRateImportService::SOURCE_SLUG . ' has no location; nothing fetched.');

		$result = $this->makeService(logger: $logger)->importFromSource();

		$this->assertSame(['status' => 'skipped', 'stored' => 0, 'dates' => []], $result);
		$this->assertSame([], $this->fetched);

	}//end testSourceWithoutLocationIsSkippedWithAWarning()

	/**
	 * A find() that answers null (rather than throwing) is a skipped run.
	 *
	 * @return void
	 */
	public function testSourceLookupAnsweringNullIsSkipped(): void {
		$this->findAnswersNull = true;

		$this->assertSame(['status' => 'skipped', 'stored' => 0, 'dates' => []], $this->makeService()->importFromSource());
		$this->assertSame([], $this->fetched);

	}//end testSourceLookupAnsweringNullIsSkipped()

	/**
	 * A transport failure is rethrown as a RuntimeException naming the URL, with the cause chained.
	 *
	 * @return void
	 */
	public function testTransportFailureIsWrappedAndNothingStored(): void {
		$this->seedDailyRates();
		$before = $this->rows;
		$cause = new \RuntimeException('connection reset');
		$this->clientFailure = $cause;

		try {
			$this->makeService()->importFromSource();
			$this->fail('A transport failure must surface.');
		} catch (RuntimeException $exception) {
			$this->assertSame('Fetching ' . self::DAILY . ' failed: connection reset', $exception->getMessage());
			$this->assertSame($cause, $exception->getPrevious());
		}

		$this->assertSame($before, $this->rows);

	}//end testTransportFailureIsWrappedAndNothingStored()

	/**
	 * A failed CloudEvent emit is logged and never undoes the stored rates.
	 *
	 * @return void
	 */
	public function testFailedEmitIsLoggedAndRatesStayStored(): void {
		$this->emitFailure = new \RuntimeException('bus down');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'[ExchangeRateImport] published event for 2026-10-30 not emitted: bus down',
			$this->callback(fn (array $context): bool => $context['exception'] === $this->emitFailure)
		);

		$result = $this->makeService(logger: $logger)->storeRates(['2026-10-30' => ['USD' => 1.1172]]);

		$this->assertSame(['stored' => 1, 'dates' => ['2026-10-30']], $result);
		$this->assertCount(1, $this->rows);
		$this->assertSame([], $this->events);

	}//end testFailedEmitIsLoggedAndRatesStayStored()
}//end class
