<?php

/**
 * Tests for the accounting-source pull command: the service and its listener.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting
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

namespace OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting;

use OCA\Integriq\Event\AccountingSourcePullRequestedEvent;
use OCA\Integriq\EventListener\AccountingSourcePullRequestedListener;
use OCA\Integriq\EventListener\ConnectionCallService;
use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourceException;
use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourcePullService;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenClient;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenSource;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenSourceFactory;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * REQ-ACS-006: a sibling app reads an accounting source through a typed command.
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-sibling-app-reads-an-accounting-source-through-a-typed-command-req-acs-006
 */
class AccountingSourcePullServiceTest extends TestCase {

	/**
	 * The credential id and administration the factory was asked for, per call.
	 *
	 * @var list<array{0:string,1:string,2:string}>
	 */
	private array $opened = [];

	/**
	 * A linked e-Boekhouden source with the given fields.
	 *
	 * @param array<string,mixed> $fields Overrides.
	 *
	 * @return ObjectEntity
	 */
	private static function source(array $fields=[]): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('src-eboekhouden');
		$source->setObject(
			array_merge(
				[
					'slug'          => 'eboekhouden',
					'auth'          => 'eboekhouden-session',
					'isEnabled'     => true,
					'location'      => 'https://api.e-boekhouden.nl',
					'configuration' => ['authentication' => ['credentialId' => 'cred-1']],
				],
				$fields
			)
		);
		return $source;
	}//end source()

	/**
	 * The service over a linked source (or a refusal) and a factory over the fixtures.
	 *
	 * @param array<string,mixed>     $linked The linkedSource answer.
	 * @param AccountingSourceException|null $fails  What the factory throws, if anything.
	 *
	 * @return AccountingSourcePullService
	 */
	private function service(array $linked, ?AccountingSourceException $fails=null): AccountingSourcePullService {
		$connections = $this->createMock(ConnectionCallService::class);
		$connections->method('linkedSource')->with('shillinq', 'eboekhouden')->willReturn($linked);
		$factory = $this->createMock(EBoekhoudenSourceFactory::class);
		$factory->method('create')->willReturnCallback(
			function (string $credentialId, string $administration, string $baseUrl) use ($fails): EBoekhoudenSource {
				$this->opened[] = [$credentialId, $administration, $baseUrl];
				if ($fails !== null) {
					throw $fails;
				}

				return new EBoekhoudenSource(client: new EBoekhoudenClient(transport: new FixtureTransport(), apiToken: 't'), administration: $administration);
			}
		);

		return new AccountingSourcePullService(connections: $connections, eBoekhouden: $factory);
	}//end service()

	/**
	 * A linked, enabled source answers with ledgers, relations, a page of mutations and the period's balances.
	 *
	 * @return void
	 */
	public function testAPullIsAnsweredInTheEvent(): void {
		$service  = $this->service(['source' => self::source(), 'title' => 'e-Boekhouden', 'declaration' => []]);
		$listener = new AccountingSourcePullRequestedListener(service: $service, logger: $this->createMock(LoggerInterface::class));
		$event    = new AccountingSourcePullRequestedEvent(sourceApp: 'shillinq', connectionKey: 'eboekhouden', cursor: 0, periodFrom: '2026-11-01', periodTo: '2026-11-30');

		$listener->handle($event);

		self::assertTrue($event->isHandled());
		self::assertNull($event->getRefusal());
		$page = $event->getResult();
		self::assertSame('eboekhouden', $page['sourceSlug']);
		self::assertCount(6, $page['ledgerAccounts']);
		self::assertCount(2, $page['relations']);
		self::assertNotSame([], $page['mutations']);
		foreach ($page['mutations'] as $mutation) {
			self::assertStringStartsWith('e-boekhouden:eboekhouden:mutation:', $mutation['sourceRef']);
			self::assertSame(64, strlen($mutation['hash']));
		}

		self::assertGreaterThan(0, $page['nextCursor']);
		self::assertIsBool($page['complete']);
		self::assertSame(['1100' => -50.0, '4000' => 50.0, '8000' => -121.0], $page['balances']);
		self::assertSame([['cred-1', 'eboekhouden', 'https://api.e-boekhouden.nl']], $this->opened);
		self::assertStringNotContainsString('cred-1', (string) json_encode($page), 'no credential in the answer');
	}//end testAPullIsAnsweredInTheEvent()

	/**
	 * A disabled source is refused before anything is opened.
	 *
	 * @return void
	 */
	public function testADisabledSourceIsRefused(): void {
		$service = $this->service(['source' => self::source(['isEnabled' => false]), 'title' => 'e-Boekhouden', 'declaration' => []]);

		$answer = $service->pull(app: 'shillinq', connectionKey: 'eboekhouden');

		self::assertSame('source-disabled', $answer['refusal']['code']);
		self::assertSame([], $this->opened);
	}//end testADisabledSourceIsRefused()

	/**
	 * A source that is not an accounting source, and a connection refusal, pass through as refusals.
	 *
	 * @return void
	 */
	public function testOtherSourcesAndUnlinkedConnectionsAreRefused(): void {
		$notAccounting = $this->service(['source' => self::source(['auth' => 'none']), 'title' => 'RDW', 'declaration' => []]);
		self::assertSame('not-an-accounting-source', $notAccounting->pull(app: 'shillinq', connectionKey: 'eboekhouden')['refusal']['code']);

		$unlinked = ['refusal' => ['code' => 'not-linked', 'reason' => 'The connection is not linked to a source yet.']];
		self::assertSame($unlinked, $this->service($unlinked)->pull(app: 'shillinq', connectionKey: 'eboekhouden'));
		self::assertSame([], $this->opened);
	}//end testOtherSourcesAndUnlinkedConnectionsAreRefused()

	/**
	 * A failed login is refused with the source's own code, and the period is optional.
	 *
	 * @return void
	 */
	public function testAFailedLoginIsRefusedWithItsCode(): void {
		$linked = ['source' => self::source(['configuration' => ['administration' => 'main']]), 'title' => 'e-Boekhouden', 'declaration' => []];

		$answer = $this->service($linked, new AccountingSourceException(reason: 'login-failed', message: 'no token'))->pull(app: 'shillinq', connectionKey: 'eboekhouden');

		self::assertSame(['refusal' => ['code' => 'login-failed', 'reason' => 'no token']], $answer);
		self::assertSame([['', 'main', 'https://api.e-boekhouden.nl']], $this->opened);
	}//end testAFailedLoginIsRefusedWithItsCode()

	/**
	 * A service that throws leaves a refusal in the event and is logged without the message.
	 *
	 * @return void
	 */
	public function testAThrowingServiceIsRefusedNotThrown(): void {
		$service = $this->createMock(AccountingSourcePullService::class);
		$service->method('pull')->willThrowException(new RuntimeException('secret detail'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('error')->with(
			'Integriq: an accounting-source pull failed',
			['app' => 'shillinq', 'connection' => 'eboekhouden', 'error' => RuntimeException::class]
		);
		$event = new AccountingSourcePullRequestedEvent(sourceApp: 'shillinq', connectionKey: 'eboekhouden');

		(new AccountingSourcePullRequestedListener(service: $service, logger: $logger))->handle($event);

		self::assertTrue($event->isHandled());
		self::assertSame('pull-failed', $event->getRefusal()['code']);
		self::assertSame(0, $event->getCursor());
		self::assertSame('', $event->getCorrelationId());
	}//end testAThrowingServiceIsRefusedNotThrown()
}//end class
