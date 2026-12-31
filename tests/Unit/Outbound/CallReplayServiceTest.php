<?php

/**
 * Unit tests for the call record, its replay, the dry run, firing by hand,
 * the mapping version, the verdicts and the pre-check.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/outbound-call-log/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use InvalidArgumentException;
use OCA\Integriq\Outbound\BodyRedactor;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Outbound\Call\CallDispatcherInterface;
use OCA\Integriq\Outbound\Call\CallDispatchException;
use OCA\Integriq\Outbound\Call\CallRecorder;
use OCA\Integriq\Outbound\Call\CallReplayService;
use OCA\Integriq\Outbound\Call\MappingVersionService;
use OCA\Integriq\Outbound\Call\PreCheckService;
use OCA\Integriq\Outbound\Call\VerdictService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\Http\Client\IClient;
use OCP\IAppConfig;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * A dispatcher the test drives instead of a partner.
 */
class RecordingDispatcher implements CallDispatcherInterface {

	/**
	 * Every call it was asked to make.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $sent = [];

	/**
	 * Constructor.
	 *
	 * @param int $statusCode What it answers with.
	 * @param string|null $throw A dispatch failure message, or null to answer.
	 */
	public function __construct(
		private readonly int $statusCode = 200,
		private readonly ?string $throw = null,
	) {

	}//end __construct()

	/**
	 * Send one call.
	 *
	 * @param string $target The target.
	 * @param array<string,mixed> $request The request.
	 *
	 * @return array{statusCode:int,body:mixed,headers:array<string,mixed>,durationMs:int,detail:string}
	 *         What came back.
	 *
	 * @throws CallDispatchException When the test asked for a dispatch failure.
	 */
	public function dispatch(string $target, array $request): array {
		if ($this->throw !== null) {
			throw new CallDispatchException($this->throw);
		}

		$this->sent[] = ['target' => $target, 'request' => $request];

		return [
			'statusCode' => $this->statusCode,
			'body' => ['ok' => ($this->statusCode < 300)],
			'headers' => [],
			'durationMs' => 12,
			'detail' => ($this->statusCode < 300 ? 'OK' : 'Service Unavailable'),
		];

	}//end dispatch()

}//end class

/**
 * Tests that a call is a record, a replay is an attempt, and a dry run sends
 * nothing.
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-a-failed-call-is-replayed-from-the-screen-singly-and-in-bulk-req-ocd-002
 */
class CallReplayServiceTest extends TestCase {

	/**
	 * The golden hand-fired calls, taken before fire() was split.
	 *
	 * @var string
	 */
	private const GOLDEN_FIRED = '[{"result":{"call":"recorded","kind":"hand-fired","succeeded":true,"sent":true,"statusCode":200,"detail":"OK"},"record":{"target":"notificaties-partner","request":{"method":"POST","endpoint":"\\/notificaties"},"response":{"statusCode":200,"headers":[],"durationMs":12,"detail":"OK"},"statusCode":200,"statusMessage":"OK","durationMs":12,"kind":"hand-fired","firedBy":"beheerder"},"sent":1},{"result":{"call":"recorded","kind":"hand-fired","succeeded":false,"sent":true,"statusCode":199,"detail":"OK"},"record":{"target":"notificaties-partner","request":{"method":"POST","endpoint":"\\/notificaties"},"response":{"statusCode":199,"headers":[],"durationMs":12,"detail":"OK"},"statusCode":199,"statusMessage":"OK","durationMs":12,"kind":"hand-fired","firedBy":"beheerder"},"sent":1},{"result":{"call":"recorded","kind":"hand-fired","succeeded":true,"sent":true,"statusCode":299,"detail":"OK"},"record":{"target":"notificaties-partner","request":{"method":"POST","endpoint":"\\/notificaties"},"response":{"statusCode":299,"headers":[],"durationMs":12,"detail":"OK"},"statusCode":299,"statusMessage":"OK","durationMs":12,"kind":"hand-fired","firedBy":"beheerder"},"sent":1},{"result":{"call":"recorded","kind":"hand-fired","succeeded":false,"sent":true,"statusCode":300,"detail":"Service Unavailable"},"record":{"target":"notificaties-partner","request":{"method":"POST","endpoint":"\\/notificaties"},"response":{"statusCode":300,"headers":[],"durationMs":12,"detail":"Service Unavailable"},"statusCode":300,"statusMessage":"Service Unavailable","durationMs":12,"kind":"hand-fired","firedBy":"beheerder"},"sent":1},{"result":{"call":"recorded","kind":"hand-fired","succeeded":false,"sent":false,"detail":"no route to host"},"record":{"target":"notificaties-partner","request":{"method":"POST","endpoint":"\\/notificaties"},"response":[],"statusCode":0,"statusMessage":"no route to host","durationMs":0,"kind":"hand-fired","firedBy":"beheerder"},"sent":0},{"result":{"kind":"dry-run","succeeded":true,"sent":false,"request":{"method":"POST","endpoint":"\\/notificaties","body":{"kanaal":"zaken"}},"detail":"Dry run: this is the request that would be sent. Nothing was sent."},"record":null,"sent":0},{"result":{"kind":"dry-run","succeeded":true,"sent":false,"request":{"method":"POST","endpoint":"\\/notificaties","body":{"kanaal":"zaken"}},"detail":"Dry run: this is the request that would be sent. Nothing was sent."},"record":null,"sent":0}]';

	/**
	 * The OR object service double.
	 *
	 * @var ORObjectService|MockObject
	 */
	private $objectService;

