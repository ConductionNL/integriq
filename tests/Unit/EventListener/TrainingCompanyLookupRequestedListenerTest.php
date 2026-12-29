<?php

/**
 * The typed training company lookup, answered through the listener with the
 * real event class, the real service and the real source gateway, as learniq
 * dispatches it. Only the source store and the call engine are stubbed.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\Event\TrainingCompanyLookupRequestedEvent;
use OCA\Integriq\EventListener\TrainingCompanyLookupRequestedListener;
use OCA\Integriq\PropertySource\RegistrySourceGateway;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ConnectionStore;
use OCA\Integriq\EventListener\TrainingCompanyLookupService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 *
 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */
#[CoversClass(\OCA\Integriq\EventListener\TrainingCompanyLookupRequestedListener::class)]
#[CoversClass(\OCA\Integriq\Event\TrainingCompanyLookupRequestedEvent::class)]
#[CoversClass(\OCA\Integriq\EventListener\TrainingCompanyLookupService::class)]
#[UsesClass(\OCA\Integriq\PropertySource\RegistrySourceGateway::class)]
class TrainingCompanyLookupRequestedListenerTest extends TestCase {

	/**
	 * The shipped seed fragment of the `sbb` source.
	 */
	private const SEED = __DIR__ . '/../../../lib/Settings/register.d/sbb-training-company-source.json';

