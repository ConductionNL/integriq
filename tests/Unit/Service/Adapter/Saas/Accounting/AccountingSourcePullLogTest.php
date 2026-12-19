<?php

/**
 * Unit tests for AccountingSourcePullLog and its use by AccountingSourcePullService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting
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

namespace OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting;

use DateTimeImmutable;
use OCA\Integriq\EventListener\ConnectionCallService;
use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourceException;
use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourcePullLog;
use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourcePullService;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenClient;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenSource;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenSourceFactory;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The cursor and the latest pulls kept on the source.
 *
 * @covers \OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourcePullLog
 * @covers \OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourcePullService
 */
final class AccountingSourcePullLogTest extends TestCase {

	/**
	 * A linked e-Boekhouden source.
	 *
	 * @return ObjectEntity
	 */
	private static function source(): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('src-eboekhouden');
		$source->setObject(
			[
				'slug'          => 'eboekhouden',
				'auth'          => 'eboekhouden-session',
				'isEnabled'     => true,
				'location'      => 'https://api.e-boekhouden.nl',
				'configuration' => ['authentication' => ['credentialId' => 'cred-1'], 'pullState' => ['cursor' => 7, 'history' => []]],
			]
		);
		return $source;
	}//end source()

	/**
	 * The pull service over the fixtures, recording through a log whose saves are captured.
	 *
	 * @param list<array<string,mixed>>      $saved What was saved.
	 * @param AccountingSourceException|null $fails What the factory throws, if anything.
	 *
	 * @return AccountingSourcePullService
	 */
	private function service(array &$saved, ?AccountingSourceException $fails=null): AccountingSourcePullService {
		$connections = $this->createMock(ConnectionCallService::class);
		$connections->method('linkedSource')->willReturn(['source' => self::source(), 'title' => 'e-Boekhouden', 'declaration' => []]);
		$factory = $this->createMock(EBoekhoudenSourceFactory::class);
		$factory->method('create')->willReturnCallback(
			static function (string $credentialId, string $administration, string $baseUrl) use ($fails): EBoekhoudenSource {
				if ($fails !== null) {
					throw $fails;
				}

				return new EBoekhoudenSource(client: new EBoekhoudenClient(transport: new FixtureTransport(), apiToken: 't'), administration: $administration);
			}
		);
		$objects = $this->createMock(ObjectService::class);
		$objects->method('saveObject')->willReturnCallback(
			static function (array $object) use (&$saved): ObjectEntity {
				$saved[] = $object;
				return new ObjectEntity();
			}
		);

		return new AccountingSourcePullService(
			connections: $connections,
			eBoekhouden: $factory,
			pullLog: new AccountingSourcePullLog(objectService: $objects, logger: $this->createMock(LoggerInterface::class))
		);
	}//end service()

	/**
	 * A page moves the cursor up and is kept first in the history; ten pulls are kept.
	 *
	 * @return void
	 */
	public function testAPullMovesTheCursorAndKeepsTenPulls(): void {
		$now  = new DateTimeImmutable('2026-12-19T06:00:00+00:00');
		$data = ['configuration' => ['pullState' => ['cursor' => 40, 'history' => array_fill(0, 10, ['outcome' => 'ok'])]]];

		$after = AccountingSourcePullLog::withPull(data: $data, entry: ['outcome' => 'ok', 'nextCursor' => 55, 'mutations' => 3], now: $now);
		$state = $after['configuration']['pullState'];
		self::assertSame(55, $state['cursor']);
		self::assertSame('2026-12-19T06:00:00+00:00', $state['lastPullAt']);
		self::assertCount(10, $state['history']);
		self::assertSame(3, $state['history'][0]['mutations']);

		$lower = AccountingSourcePullLog::withPull(data: $after, entry: ['outcome' => 'ok', 'nextCursor' => 12], now: $now);
		self::assertSame(55, $lower['configuration']['pullState']['cursor'], 'a re-pull of an older range never moves the cursor back');

		$refused = AccountingSourcePullLog::withPull(data: $after, entry: ['outcome' => 'refused', 'nextCursor' => 99], now: $now);
		self::assertSame(55, $refused['configuration']['pullState']['cursor']);

		$balances = AccountingSourcePullLog::withPull(data: $after, entry: ['outcome' => 'ok', 'nextCursor' => null], now: $now);
		self::assertSame(55, $balances['configuration']['pullState']['cursor']);
	}//end testAPullMovesTheCursorAndKeepsTenPulls()

	/**
	 * The service records a page and a refusal on the source, never the token.
	 *
	 * @return void
	 */
	public function testTheServiceRecordsEachPullOnTheSource(): void {
		$saved = [];
		$this->service($saved)->pull(app: 'shillinq', connectionKey: 'eboekhouden', cursor: 0);
		self::assertCount(1, $saved);
		$entry = $saved[0]['configuration']['pullState']['history'][0];
		self::assertSame('ok', $entry['outcome']);
		self::assertSame('shillinq', $entry['app']);
		self::assertGreaterThan(0, $entry['mutations']);
		self::assertGreaterThan(7, $saved[0]['configuration']['pullState']['cursor']);
		self::assertSame('cred-1', $saved[0]['configuration']['authentication']['credentialId'], 'the rest of the source is kept');

		$saved = [];
		$this->service($saved, new AccountingSourceException(reason: 'login-failed', message: 'no token'))->pull(app: 'shillinq', connectionKey: 'eboekhouden');
		self::assertSame('refused', $saved[0]['configuration']['pullState']['history'][0]['outcome']);
		self::assertSame('login-failed', $saved[0]['configuration']['pullState']['history'][0]['code']);
		self::assertSame(7, $saved[0]['configuration']['pullState']['cursor']);
	}//end testTheServiceRecordsEachPullOnTheSource()

	/**
	 * A balances-only read records the pull without moving the cursor.
	 *
	 * @return void
	 */
	public function testABalancesOnlyReadMovesNoCursor(): void {
		$saved = [];
		$this->service($saved)->pull(app: 'shillinq', connectionKey: 'eboekhouden', cursor: PHP_INT_MAX, periodFrom: '2026-11-01', periodTo: '2026-11-30');

		self::assertSame(7, $saved[0]['configuration']['pullState']['cursor']);
		self::assertNull($saved[0]['configuration']['pullState']['history'][0]['nextCursor']);
	}//end testABalancesOnlyReadMovesNoCursor()

	/**
	 * A failing save is logged and does not fail the pull.
	 *
	 * @return void
	 */
	public function testAFailingSaveDoesNotFailThePull(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('saveObject')->willThrowException(new RuntimeException('db down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning');

		(new AccountingSourcePullLog(objectService: $objects, logger: $logger))->record(source: self::source(), data: [], entry: ['outcome' => 'ok']);
	}//end testAFailingSaveDoesNotFailThePull()
}//end class