	/**
	 * Everything the double holds, by uuid.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $records = [];

	/**
	 * The `_rbac` flag of every save, by schema.
	 *
	 * @var array<string,list<bool>>
	 */
	private array $rbacBySchema = [];

	/**
	 * How many objects the double has created.
	 *
	 * @var int
	 */
	private int $created = 0;

	/**
	 * What the register would have refused, per write, keyed by schema.
	 *
	 * @var array<int,array{schema:string,errors:array<string,mixed>,object:array<string,mixed>}>
	 */
	private array $refused = [];

	/**
	 * The recorder under test.
	 *
	 * @var CallRecorder
	 */
	private CallRecorder $recorder;

	/**
	 * Set up a double that behaves like storage.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->records = [];
		$this->rbacBySchema = [];
		$this->created = 0;
		$this->refused = [];

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true) {
				$register = $options->target->register ?? '';
				$schema = $options->target->schema ?? '';
				$this->rbacBySchema[$schema][] = $_rbac;
				$uuid = $options->uuid;
				if ($uuid === null || $uuid === '') {
					$this->created++;
					$uuid = 'object-' . $this->created;
				}

				$errors = RegisterSchemaValidator::errors($schema, $object);
				if ($errors !== []) {
					$this->refused[] = ['schema' => $schema, 'errors' => $errors, 'object' => $object];
				}

				$this->records[$uuid] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, $uuid);
			}
		);
		$this->objectService->method('find')->willReturnCallback(
			function (string $id) {
				return ObjectServiceMockBuilder::objectEntity($this, ($this->records[$id] ?? []), $id);
			}
		);
		$this->objectService->method('findAll')->willReturnCallback(
			function (): array {
				$rows = [];
				foreach ($this->records as $uuid => $record) {
					$rows[] = ObjectServiceMockBuilder::objectEntity($this, $record, $uuid);
				}

				return ['results' => $rows, 'total' => count($rows)];
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnArgument(2);
		$this->recorder = new CallRecorder($this->objectService, new BodyRedactor(), new BodyCapturePolicy($appConfig), new SensitiveFieldRegistry());

	}//end setUp()

	/**
	 * Every write any test made is one the real register accepts, because a
	 * record the register refuses was never kept, whatever the assertions
	 * above said about the payload.
	 *
	 * @return void
	 */
	protected function assertPostConditions(): void {
		$this->assertSame([], $this->refused, 'every write validates against the merged integriq register schema');

	}//end assertPostConditions()

	/**
	 * A failed call is a record with its request, its response and its step.
	 *
	 * @return void
	 */
	public function testAFailedCallIsARecordWithBothHalves(): void {
		$uuid = $this->failedCall();
		$record = $this->records[$uuid];

		$this->assertSame('stuf-partner', $record['target']);
		$this->assertSame(500, $record['statusCode']);
		$this->assertStringContainsString('Fout', $record['statusMessage']);
		$this->assertSame('POST', $record['request']['method']);
		$this->assertCount(1, $record['attempts']);
		$this->assertSame('failed', $record['attempts'][0]['outcome']);

	}//end testAFailedCallIsARecordWithBothHalves()

	/**
	 * A call to a source keeps its source relation, and a call to anything
	 * else (a pre-check URL, a partner name) keeps its target without writing
	 * a non-uuid into the relation, which the register refused, so the failed
	 * call was never kept.
	 *
	 * @return void
	 */
	public function testTheSourceRelationIsOnlyEverAUuid(): void {
		$toSource = $this->failedCall([], ['target' => '4b1c1c1e-1111-4111-8111-111111111111']);
		$toPartner = $this->failedCall([], ['target' => 'https://partner.example/stuf']);

		$this->assertSame('4b1c1c1e-1111-4111-8111-111111111111', $this->records[$toSource]['source']);
		$this->assertArrayNotHasKey('source', $this->records[$toPartner]);
		$this->assertSame('https://partner.example/stuf', $this->records[$toPartner]['target']);

	}//end testTheSourceRelationIsOnlyEverAUuid()

	/**
	 * A credential never reaches the record.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#scenario-a-credential-never-reaches-the-record
	 */
	public function testACredentialIsRedactedBeforeTheWrite(): void {
		$entity = $this->recorder->record(
			[
				'target' => 'partner',
				'request' => [
					'method' => 'POST',
					'headers' => ['Authorization' => 'Bearer abcdef1234567890'],
					'body' => 'apikey: sk-live-0123456789',
				],
				'statusCode' => 500,
			]
		);

		$record = $this->records[(string)$entity->getUuid()];

		$this->assertSame(BodyRedactor::PLACEHOLDER, $record['request']['headers']['Authorization']);
		$this->assertSame(BodyRedactor::PLACEHOLDER, $record['replayRequest']['headers']['Authorization']);
		$this->assertStringNotContainsString('sk-live-0123456789', json_encode($record));

	}//end testACredentialIsRedactedBeforeTheWrite()