	/**
	 * The calls the call engine was asked to make.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $calls = [];

	/**
	 * The shipped `sbb` source object, as the seed fragment holds it.
	 *
	 * @return array<string,mixed>
	 */
	private static function seededSource(): array {
		$fragment = json_decode(json: (string)file_get_contents(filename: self::SEED), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
		$object   = $fragment['components']['objects'][0];
		unset($object['@self']);

		return $object + ['slug' => 'sbb'];
	}//end seededSource()

	/**
	 * A listener over a store that holds the given source.
	 *
	 * @param array<string,mixed>|null $source The source object, null for none.
	 * @param ObjectEntity|null        $log    What the call engine answers for a live source.
	 *
	 * @return TrainingCompanyLookupRequestedListener
	 */
	private function listener(?array $source, ?ObjectEntity $log = null): TrainingCompanyLookupRequestedListener {
		$store = $this->createMock(originalClassName: ConnectionStore::class);
		$store->method('findSourceBySlug')->willReturnCallback(
			static function (string $slug) use ($source): ?ObjectEntity {
				if ($source === null || $slug !== 'sbb') {
					return null;
				}

				$entity = new ObjectEntity();
				$entity->setObject($source);
				return $entity;
			}
		);

		$engine = $this->createMock(originalClassName: CallService::class);
		$engine->method('call')->willReturnCallback(
			function (ObjectEntity $called, string $endpoint, string $method, array $config) use ($log): ObjectEntity {
				$this->calls[] = ['endpoint' => $endpoint, 'method' => $method, 'config' => $config];
				if ($log === null) {
					throw new RuntimeException('connection refused');
				}

				return $log;
			}
		);

		$logger  = $this->createMock(originalClassName: LoggerInterface::class);
		$gateway = new RegistrySourceGateway(connectionStore: $store, callService: $engine, logger: $logger);

		return new TrainingCompanyLookupRequestedListener(
			lookup: new TrainingCompanyLookupService(connectionStore: $store, gateway: $gateway),
			logger: $logger
		);
	}//end listener()

	/**
	 * Dispatch a lookup the way learniq builds it.
	 *
	 * @param TrainingCompanyLookupRequestedListener $listener The listener.
	 * @param array<string,mixed>                    $request  The request.
	 *
	 * @return TrainingCompanyLookupRequestedEvent
	 */
	private static function ask(TrainingCompanyLookupRequestedListener $listener, array $request): TrainingCompanyLookupRequestedEvent {
		$class = 'OCA\\Integriq\\Event\\TrainingCompanyLookupRequestedEvent';
		$event = new $class(sourceApp: 'learniq', request: $request);
		$listener->handle(event: $event);

		return $event;
	}//end ask()

	/**
	 * The seeded mock source answers a listed company by its KVK number, without calling out.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/training-company-lookup/spec.md#scenario-learniq-checks-a-listed-company
	 */
	public function testTheSeededMockSourceFindsAListedCompanyByKvkNumber(): void {
		$event = self::ask(listener: $this->listener(source: self::seededSource()), request: ['source' => 'sbb', 'number' => ' 00000013 ']);

		self::assertTrue(condition: $event->isHandled());
		self::assertNull(actual: $event->getRefusal());
		self::assertSame(expected: ['found' => true, 'erkenningNumber' => '00000053', 'endDate' => '2028-12-31'], actual: $event->getAnswer());
		self::assertSame(expected: [], actual: $this->calls, message: 'a source in mock mode is not called');
	}//end testTheSeededMockSourceFindsAListedCompanyByKvkNumber()

	/**
	 * A company is also found by its erkenningsnummer, and an ended recognition keeps its end date.
	 *
	 * @return void
	 */
	public function testAnErkenningsnummerFindsTheCompanyWithItsEndDate(): void {
		$event = self::ask(listener: $this->listener(source: self::seededSource()), request: ['source' => 'sbb', 'number' => '00000057']);

		self::assertSame(expected: ['found' => true, 'erkenningNumber' => '00000057', 'endDate' => '2026-06-30'], actual: $event->getAnswer());
	}//end testAnErkenningsnummerFindsTheCompanyWithItsEndDate()

	/**
	 * A company the source does not list is answered as not found.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/training-company-lookup/spec.md#scenario-a-company-the-source-does-not-list
	 */
	public function testAnUnlistedCompanyIsNotFound(): void {
		$event = self::ask(listener: $this->listener(source: self::seededSource()), request: ['source' => 'sbb', 'number' => '00000020']);

		self::assertTrue(condition: $event->isHandled());
		self::assertSame(expected: ['found' => false, 'erkenningNumber' => null, 'endDate' => null], actual: $event->getAnswer());
	}//end testAnUnlistedCompanyIsNotFound()

	/**
	 * No source, a switched-off source, an unknown source name and an empty number are named refusals.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/training-company-lookup/spec.md#scenario-the-administrator-switched-the-source-off
	 */
	public function testMissingDisabledUnknownAndEmptyAreNamedRefusals(): void {
		$disabled = ['isEnabled' => false] + self::seededSource();

		$cases = [
			'source-not-available' => [null, ['source' => 'sbb', 'number' => '00000013']],
			'source-disabled'      => [$disabled, ['source' => 'sbb', 'number' => '00000013']],
			'unknown-source'       => [self::seededSource(), ['source' => 'duo', 'number' => '00000013']],
			'invalid-request'      => [self::seededSource(), ['source' => 'sbb', 'number' => '  ']],
		];
		foreach ($cases as $code => [$source, $request]) {
			$event = self::ask(listener: $this->listener(source: $source), request: $request);
			self::assertTrue(condition: $event->isHandled(), message: $code);
			self::assertNull(actual: $event->getAnswer(), message: $code);
			self::assertSame(expected: $code, actual: $event->getRefusal()['code'] ?? null, message: $code);
			self::assertNotSame(expected: '', actual: $event->getRefusal()['reason'] ?? '', message: $code);
		}
	}//end testMissingDisabledUnknownAndEmptyAreNamedRefusals()

	/**
	 * A live source is asked by KVK number or erkenningsnummer; a source that does not answer is a refusal.
	 *
	 * @return void
	 */
	public function testALiveSourceIsAskedAndASilentOneIsRefused(): void {
		$live = ['slug' => 'sbb', 'isEnabled' => true, 'configuration' => []];
		$log  = new ObjectEntity();
		$body = '{"leerbedrijven":[{"kvkNummer":"12345678","erkenningsnummer":"E-1","einddatumErkenning":"2029-01-31T00:00:00+01:00"}]}';
		$log->setObject(['statusCode' => 200, 'response' => ['body' => $body]]);

		$event = self::ask(listener: $this->listener(source: $live, log: $log), request: ['source' => 'sbb', 'number' => '12345678']);
		self::assertSame(expected: ['found' => true, 'erkenningNumber' => 'E-1', 'endDate' => '2029-01-31'], actual: $event->getAnswer());
		self::assertSame(expected: '/leerbedrijven', actual: $this->calls[0]['endpoint']);
		self::assertSame(expected: ['kvkNummer' => '12345678'], actual: $this->calls[0]['config']['query']);

		$this->calls = [];
		self::ask(listener: $this->listener(source: $live, log: $log), request: ['source' => 'sbb', 'number' => 'E-1']);
		self::assertSame(expected: ['erkenningsnummer' => 'E-1'], actual: $this->calls[0]['config']['query']);

		$silent = self::ask(listener: $this->listener(source: $live, log: null), request: ['source' => 'sbb', 'number' => '12345678']);
		self::assertSame(expected: 'source-unavailable', actual: $silent->getRefusal()['code'] ?? null);
	}//end testALiveSourceIsAskedAndASilentOneIsRefused()

	/**
	 * An unreadable end date is left out, and an answer without a list finds nothing.
	 *
	 * @return void
	 */
	public function testAnUnreadableAnswerIsReadSafely(): void {
		self::assertSame(
			expected: ['found' => true, 'erkenningNumber' => null, 'endDate' => null],
			actual: TrainingCompanyLookupService::answerFor(
				body: ['leerbedrijven' => [['kvkNummer' => '1', 'einddatumErkenning' => '2026-02-31']]],
				number: '1'
			)
		);
		self::assertSame(
			expected: ['found' => false, 'erkenningNumber' => null, 'endDate' => null],
			actual: TrainingCompanyLookupService::answerFor(body: ['leerbedrijven' => 'none'], number: '1')
		);
		self::assertSame(
			expected: ['found' => true, 'erkenningNumber' => 'E-2', 'endDate' => null],
			actual: TrainingCompanyLookupService::answerFor(
				body: ['leerbedrijven' => [['kvkNummer' => '1', 'erkenningsnummer' => 'E-2', 'einddatumErkenning' => 20290131]]],
				number: '1'
			)
		);
	}//end testAnUnreadableAnswerIsReadSafely()

	/**
	 * A source that the gateway reports as unconfigured mid-call is refused as not available.
	 *
	 * @return void
	 */
	public function testASourceTheGatewayCannotFindIsNotAvailable(): void {
		$entity = new ObjectEntity();
		$entity->setObject(['slug' => 'sbb', 'isEnabled' => true]);
		$store = $this->createMock(originalClassName: ConnectionStore::class);
		$store->method('findSourceBySlug')->willReturn($entity);
		$gateway = $this->createMock(originalClassName: \OCA\Integriq\PropertySource\RegistrySourceGateway::class);
		$gateway->expects($this->once())->method('read')->willThrowException(
			new \OCA\Integriq\PropertySource\Exception\MissingSourceConfigurationException(providerId: 'sbb', sourceSlug: 'sbb')
		);

		$result = (new TrainingCompanyLookupService(connectionStore: $store, gateway: $gateway))->lookup(request: ['source' => 'sbb', 'number' => '12345678']);

		self::assertSame(expected: 'source-not-available', actual: $result['refusal']['code'] ?? null);
		self::assertSame(expected: 'No sbb source is configured.', actual: $result['refusal']['reason'] ?? null);
	}//end testASourceTheGatewayCannotFindIsNotAvailable()

	/**
	 * Other events are left alone.
	 *
	 * @return void
	 */
	public function testOtherEventsAreIgnored(): void {
		$this->listener(source: self::seededSource())->handle(event: new Event());
		self::assertSame(expected: [], actual: $this->calls);
	}//end testOtherEventsAreIgnored()

	/**
	 * A lookup that throws is a refusal the asking app can show, and is logged.
	 *
	 * @return void
	 */
	public function testALookupThatThrowsIsAnUnavailableRefusal(): void {
		$lookup = $this->createMock(originalClassName: TrainingCompanyLookupService::class);
		$lookup->method('lookup')->willThrowException(new RuntimeException('database gone'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(
			'Integriq: a training company lookup failed',
			['sourceApp' => 'learniq', 'source' => 'sbb', 'error' => 'database gone']
		);

		$event = self::ask(
			listener: new TrainingCompanyLookupRequestedListener(lookup: $lookup, logger: $logger),
			request: ['source' => 'sbb', 'number' => '00000013']
		);

		self::assertSame(
			['code' => TrainingCompanyLookupService::REFUSAL_UNAVAILABLE, 'reason' => 'The training company source did not answer.'],
			array_intersect_key($event->getRefusal() ?? [], ['code' => true, 'reason' => true])
		);
		self::assertNull($event->getAnswer());
	}//end testALookupThatThrowsIsAnUnavailableRefusal()
}//end class