	/**
	 * A session header, a Set-Cookie and the tokens an upstream issued never
	 * reach the stored response, while the stored request a replay sends keeps
	 * its session header and body intact.
	 *
	 * @return void
	 */
	public function testSessionHeadersAndIssuedTokensAreRedactedBeforeTheWrite(): void {
		// An open investigation window, so the bodies are stored and can be checked.
		$source = '4b1c1c1e-1111-4111-8111-111111111111';
		$this->records[$source] = ['name' => 'oauth-partner', 'bodyCaptureUntil' => (new \DateTimeImmutable('+1 hour'))->format(\DATE_ATOM)];

		$entity = $this->recorder->record(
			[
				'target' => $source,
				'request' => [
					'method' => 'POST',
					'headers' => ['X-Session' => 's1', 'Content-Type' => 'application/json'],
					'body' => '{"access_token":"t"}',
				],
				'response' => [
					'headers' => ['Set-Cookie' => ['sid=1'], 'X-Session-Id' => 'live-session-42'],
					'body' => '{"access_token":"abc123xyz","id_token":"eyJ.a.b","refresh_token":"r-1","meta":{}}',
				],
				'statusCode' => 500,
			]
		);

		$uuid = (string)$entity->getUuid();
		$record = $this->records[$uuid];

		// The stored response masks them.
		$this->assertSame([BodyRedactor::PLACEHOLDER], $record['response']['headers']['Set-Cookie']);
		$this->assertSame(BodyRedactor::PLACEHOLDER, $record['response']['headers']['X-Session-Id']);
		$this->assertStringContainsString('"meta":{}', $record['response']['body']);
		foreach (['sid=1', 'live-session-42', 'abc123xyz', 'eyJ.a.b', 'r-1'] as $secret) {
			$this->assertStringNotContainsString($secret, json_encode($record['response']), $secret);
		}

		// The stored request is what a replay sends, so its session header and body go out intact.
		$dispatcher = new RecordingDispatcher(200);
		$this->service($dispatcher)->replay($uuid, 'beheerder');

		$this->assertCount(1, $dispatcher->sent);
		$this->assertSame('s1', $dispatcher->sent[0]['request']['headers']['X-Session']);
		$this->assertSame('{"access_token":"t"}', $dispatcher->sent[0]['request']['body']);

	}//end testSessionHeadersAndIssuedTokensAreRedactedBeforeTheWrite()

	/**
	 * A replay is a row of its own linked by replayOf, and the call it replays
	 * is never written again: the call log is append-only.
	 *
	 * @return void
	 *
		 * @spec openspec/changes/archive/2026-11-30-call-log-replay-is-a-new-row/specs/outbound-call-log/spec.md#requirement-a-failed-call-is-replayed-from-the-screen-singly-and-in-bulk-req-ocd-002
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#scenario-a-notification-lost-during-an-outage-is-sent-after-the-receiver-returns
	 */
	public function testAReplayIsANewRowAndNeverTouchesTheCall(): void {
		$uuid = $this->failedCall();
		$before = $this->records[$uuid];
		$dispatcher = new RecordingDispatcher(200);
		$service = $this->service($dispatcher);

		$result = $service->replay($uuid, 'beheerder');

		$this->assertTrue($result['succeeded']);
		$this->assertTrue($result['sent']);
		$this->assertSame($before, $this->records[$uuid], 'the call that was replayed is unchanged');
		$replay = $this->records[$result['replay']];
		$this->assertSame($uuid, $replay['replayOf']);
		$this->assertCount(1, $replay['attempts']);
		$this->assertSame('succeeded', $replay['attempts'][0]['outcome']);
		$this->assertSame('replayed', $replay['attempts'][0]['kind']);
		$this->assertSame('beheerder', $replay['attempts'][0]['by']);
		$this->assertSame(200, $replay['statusCode']);
		$this->assertCount(1, $dispatcher->sent);

	}//end testAReplayIsANewRowAndNeverTouchesTheCall()

	/**
	 * A call outside an investigation window keeps no body, and a failure keeps its request for a replay.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	public function testARecordOutsideAWindowKeepsOnlyTheReplayRequest(): void {
		$record = $this->records[$this->failedCall()];

		$this->assertArrayNotHasKey('body', $record['request']);
		$this->assertArrayNotHasKey('body', $record['response']);
		$this->assertFalse($record['bodyCaptured']);
		$this->assertSame('<Lk01/>', $record['replayRequest']['body']);
		$this->assertArrayHasKey('bodyExpiresAt', $record);

	}//end testARecordOutsideAWindowKeepsOnlyTheReplayRequest()

	/**
	 * A call to a source with an open window keeps both bodies.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-an-administrator-opens-a-bounded-investigation-window-per-source-req-ocd-008
	 */
	public function testARecordInsideAWindowKeepsBothBodies(): void {
		$source = '4b1c1c1e-1111-4111-8111-111111111111';
		// An hour ahead: a window beyond the instance maximum (72 h) counts as closed.
		$this->records[$source] = ['name' => 'stuf-partner', 'bodyCaptureUntil' => (new \DateTimeImmutable('+1 hour'))->format(\DATE_ATOM)];

		$uuid = $this->failedCall([], ['target' => $source]);
		$record = $this->records[$uuid];

		$this->assertTrue($record['bodyCaptured']);
		$this->assertSame('<Lk01/>', $record['request']['body']);
		$this->assertSame('<Fo01/>', $record['response']['body']);

	}//end testARecordInsideAWindowKeepsBothBodies()

	/**
	 * A replay sends the request the failure kept, and a replay that succeeds removes it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	public function testASuccessfulReplayRowCarriesNoReplayRequest(): void {
		$uuid = $this->failedCall();
		$dispatcher = new RecordingDispatcher(200);

		$result = $this->service($dispatcher)->replay($uuid, 'beheerder');

		$this->assertSame('<Lk01/>', $dispatcher->sent[0]['request']['body']);
		$this->assertArrayNotHasKey('replayRequest', $this->records[$result['replay']]);
		// The call keeps its own until its retention ends: the call log is append-only.
		$this->assertSame('<Lk01/>', $this->records[$uuid]['replayRequest']['body']);

	}//end testASuccessfulReplayRowCarriesNoReplayRequest()

	/**
	 * A replay that fails again keeps the request for the next try.
	 *
	 * @return void
	 */
	public function testAFailedReplayKeepsTheReplayRequest(): void {
		$uuid = $this->failedCall(['maxAttempts' => 5]);

		$this->service(new RecordingDispatcher(503))->replay($uuid, 'beheerder');

		$this->assertSame('<Lk01/>', $this->records[$uuid]['replayRequest']['body']);

	}//end testAFailedReplayKeepsTheReplayRequest()

	/**
	 * The preview shows the stored request, never the replay request.
	 *
	 * @return void
	 */
	public function testThePreviewDoesNotShowTheReplayRequest(): void {
		$uuid = $this->failedCall();

		$preview = $this->service(new RecordingDispatcher(200))->preview($uuid);

		$this->assertSame('POST', $preview['request']['method']);
		$this->assertArrayNotHasKey('body', $preview['request']);

	}//end testThePreviewDoesNotShowTheReplayRequest()

	/**
	 * A dry run shows the request and writes nothing at all.
	 *
	 * @return void
	 */
	public function testADryRunChangesNothing(): void {
		$uuid = $this->failedCall();
		$before = $this->records;
		$dispatcher = new RecordingDispatcher(200);
		$service = $this->service($dispatcher);

		$result = $service->replay($uuid, 'beheerder', ['dryRun' => true]);

		$this->assertFalse($result['sent']);
		$this->assertSame('POST', $result['request']['method']);
		$this->assertSame([], $dispatcher->sent);
		$this->assertSame($before, $this->records, 'a dry run writes no record and no attempt');

	}//end testADryRunChangesNothing()

	/**
	 * A record whose bodies were stripped has no request left to replay: nothing is sent and nothing is recorded (iq-f4).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	public function testARecordWhoseBodiesWereStrippedIsNotReplayed(): void {
		$uuid = $this->failedCall();
		unset($this->records[$uuid]['replayRequest'], $this->records[$uuid]['bodyExpiresAt']);
		$this->records[$uuid]['bodyCaptured'] = false;
		$this->records[$uuid]['bodyExpiredAt'] = '2026-10-10T12:00:00+00:00';
		$before = $this->records;
		$dispatcher = new RecordingDispatcher(200);

		$result = $this->service($dispatcher)->replay($uuid, 'beheerder');

		$this->assertFalse($result['sent']);
		$this->assertFalse($result['succeeded']);
		$this->assertStringContainsString('no longer kept', $result['detail']);
		$this->assertSame([], $dispatcher->sent, 'the dispatcher is never called');
		$this->assertSame($before, $this->records, 'no attempt is recorded');
	}//end testARecordWhoseBodiesWereStrippedIsNotReplayed()

	/**
	 * A call recorded without bodies (a withheld record: url and method only) is not replayed either, singly or in bulk.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	public function testAWithheldRecordIsNotReplayedInBulkEither(): void {
		$withheld = $this->failedCall();
		unset($this->records[$withheld]['replayRequest']);
		$this->records[$withheld]['request'] = ['url' => 'https://partner.example/stuf', 'method' => 'POST'];
		$this->records[$withheld]['bodyCaptured'] = false;
		$kept = $this->failedCall();
		$dispatcher = new RecordingDispatcher(200);

		$result = $this->service($dispatcher)->replayAll([$withheld, $kept], 'beheerder');

		$this->assertFalse($result['items'][0]['sent']);
		$this->assertFalse($result['items'][0]['succeeded']);
		$this->assertTrue($result['items'][1]['sent'], 'a call that kept its replay request still goes out');
		$this->assertCount(1, $dispatcher->sent);
		$this->assertSame('<Lk01/>', $dispatcher->sent[0]['request']['body']);
		$this->assertSame(1, $result['succeeded']);
		$this->assertSame(1, $result['failed']);
	}//end testAWithheldRecordIsNotReplayedInBulkEither()

	/**
	 * A GET with no kept request body is still replayed: there was no body to lose.
	 *
	 * @return void
	 */
	public function testAGetWithoutAKeptBodyIsStillReplayed(): void {
		$uuid = $this->failedCall();
		unset($this->records[$uuid]['replayRequest']);
		$this->records[$uuid]['request'] = ['method' => 'GET', 'endpoint' => '/zaken'];
		$this->records[$uuid]['bodyCaptured'] = false;
		$dispatcher = new RecordingDispatcher(200);

		$result = $this->service($dispatcher)->replay($uuid, 'beheerder');

		$this->assertTrue($result['sent']);
		$this->assertCount(1, $dispatcher->sent);
	}//end testAGetWithoutAKeptBodyIsStillReplayed()

	/**
	 * A call that kept no replayRequest and whose stored request was masked is
	 * not replayed: the partner would get the placeholder, not the value sent.
	 *
	 * @return void
	 */
	public function testAMaskedRequestWithoutAReplayRequestIsNotReplayed(): void {
		$uuid = $this->failedCall();
		unset($this->records[$uuid]['replayRequest']);
		$this->records[$uuid]['request'] = ['method' => 'GET', 'endpoint' => '/personen', 'query' => ['bsn' => '[afgeschermd]']];
		$dispatcher = new RecordingDispatcher(200);

		$result = $this->service($dispatcher)->replay($uuid, 'beheerder');

		$this->assertFalse($result['sent']);
		$this->assertCount(0, $dispatcher->sent);
		$this->assertStringContainsString('no longer kept', $result['detail']);
	}//end testAMaskedRequestWithoutAReplayRequestIsNotReplayed()

	/**
	 * A masked stored request does not stop a replay from the kept replayRequest.
	 *
	 * @return void
	 */
	public function testAKeptReplayRequestIsReplayedWhenTheStoredRequestIsMasked(): void {
		$uuid = $this->failedCall();
		$this->records[$uuid]['request'] = ['method' => 'GET', 'endpoint' => '/personen', 'query' => ['bsn' => '[afgeschermd]']];
		$dispatcher = new RecordingDispatcher(200);

		$result = $this->service($dispatcher)->replay($uuid, 'beheerder');

		$this->assertTrue($result['sent']);
		$this->assertCount(1, $dispatcher->sent);
	}//end testAKeptReplayRequestIsReplayedWhenTheStoredRequestIsMasked()

	/**
	 * A bulk replay reports each item, and skips none.
	 *
	 * @return void
	 */
	public function testABulkReplayReportsEachItem(): void {
		$first = $this->failedCall();
		$second = $this->failedCall();
		$service = $this->service(new RecordingDispatcher(503));

		$result = $service->replayAll([$first, $second], 'beheerder');

		$this->assertSame(0, $result['succeeded']);
		$this->assertSame(2, $result['failed']);
		$this->assertCount(2, $result['items']);
		$this->assertSame(503, $result['items'][0]['statusCode']);

	}//end testABulkReplayReportsEachItem()

	/**
	 * A call that exhausts its policy lands in the dead-letter list and stays
	 * replayable.
	 *
	 * @return void
	 */
	public function testAnExhaustedCallIsDeadLetteredNotLost(): void {
		$uuid = $this->failedCall(['maxAttempts' => 2]);
		$service = $this->service(new RecordingDispatcher(503));

		$result = $service->replay($uuid, 'beheerder');

		// The replay that used up the policy is born dead-lettered; the call is not rewritten.
		$this->assertFalse($this->records[$uuid]['deadLettered']);
		$this->assertTrue($this->records[$result['replay']]['deadLettered']);

		$deadLetters = array_values(
			array_filter(
				$this->records,
				static fn (array $record): bool => (($record['phase'] ?? '') === 'outbound-call')
			)
		);
		$this->assertCount(1, $deadLetters);
		$this->assertSame($uuid, $deadLetters[0]['originId']);
		$this->assertSame('failed', $deadLetters[0]['status']);
		$this->assertNotSame('', $this->records[$result['replay']]['deadLetterRef']);
		// The dead letter is the engine's record: written unscoped (integriq#2145).
		$this->assertSame(expected: [false], actual: ($this->rbacBySchema[CallReplayService::SCHEMA_DEAD_LETTER] ?? []));

		// A later failed replay does not dead-letter the call a second time.
		$service->replay($uuid, 'beheerder');
		$this->assertCount(
			1,
			array_filter($this->records, static fn (array $record): bool => (($record['phase'] ?? '') === 'outbound-call'))
		);

	}//end testAnExhaustedCallIsDeadLetteredNotLost()

	/**
	 * A call still inside its policy is not dead-lettered yet.
	 *
	 * @return void
	 */
	public function testACallWithAttemptsLeftIsNotDeadLettered(): void {
		$uuid = $this->failedCall(['maxAttempts' => 6]);
		$service = $this->service(new RecordingDispatcher(503));

		$service->replay($uuid, 'beheerder');

		$this->assertFalse($this->records[$uuid]['deadLettered']);

	}//end testACallWithAttemptsLeftIsNotDeadLettered()

	/**
	 * A dispatch that never reached the partner is recorded as an attempt too,
	 * because "we could not call them" is an answer somebody needs.
	 *
	 * @return void
	 */
	public function testADispatchFailureIsStillAnAttempt(): void {
		$uuid = $this->failedCall();
		$service = $this->service(new RecordingDispatcher(200, 'no route to host'));

		$result = $service->replay($uuid, 'beheerder');

		$this->assertFalse($result['succeeded']);
		$this->assertFalse($result['sent']);
		$this->assertCount(1, $this->records[$uuid]['attempts']);
		$this->assertStringContainsString('no route to host', $this->records[$result['replay']]['attempts'][0]['detail']);
		$this->assertSame(0, $this->records[$result['replay']]['statusCode']);

	}//end testADispatchFailureIsStillAnAttempt()

	/**
	 * A replay offers both mapping versions and records the one it used,
	 * switching neither silently.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#scenario-a-mapping-changed-between-the-failure-and-the-replay
	 */
	public function testAReplayNamesTheMappingVersionItRanUnder(): void {
		$this->records['mapping-1'] = ['slug' => 'zaak-naar-stuf', 'version' => '4', 'rules' => ['now']];
		$this->records['snapshot-3'] = [
			'mapping' => 'zaak-naar-stuf',
			'version' => '3',
			'snapshot' => ['slug' => 'zaak-naar-stuf', 'version' => '3', 'rules' => ['then']],
		];

		// The replays fail again, so the record keeps the request the next replay sends.
		$uuid = $this->failedCall(['maxAttempts' => 5], ['mapping' => 'zaak-naar-stuf', 'mappingVersion' => '3']);
		$service = $this->service(new RecordingDispatcher(503));

		$preview = $service->preview($uuid);
		$this->assertSame('3', $preview['versions']['recorded']);
		$this->assertSame('4', $preview['versions']['current']);
		$this->assertTrue($preview['versions']['differ']);

		$keptOriginal = $service->replay($uuid, 'beheerder');
		$this->assertSame('3', $keptOriginal['mappingVersion'], 'naming no version keeps the recorded one');

		$chosen = $service->replay($uuid, 'beheerder', ['mappingVersion' => '4']);
		$this->assertSame('4', $chosen['mappingVersion']);
		$this->assertSame('4', $this->records[$chosen['replay']]['mappingVersion']);
		$this->assertSame('4', $this->records[$chosen['replay']]['attempts'][0]['mappingVersion']);

	}//end testAReplayNamesTheMappingVersionItRanUnder()

	/**
	 * A snapshot is taken once per version, not once per call.
	 *
	 * @return void
	 */
	public function testAMappingIsSnapshottedOncePerVersion(): void {
		$versions = new MappingVersionService($this->objectService);
		$mapping = ['slug' => 'zaak-naar-stuf', 'version' => '3', 'rules' => ['then']];

		$this->assertSame('3', $versions->snapshot($mapping));
		$first = count($this->records);
		$this->assertSame('3', $versions->snapshot($mapping));

		$this->assertCount($first, $this->records);

	}//end testAMappingIsSnapshottedOncePerVersion()

	/**
	 * Firing by hand sends the same shape and names the principal.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#scenario-a-partner-asks-for-a-message-to-be-sent-again-today
	 */
	public function testFiringByHandRecordsThePrincipal(): void {
		$dispatcher = new RecordingDispatcher(202);
		$service = $this->service($dispatcher);

		$result = $service->fire(
			'notificaties-partner',
			['method' => 'POST', 'endpoint' => '/notificaties', 'body' => ['kanaal' => 'zaken']],
			'beheerder'
		);

		$this->assertTrue($result['succeeded']);
		$this->assertSame(CallRecorder::KIND_HAND_FIRED, $result['kind']);
		$record = $this->records[$result['call']];
		$this->assertSame('beheerder', $record['firedBy']);
		$this->assertSame(CallRecorder::KIND_HAND_FIRED, $record['kind']);
		$this->assertSame(
			['method' => 'POST', 'endpoint' => '/notificaties', 'body' => ['kanaal' => 'zaken']],
			$dispatcher->sent[0]['request'],
			'the receiver gets the same request a triggered call would have sent'
		);

	}//end testFiringByHandRecordsThePrincipal()

	/**
	 * A verdict is stored with its state, source and reason.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#scenario-a-ketenpartner-returns-a-machine-verdict
	 */
	public function testAVerdictIsStoredAgainstItsObject(): void {
		$verdicts = new VerdictService($this->objectService);

		$verdicts->record('zaak/1', 'fail', 'ketenpartner', 'Ontbrekende bijlage');

		$found = $verdicts->forObject('zaak/1');
		$this->assertCount(1, $found);
		$this->assertSame('fail', $found[0]['state']);
		$this->assertSame('ketenpartner', $found[0]['source']);
		$this->assertSame('Ontbrekende bijlage', $found[0]['reason']);

	}//end testAVerdictIsStoredAgainstItsObject()

	/**
	 * A verdict state nothing recognises is refused rather than stored as
	 * something adjacent.
	 *
	 * @return void
	 */
	public function testAnUnknownVerdictStateIsRefused(): void {
		$verdicts = new VerdictService($this->objectService);

		$this->expectException(InvalidArgumentException::class);
		$verdicts->record('zaak/1', 'misschien', 'ketenpartner');

	}//end testAnUnknownVerdictStateIsRefused()

	/**
	 * A refusal travels with its reason.
	 *
	 * @return void
	 */
	public function testAPreCheckRefusalCarriesItsReason(): void {
		$service = new PreCheckService($this->createMock(IClientService::class), $this->recorder);

		$answer = $service->ask(
			['mock' => true, 'fixture' => ['decision' => 'refuse', 'reason' => 'Onvoldoende saldo']],
			['act' => 'besluit']
		);

		$this->assertSame(PreCheckService::REFUSE, $answer['decision']);
		$this->assertSame('Onvoldoende saldo', $answer['reason']);

	}//end testAPreCheckRefusalCarriesItsReason()

	/**
	 * A timeout is not permission.
	 *
	 * @return void
	 */
	public function testAPreCheckTimeoutIsNotPermission(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new RuntimeException('cURL error 28: operation timed out'));
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$service = new PreCheckService($clientService, $this->recorder);
		$answer = $service->ask(['url' => 'https://checker.example/ask', 'timeoutSeconds' => 5], []);

		$this->assertSame(PreCheckService::NO_ANSWER, $answer['decision']);
		$this->assertNotSame(PreCheckService::ALLOW, $answer['decision']);
		$this->assertStringContainsString('timed out', $answer['reason']);
		$this->assertNotSame([], $this->records, 'the attempt is recorded even when nobody answered');

	}//end testAPreCheckTimeoutIsNotPermission()

	/**
	 * An answer in a shape the pre-check does not recognise is no answer, not
	 * permission.
	 *
	 * @return void
	 */
	public function testAnUnrecognisedAnswerIsNoAnswer(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn('{"status":"maybe later"}');
		$response->method('getStatusCode')->willReturn(200);
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturn($response);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$service = new PreCheckService($clientService, $this->recorder);
		$answer = $service->ask(['url' => 'https://checker.example/ask'], []);

		$this->assertSame(PreCheckService::NO_ANSWER, $answer['decision']);

	}//end testAnUnrecognisedAnswerIsNoAnswer()

	/**
	 * Drop clock readings and generated ids, which differ per run.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed
	 */
	private function stableValue(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		$out = [];
		foreach ($value as $key => $item) {
			if (is_string($key) === true && preg_match('/At$|^at$|time|^uuid$|^call$|^originId$|durationMs|expires/i', $key) === 1) {
				$out[$key] = ($item === null ? null : '(set)');
				continue;
			}

			$out[$key] = $this->stableValue($item);
		}

		return $out;
	}//end stableValue()

	/**
	 * Every replay outcome matches the golden file recorded on the code before
	 * replay() was split: the result, the attempts written, what was sent and
	 * whether the call was dead-lettered.
	 *
	 * Regenerate with CALL_REPLAY_GOLDEN=1.
	 *
	 * @return void
	 */
	public function testEveryReplayOutcomeMatchesTheGoldenFile(): void {
		$cases = [
			'ok-200' => [200, null, [], []],
			'ok-299' => [299, null, [], []],
			'redirect-300' => [300, null, ['maxAttempts' => 6], []],
			'informational-199' => [199, null, ['maxAttempts' => 6], []],
			'unavailable-exhausted' => [503, null, ['maxAttempts' => 2], []],
			'unavailable-attempts-left' => [503, null, ['maxAttempts' => 6], []],
			'dispatch-fails-exhausted' => [200, 'no route to host', ['maxAttempts' => 2], []],
			'dispatch-fails-attempts-left' => [200, 'no route to host', ['maxAttempts' => 6], []],
			'dry-run' => [200, null, [], ['dryRun' => true]],
			'dry-run-truthy-not-true' => [200, null, [], ['dryRun' => 1]],
			'wanted-version-int' => [200, null, [], ['mappingVersion' => 3]],
			'stripped-bodies' => [200, null, [], [], true],
			'stripped-bodies-dry-run' => [200, null, [], ['dryRun' => true], true],
		];

		$actual = [];
		foreach ($cases as $name => $case) {
			$this->records = [];
			$uuid = $this->failedCall($case[2]);
			if (($case[4] ?? false) === true) {
				unset($this->records[$uuid]['replayRequest'], $this->records[$uuid]['bodyExpiresAt']);
				$this->records[$uuid]['bodyCaptured'] = false;
			}

			$dispatcher = new RecordingDispatcher($case[0], $case[1]);
			$result = $this->service($dispatcher)->replay($uuid, 'beheerder', $case[3]);

			$actual[$name] = $this->stableValue(
				[
					'result' => $result,
					'callIsUuid' => ($result['call'] === $uuid),
					'attempts' => ($this->records[$uuid]['attempts'] ?? []),
					'deadLettered' => ($this->records[$uuid]['deadLettered'] ?? null),
					'replayRow' => $this->replayRowOf(result: $result),
					'deadLetterRecords' => count(array_filter($this->records, static fn (array $record): bool => (($record['phase'] ?? '') === 'outbound-call'))),
					'sent' => $dispatcher->sent,
				]
			);
		}

		$golden = __DIR__ . '/../../fixtures/outbound/call-replay-outcomes.json';
		$encoded = json_encode($actual, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n";
		if (getenv('CALL_REPLAY_GOLDEN') === '1') {
			if (is_dir(dirname($golden)) === false) {
				mkdir(dirname($golden), 0777, true);
			}

			file_put_contents($golden, $encoded);
		}

		$this->assertSame(json_decode((string)file_get_contents($golden), true), json_decode($encoded, true));
	}//end testEveryReplayOutcomeMatchesTheGoldenFile()

	/**
	 * The replay's own row, as the golden file records it.
	 *
	 * @param array<string,mixed> $result The replay's answer.
	 *
	 * @return array<string,mixed>|null The row's replay fields, or null when no row was written.
	 */
	private function replayRowOf(array $result): ?array {
		$row = ($this->records[($result['replay'] ?? '')] ?? null);
		if ($row === null) {
			return null;
		}

		return [
			'replayOfIsTheCall' => ($row['replayOf'] === $result['call']),
			'kind' => $row['kind'],
			'statusCode' => $row['statusCode'],
			'mappingVersion' => $row['mappingVersion'],
			'deadLettered' => $row['deadLettered'],
			'hasDeadLetterRef' => (($row['deadLetterRef'] ?? '') !== ''),
			'hasReplayRequest' => isset($row['replayRequest']),
			'attempts' => $row['attempts'],
		];
	}//end replayRowOf()

	/**
	 * A replay service over the doubles.
	 *
	 * @param CallDispatcherInterface $dispatcher The dispatcher to use.
	 *
	 * @return CallReplayService The service.
	 */
	private function service(CallDispatcherInterface $dispatcher): CallReplayService {
		return new CallReplayService(
			$this->recorder,
			$dispatcher,
			new MappingVersionService($this->objectService),
			$this->objectService,
		);

	}//end service()

	/**
	 * A recorded call that failed.
	 *
	 * @param array<string,mixed> $policy The retry policy that governed it.
	 * @param array<string,mixed> $extra Anything else to record on it.
	 *
	 * @return string The call record uuid.
	 */
	private function failedCall(array $policy = [], array $extra = []): string {
		$entity = $this->recorder->record(
			array_merge(
				[
					'target' => 'stuf-partner',
					'traceId' => 'trace-1',
					'request' => ['method' => 'POST', 'endpoint' => '/stuf', 'body' => '<Lk01/>'],
					'response' => ['body' => '<Fo01/>'],
					'statusCode' => 500,
					'statusMessage' => 'Fout van de partner',
					'durationMs' => 340,
					'retryPolicy' => $policy,
				],
				$extra
			)
		);

		return (string)$entity->getUuid();

	}//end failedCall()


	/**
	 * GOLDEN: a hand-fired call as a dry run, answered at the 2xx boundaries,
	 * and failed in dispatch: the outcome and what was recorded. The new record's
	 * uuid shows only as the record it names. Pinned before fire() was split.
	 *
	 * @return void
	 */
	public function testGoldenHandFiredCalls(): void {
		$request = ['method' => 'POST', 'endpoint' => '/notificaties', 'body' => ['kanaal' => 'zaken']];
		$outcomes = [];
		foreach ([[200, null, false], [199, null, false], [299, null, false], [300, null, false], [200, 'no route to host', false], [200, null, true], [500, 'x', true]] as [$status, $throw, $dryRun]) {
			$dispatcher = new RecordingDispatcher($status, $throw);
			$result = $this->service($dispatcher)->fire('notificaties-partner', $request, 'beheerder', $dryRun);
			$record = null;
			if (isset($result['call']) === true) {
				$stored = $this->records[$result['call']];
				$record = array_intersect_key($stored, array_flip(['target', 'request', 'response', 'statusCode', 'statusMessage', 'durationMs', 'kind', 'firedBy']));
				$result['call'] = 'recorded';
			}

			$outcomes[] = ['result' => $result, 'record' => $record, 'sent' => count($dispatcher->sent)];
		}

		$this->assertSame(self::GOLDEN_FIRED, json_encode($outcomes));

	}//end testGoldenHandFiredCalls()

	/**
	 * A replay that throws in a bulk run is reported as a failed, unsent item; the rest still run.
	 *
	 * @return void
	 */
	public function testABulkReplayReportsAThrowingItemAndGoesOn(): void {
		$first = $this->failedCall();
		$second = $this->failedCall();
		$dispatcher = new class implements CallDispatcherInterface {
			/**
			 * The targets sent to.
			 *
			 * @var integer
			 */
			public int $calls = 0;

			/**
			 * Throws on the first call, answers 200 after.
			 *
			 * @param string $target  The target.
			 * @param array  $request The request.
			 *
			 * @return array The response.
			 */
			public function dispatch(string $target, array $request): array {
				$this->calls++;
				if ($this->calls === 1) {
					throw new RuntimeException('dispatcher crashed');
				}

				return ['statusCode' => 200, 'body' => [], 'headers' => [], 'durationMs' => 1, 'detail' => 'OK'];
			}
		};

		$result = $this->service($dispatcher)->replayAll([$first, $second], 'beheerder');

		$this->assertSame(1, $result['succeeded']);
		$this->assertSame(1, $result['failed']);
		$this->assertSame(
			['call' => $first, 'succeeded' => false, 'sent' => false, 'detail' => 'dispatcher crashed'],
			$result['items'][0]
		);
		$this->assertTrue($result['items'][1]['succeeded']);
	}//end testABulkReplayReportsAThrowingItemAndGoesOn()

	/**
	 * A dead-letter entry for a failure that said nothing carries the policy's own wording.
	 *
	 * @return void
	 */
	public function testASilentFailureIsDeadLetteredWithThePolicysWording(): void {
		$uuid = $this->failedCall(['maxAttempts' => 1]);

		$this->service(new RecordingDispatcher(200, ''))->replay($uuid, 'beheerder');

		$deadLetters = array_values(
			array_filter($this->records, static fn (array $record): bool => (($record['phase'] ?? '') === 'outbound-call'))
		);
		$this->assertCount(1, $deadLetters);
		$this->assertSame('The call exhausted its retry policy.', $deadLetters[0]['error']);
		$this->assertSame('', $deadLetters[0]['attempts'][0]['error']);
	}//end testASilentFailureIsDeadLetteredWithThePolicysWording()

	/**
	 * A policy of fewer than one attempt counts as one: the first failed replay is dead-lettered.
	 *
	 * @return void
	 */
	public function testAPolicyBelowOneAttemptCountsAsOne(): void {
		$uuid = $this->failedCall(['maxAttempts' => -3]);

		$result = $this->service(new RecordingDispatcher(503))->replay($uuid, 'beheerder');

		$this->assertTrue($this->records[$result['replay']]['deadLettered']);
		$this->assertCount(1, array_filter($this->records, static fn (array $r): bool => (($r['phase'] ?? '') === 'outbound-call')));
	}//end testAPolicyBelowOneAttemptCountsAsOne()

	/**
	 * A stored request with values that are not text, and no mask, is replayed as it was.
	 *
	 * @return void
	 */
	public function testARequestWithNonTextValuesIsReplayed(): void {
		$uuid = $this->failedCall();
		unset($this->records[$uuid]['replayRequest']);
		$this->records[$uuid]['request'] = ['method' => 'GET', 'endpoint' => '/zaken', 'query' => ['page' => 2, 'open' => true, 'filter' => null]];
		$dispatcher = new RecordingDispatcher(200);

		$result = $this->service($dispatcher)->replay($uuid, 'beheerder');

		$this->assertTrue($result['sent']);
		$this->assertSame(['page' => 2, 'open' => true, 'filter' => null], $dispatcher->sent[0]['request']['query']);
	}//end testARequestWithNonTextValuesIsReplayed()
}//end class
