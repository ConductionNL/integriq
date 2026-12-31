<?php

/**
 * Unit tests for EventService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\JobService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService;
use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\EventDispatcher\IEventDispatcher;
use OCA\Integriq\Event\DeliveryConcludedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;

/**
 * Tests for the event processing and delivery service (OR cutover — no deleted Db types).
 */
class EventServiceTest extends TestCase {

	/**
	 * @var EventService
	 */
	private EventService $service;

	/**
	 * @var ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * @var IClientService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $clientService;

	/**
	 * @var SynchronizationService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $synchronizationService;

	/**
	 * @var JobService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $jobService;

	/**
	 * @var CallService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $callService;

	/**
	 * @var EngineFlowRunnerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $engineFlowRunner;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->synchronizationService = $this->createMock(SynchronizationService::class);
		$this->jobService = $this->createMock(JobService::class);
		$this->callService = $this->createMock(CallService::class);
		$this->engineFlowRunner = $this->createMock(EngineFlowRunnerInterface::class);

		$this->service = new EventService(
			$this->objectService,
			$this->clientService,
			$this->logger,
			new WebhookSignatureService($this->logger),
			$this->synchronizationService,
			$this->jobService,
			$this->callService,
			$this->engineFlowRunner,
		);
	}//end setUp()

	/**
	 * Test that the constructor instantiates EventService without errors.
	 *
	 * @return void
	 */
	public function testConstructorWiresDependencies(): void {
		$this->assertInstanceOf(EventService::class, $this->service);
	}//end testConstructorWiresDependencies()

	/**
	 * Deliver one message to a subscription through the private attemptDelivery().
	 *
	 * @param array $action The subscription's action block.
	 *
	 * @return bool
	 */
	private function deliverFlowAction(array $action): bool {
		$message = ObjectServiceMockBuilder::objectEntity($this, ['payload' => ['zaak' => 'z-1']], 'message-1');
		$subscription = ObjectServiceMockBuilder::objectEntity($this, ['action' => $action], 'sub-1');

		$method = new \ReflectionMethod(EventService::class, 'attemptDelivery');
		$method->setAccessible(true);

		return $method->invoke($this->service, $message, $subscription);
	}//end deliverFlowAction()

	/**
	 * `attemptDelivery()` runs an `action.kind = 'flow'` on OpenRegister's
	 * engine as the subscription's `action.runAs`, with the event payload as
	 * the subject, and is a success when the run answers 200;
	 * see flow-orchestration REQ-007c and retire-integriq-flow-schema 3.2 (decision
	 * 30 Nov 2026, option (b)).
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#scenario-a-file-event-starts-a-flow
	 *
	 * @return void
	 */
	public function testAttemptDeliveryDispatchesFlowActionOnSuccess(): void {
		$this->engineFlowRunner->expects($this->once())
			->method('runAsUser')
			->with('flow-1', 'event', 'flow-operator', ['zaak' => 'z-1'])
			->willReturn(['status' => 200, 'data' => ['status' => 'completed']]);

		$this->assertTrue(condition: $this->deliverFlowAction(action: ['kind' => 'flow', 'flowId' => 'flow-1', 'runAs' => 'flow-operator']));
	}//end testAttemptDeliveryDispatchesFlowActionOnSuccess()

	/**
	 * A `stopped` flow run (500 from the engine runner) is recorded as a
	 * delivery failure, subject to the same retry/dead-letter machinery as
	 * any other action kind.
	 *
	 * @return void
	 */
	public function testAttemptDeliveryDispatchesFlowActionOnFailure(): void {
		$this->engineFlowRunner->method('runAsUser')->willReturn(['status' => 500, 'data' => ['status' => 'stopped']]);

		$this->assertFalse(condition: $this->deliverFlowAction(action: ['kind' => 'flow', 'flowId' => 'flow-1', 'runAs' => 'flow-operator']));
	}//end testAttemptDeliveryDispatchesFlowActionOnFailure()

	/**
	 * A subscription without `action.runAs` hands the runner an empty uid, so
	 * the runner's refusal (no system context) becomes the delivery failure.
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 *
	 * @return void
	 */
	public function testAFlowActionWithoutRunAsIsRefused(): void {
		$this->engineFlowRunner->expects($this->once())
			->method('runAsUser')
			->with('flow-1', 'event', '')
			->willReturn(['status' => 422, 'data' => ['error' => 'No user'], 'reason' => 'No user to run the flow as: an administrator sets runAs']);

		$this->assertFalse(condition: $this->deliverFlowAction(action: ['kind' => 'flow', 'flowId' => 'flow-1']));
	}//end testAFlowActionWithoutRunAsIsRefused()

	/**
	 * A flow action without a flowId never reaches the engine.
	 *
	 * @return void
	 */
	public function testAFlowActionWithoutAFlowIdNeverRuns(): void {
		$this->engineFlowRunner->expects($this->never())->method('runAsUser');

		$this->assertFalse(condition: $this->deliverFlowAction(action: ['kind' => 'flow', 'runAs' => 'flow-operator']));
	}//end testAFlowActionWithoutAFlowIdNeverRuns()

	/**
	 * hasActiveSubscriptions() returns false when the register has zero
	 * active event_subscription objects — the CloudEventListener firehose
	 * gate's negative case.
	 *
	 * @return void
	 */
	public function testHasActiveSubscriptionsReturnsFalseWhenNone(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$this->assertFalse($this->service->hasActiveSubscriptions());
	}//end testHasActiveSubscriptionsReturnsFalseWhenNone()

	/**
	 * hasActiveSubscriptions() returns true when at least one active
	 * event_subscription exists.
	 *
	 * @return void
	 */
	public function testHasActiveSubscriptionsReturnsTrueWhenAtLeastOneActive(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'active'], 'sub-uuid');
		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);

		$this->assertTrue($this->service->hasActiveSubscriptions());
	}//end testHasActiveSubscriptionsReturnsTrueWhenAtLeastOneActive()

	/**
	 * Test that processEvent returns an empty array when there are no matching subscriptions.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-an-event-with-no-matching-subscriptions-produces-zero-messages
	 */
	public function testProcessEventReturnsEmptyArrayWhenNoSubscriptions(): void {
		// Arrange — no active subscriptions
		$this->objectService->method('findAll')
			->willReturn(['results' => [], 'total' => 0]);

		$eventEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['type' => 'com.example.created', 'source' => '/test'],
			'event-uuid-1'
		);

		// Act
		$messages = $this->service->processEvent($eventEntity);

		// Assert
		$this->assertIsArray($messages);
		$this->assertEmpty($messages);
	}//end testProcessEventReturnsEmptyArrayWhenNoSubscriptions()

	/**
	 * Test that deliverMessage returns false when no subscriptionId is set.
	 *
	 * @return void
	 */
	public function testDeliverMessageReturnsFalseWhenNoSubscriptionId(): void {
		// Arrange — message without subscriptionId
		$messageEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['payload' => ['key' => 'value']],
			'message-uuid-1'
		);

		// objectService::find should NOT be called since subscriptionId is null
		$this->objectService->expects($this->never())->method('find');

		// Act
		$result = $this->service->deliverMessage($messageEntity);

		// Assert
		$this->assertFalse($result);
	}//end testDeliverMessageReturnsFalseWhenNoSubscriptionId()

	/**
	 * Test that deliverMessage returns false when the subscription is not found (find returns null).
	 *
	 * @return void
	 */
	public function testDeliverMessageReturnsFalseWhenSubscriptionNotFound(): void {
		// Arrange — message with subscriptionId but subscription does not exist
		$messageEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['subscription' => 'missing-sub-uuid'],
			'message-uuid-2'
		);

		$this->objectService->method('find')->willReturn(null);

		// Act
		$result = $this->service->deliverMessage($messageEntity);

		// Assert
		$this->assertFalse($result);
	}//end testDeliverMessageReturnsFalseWhenSubscriptionNotFound()

	/**
	 * Test that processRetries returns 0 when there are no pending messages.
	 *
	 * @return void
	 */
	public function testProcessRetriesReturnsZeroWhenNoPendingMessages(): void {
		// Arrange
		$this->objectService->method('findAll')
			->willReturn(['results' => [], 'total' => 0]);

		// Act
		$count = $this->service->processRetries();

		// Assert
		$this->assertSame(0, $count);
	}//end testProcessRetriesReturnsZeroWhenNoPendingMessages()

	/**
	 * REQ-WHS-001: a subscription with a signingSecret produces a verifiable
	 * X-OpenConnector-Signature over the exact body bytes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-a-configured-subscription-receives-a-verifiable-signature
	 */
	public function testDeliverMessageSignsWhenSecretConfigured(): void {
		$secret = 'whsec_testsecret';
		$payload = ['type' => 'com.example.created', 'id' => 'abc'];

		$message = ObjectServiceMockBuilder::objectEntity(
			$this,
			['subscription' => 'sub-uuid', 'payload' => $payload],
			'msg-uuid'
		);
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'style' => 'push',
				'sink' => 'https://sink.example/hook',
				'protocolSettings' => ['signingSecret' => $secret],
			],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturn($subscription);
		$this->objectService->method('saveObject')->willReturn($message);

		$capturedHeaders = null;
		$capturedBody = null;
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('ok');

		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(
			function (string $url, array $opts) use (&$capturedHeaders, &$capturedBody, $response) {
				$capturedHeaders = $opts['headers'];
				$capturedBody = $opts['body'];
				return $response;
			}
		);
		$this->clientService->method('newClient')->willReturn($client);

		$this->service->deliverMessage($message);

		$this->assertArrayHasKey('X-OpenConnector-Signature', $capturedHeaders);
		$this->assertArrayHasKey('X-OpenConnector-Event-Id', $capturedHeaders);

		// Recompute the signature against the exact body bytes that were sent.
		$header = $capturedHeaders['X-OpenConnector-Signature'];
		$this->assertMatchesRegularExpression('/^t=\d+,v1=[0-9a-f]{64}$/', $header);

		preg_match('/t=(\d+),v1=([0-9a-f]+)/', $header, $m);
		$expected = hash_hmac('sha256', $m[1] . '.' . $capturedBody, $secret);
		$this->assertSame($expected, $m[2]);
	}//end testDeliverMessageSignsWhenSecretConfigured()

	/**
	 * ocon#147: deliverMessage MUST read its subscription in system context.
	 *
	 * `event_subscription.protocolSettings` is `writeOnly`, so OpenRegister's
	 * render boundary strips it from every `_rbac: true` read — signingSecret
	 * and headers included. The delivery engine is not a user reading a
	 * subscription; it is the engine signing an outbound push, so it must read
	 * with `_rbac: false` exactly as CallService reads a source's credential.
	 *
	 * Without this guard the regression is SILENT: dropping `_rbac: false`
	 * leaves every test above green (they stub find() regardless of arguments)
	 * while, on a real instance, the secret vanishes from the rendered read and
	 * every webhook goes out UNSIGNED. This asserts the argument, not the stub.
	 *
	 * @return void
	 */
	public function testDeliverMessageReadsSubscriptionInSystemContext(): void {
		$message = ObjectServiceMockBuilder::objectEntity(
			$this,
			['subscription' => 'sub-uuid', 'payload' => ['a' => 1]],
			'msg-uuid'
		);
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'pull'],
			'sub-uuid'
		);

		// PHPUnit hands a willReturnCallback a POSITIONAL list — the `name:`
		// bindings of a named-argument call site are not preserved — and it pads
		// that list with the DEFAULTS of every declared parameter, not only the
		// ones the caller supplied. This comment used to say the opposite, and
		// the assertion below pinned the whole list on the strength of it: when
		// the stub gained `$_audit` and `$_extend`, the captured list grew two
		// entries and this test failed while the property it protects was
		// untouched.
		//
		// So the SLOTS are asserted rather than the arity. The guarantee is
		// about which flags are false, and that is what is checked; a parameter
		// appended to the far end of the signature is not this test's business.
		$capturedArgs = null;
		$this->objectService->method('find')->willReturnCallback(
			function (...$args) use (&$capturedArgs, $subscription) {
				$args = LegacyObjectArgs::positional(method: 'find', args: $args);
				$capturedArgs = $args;
				return $subscription;
			}
		);

		$this->service->deliverMessage($message);

		$this->assertSame(
			['sub-uuid', 'integriq', 'event_subscription', false, false, false],
			array_slice(($capturedArgs ?? []), 0, 6),
			'deliverMessage must read the subscription RAW — the trailing false is _render: false. '
			. '_rbac: false alone is NOT enough (ocon#215, openregister#389): the writeOnly strip is no '
			. 'longer rbac-gated, so a rendered read loses protocolSettings and every push goes out UNSIGNED.'
		);
	}//end testDeliverMessageReadsSubscriptionInSystemContext()

	/**
	 * REQ-WHS-001 fail-open guard: a signing failure MUST NOT result in an
	 * unsigned delivery. `sign()` throwing (e.g. a future crypto failure)
	 * must abort before the HTTP POST — the client is never invoked — and
	 * the message is recorded as a failed delivery attempt, not silently
	 * sent unsigned.
	 *
	 * @return void
	 */
	public function testDeliverMessageNeverSendsUnsignedWhenSigningFails(): void {
		$message = ObjectServiceMockBuilder::objectEntity(
			$this,
			['subscription' => 'sub-uuid', 'payload' => ['a' => 1]],
			'msg-uuid'
		);
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'style' => 'push',
				'sink' => 'https://sink.example/hook',
				'protocolSettings' => ['signingSecret' => 'whsec_broken'],
			],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturn($subscription);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured, $message) {
				$captured = $object;
				return $message;
			}
		);

		$signatureService = $this->createMock(WebhookSignatureService::class);
		$signatureService->method('isRotationGraceActive')->willReturn(false);
		$signatureService->method('sign')->willThrowException(new \RuntimeException('signing failed'));

		$service = new EventService(
			$this->objectService,
			$this->clientService,
			$this->logger,
			$signatureService,
			$this->synchronizationService,
			$this->jobService,
			$this->callService,
			$this->engineFlowRunner,
		);

		// The HTTP client must never be asked for — no unsigned bytes leave
		// the process.
		$this->clientService->expects($this->never())->method('newClient');

		$result = $service->deliverMessage($message);

		$this->assertFalse($result);
		$this->assertSame('failed', $captured['status']);
		$this->assertSame(1, $captured['retryCount']);
	}//end testDeliverMessageNeverSendsUnsignedWhenSigningFails()

	/**
	 * REQ-WHS-001: a subscription without a signingSecret delivers unsigned.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-an-unconfigured-subscription-is-delivered-unsigned
	 */
	public function testDeliverMessageUnsignedWhenNoSecret(): void {
		$message = ObjectServiceMockBuilder::objectEntity(
			$this,
			['subscription' => 'sub-uuid', 'payload' => ['a' => 1]],
			'msg-uuid'
		);
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'push', 'sink' => 'https://sink.example/hook'],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturn($subscription);
		$this->objectService->method('saveObject')->willReturn($message);

		$capturedHeaders = null;
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('ok');
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(
			function (string $url, array $opts) use (&$capturedHeaders, $response) {
				$capturedHeaders = $opts['headers'];
				return $response;
			}
		);
		$this->clientService->method('newClient')->willReturn($client);

		$this->service->deliverMessage($message);

		$this->assertArrayNotHasKey('X-OpenConnector-Signature', $capturedHeaders);
	}//end testDeliverMessageUnsignedWhenNoSecret()

	/**
	 * Deliver one message for a subscription and capture what was sent and saved.
	 *
	 * @param array<string,mixed> $protocolSettings The subscription's protocol settings.
	 * @param int $status The status the sink answers.
	 *
	 * @return array{headers: array<string,mixed>, saved: array<string,mixed>}
	 */
	private function deliverCapturing(array $protocolSettings, int $status): array {
		$message = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'event' => '6a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
				'subscription' => '7b2c3d4e-5f6a-4b7c-9d8e-0f1a2b3c4d5e',
				'payload' => ['a' => 1],
				'status' => 'pending',
			],
			'msg-uuid'
		);
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'push', 'sink' => 'https://sink.example/hook', 'protocolSettings' => $protocolSettings],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturn($subscription);

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved, $message) {
				$args = LegacyObjectArgs::flatten(args: $args);
				$saved = ($args['object'] ?? $args[0]);
				return $message;
			}
		);

		$headers = [];
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn('ok');
		$response->method('getHeader')->willReturn('');
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(
			function (string $url, array $opts) use (&$headers, $response) {
				$headers = $opts['headers'];
				return $response;
			}
		);
		$this->clientService->method('newClient')->willReturn($client);

		$this->service->deliverMessage($message);

		return ['headers' => $headers, 'saved' => $saved];
	}//end deliverCapturing()

	/**
	 * REQ-SOW-003: a signed attempt records that it was signed, in a payload the register accepts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#requirement-an-unsigned-subscription-and-an-unsigned-attempt-are-marked-req-sow-003
	 */
	public function testASignedAttemptRecordsThatItWasSigned(): void {
		$result = $this->deliverCapturing(protocolSettings: ['signingSecret' => 'whsec_testsecret'], status: 200);

		$this->assertArrayHasKey('X-OpenConnector-Signature', $result['headers']);
		$this->assertTrue(end($result['saved']['attempts'])['signed']);
		// OpenRegister widens a non-required property's type to accept null
		// (ValidateObject's null-type widening); the helper does not, so the
		// success path's `nextAttempt: null` is dropped before validating.
		$this->assertSame([], RegisterSchemaValidator::errors('event_message', array_filter($result['saved'], static fn ($value): bool => $value !== null)));
	}//end testASignedAttemptRecordsThatItWasSigned()

	/**
	 * REQ-SOW-001/003: `unsigned` wins over a stored secret, and the failed attempt says it was unsigned.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#requirement-an-unsigned-subscription-and-an-unsigned-attempt-are-marked-req-sow-003
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-the-delivery-log-answers-the-receivers-question
	 */
	public function testAnUnsignedSubscriptionSendsNoSignatureAndTheAttemptSaysSo(): void {
		$result = $this->deliverCapturing(
			protocolSettings: [
				'signingSecret' => 'whsec_left_from_before',
				'unsigned' => ['reason' => 'receiver cannot verify HMAC yet', 'setBy' => 'beheerder', 'setAt' => '2026-09-29T08:00:00+02:00'],
			],
			status: 500
		);

		$this->assertArrayNotHasKey('X-OpenConnector-Signature', $result['headers']);
		$this->assertFalse(end($result['saved']['attempts'])['signed']);
		// OpenRegister widens a non-required property's type to accept null
		// (ValidateObject's null-type widening); the helper does not, so the
		// success path's `nextAttempt: null` is dropped before validating.
		$this->assertSame([], RegisterSchemaValidator::errors('event_message', array_filter($result['saved'], static fn ($value): bool => $value !== null)));
	}//end testAnUnsignedSubscriptionSendsNoSignatureAndTheAttemptSaysSo()

	/**
	 * Configure the HTTP client mock to return a response with the given status,
	 * body and optional Retry-After header on the next post() call.
	 *
	 * @param integer $statusCode HTTP status code to return.
	 * @param string $body Response body.
	 * @param string $retryAfter Retry-After header value (empty when absent).
	 *
	 * @return void
	 */
	private function stubHttpResponse(int $statusCode, string $body = 'ok', string $retryAfter = ''): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($statusCode);
		$response->method('getBody')->willReturn($body);
		$response->method('getHeader')->willReturnCallback(
			static function (string $key) use ($retryAfter): string {
				if (strtolower($key) === 'retry-after') {
					return $retryAfter;
				}

				return '';
			}
		);

		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturn($response);

		$this->clientService->method('newClient')->willReturn($client);
	}//end stubHttpResponse()

	/**
	 * Configure the HTTP client mock so that post() throws (transport failure).
	 *
	 * @param string $message The exception message.
	 *
	 * @return void
	 */
	private function stubHttpThrows(string $message = 'connection timeout'): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new \Exception($message));
		$this->clientService->method('newClient')->willReturn($client);
	}//end stubHttpThrows()

	/**
	 * Wire objectService->find to return a push subscription and capture the
	 * single saveObject payload into $captured by reference.
	 *
	 * @param array $messageBody The message body for the entity under test.
	 * @param array|null $captured Receives the saved object array by reference.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity The message entity.
	 */
	private function pushMessage(array $messageBody, ?array &$captured) {
		$message = ObjectServiceMockBuilder::objectEntity($this, $messageBody, 'msg-uuid');

		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'push', 'sink' => 'https://sink.example/hook'],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturn($subscription);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured, $message) {
				$captured = $object;
				return $message;
			}
		);

		return $message;
	}//end pushMessage()

	/**
	 * REQ-002 success path: a 2xx delivery marks the message delivered, sets
	 * nextAttempt=null, and appends a success attempt entry.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-2xx-delivery-marks-the-message-delivered
	 */
	public function testDeliverMessageSuccessMarksDelivered(): void {
		$this->stubHttpResponse(200, 'pong');
		$captured = null;
		$message = $this->pushMessage(['subscription' => 'sub-uuid', 'payload' => ['a' => 1]], $captured);

		$result = $this->service->deliverMessage($message);

		$this->assertTrue($result);
		$this->assertSame('delivered', $captured['status']);
		$this->assertNull($captured['nextAttempt']);
		$this->assertSame(200, $captured['deliveryResponse']['statusCode']);
		$this->assertCount(1, $captured['attempts']);
		$this->assertSame(200, $captured['attempts'][0]['statusCode']);
		// appendAttempt() OMITS a null error rather than writing it — the
		// schema types attempts[].error as string and OpenRegister refuses
		// null for a nested array-item property (see appendAttempt()).
		$this->assertArrayNotHasKey('error', $captured['attempts'][0]);
	}//end testDeliverMessageSuccessMarksDelivered()

	/**
	 * REQ-002 failure path: a non-2xx response increments retryCount, sets
	 * status=failed, schedules a ~60s backoff, and appends an attempt entry.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-a-failed-delivery-increments-retrycount-and-schedules-a-backoff-retry
	 */
	public function testDeliverMessageFailureSchedulesBackoff(): void {
		$this->stubHttpResponse(500, 'boom');
		$captured = null;
		$message = $this->pushMessage(['subscription' => 'sub-uuid', 'retryCount' => 0], $captured);

		$result = $this->service->deliverMessage($message);

		$this->assertFalse($result);
		$this->assertSame('failed', $captured['status']);
		$this->assertSame(1, $captured['retryCount']);
		$this->assertNotEmpty($captured['lastAttempt']);

		$last = strtotime($captured['lastAttempt']);
		$next = strtotime($captured['nextAttempt']);
		// 60s * 4^(1-1) = 60s.
		$this->assertEqualsWithDelta(60, ($next - $last), 5);

		$this->assertCount(1, $captured['attempts']);
		$this->assertSame(500, $captured['attempts'][0]['statusCode']);
	}//end testDeliverMessageFailureSchedulesBackoff()

	/**
	 * REQ-002: Retry-After delays the next attempt beyond the backoff step.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-retry-after-delays-the-next-attempt-beyond-the-backoff
	 */
	public function testDeliverMessageRetryAfterWins(): void {
		$this->stubHttpResponse(429, 'slow down', '600');
		$captured = null;
		$message = $this->pushMessage(['subscription' => 'sub-uuid', 'retryCount' => 0], $captured);

		$this->service->deliverMessage($message);

		$last = strtotime($captured['lastAttempt']);
		$next = strtotime($captured['nextAttempt']);
		// 600s header beats the 60s backoff step.
		$this->assertEqualsWithDelta(600, ($next - $last), 5);
	}//end testDeliverMessageRetryAfterWins()

	/**
	 * REQ-002 terminal transition: the final failed attempt abandons the
	 * message with nextAttempt=null.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-the-final-failed-attempt-transitions-the-message-to-terminal-abandoned
	 */
	public function testDeliverMessageFinalAttemptAbandons(): void {
		$this->stubHttpResponse(503, 'down');
		$captured = null;
		// retryCount 4 -> incremented to 5 == maxRetries default.
		$message = $this->pushMessage(['subscription' => 'sub-uuid', 'retryCount' => 4], $captured);

		$result = $this->service->deliverMessage($message);

		$this->assertFalse($result);
		$this->assertSame('abandoned', $captured['status']);
		$this->assertSame(5, $captured['retryCount']);
		$this->assertNull($captured['nextAttempt']);
	}//end testDeliverMessageFinalAttemptAbandons()

	/**
	 * REQ-006: a transport exception appends an attempt entry with a non-null
	 * error and a null statusCode.
	 *
	 * @return void
	 */
	public function testDeliverMessageExceptionRecordsErrorAttempt(): void {
		$this->stubHttpThrows('dns failure');
		$captured = null;
		$message = $this->pushMessage(['subscription' => 'sub-uuid', 'retryCount' => 0], $captured);

		$result = $this->service->deliverMessage($message);

		$this->assertFalse($result);
		$this->assertSame('failed', $captured['status']);
		$this->assertCount(1, $captured['attempts']);
		// A transport failure has no HTTP status by definition, and
		// appendAttempt() OMITS the key rather than writing null — writing
		// null used to fail schema validation and abort the retry sweep.
		$this->assertArrayNotHasKey('statusCode', $captured['attempts'][0]);
		$this->assertNotNull($captured['attempts'][0]['error']);
	}//end testDeliverMessageExceptionRecordsErrorAttempt()

	/**
	 * REQ-002 sweep: processRetries selects due failed messages and skips
	 * not-yet-due ones, terminal ones, and over-cap ones.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-the-sweep-retries-failed-messages-whose-nextattempt-has-passed
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-processretries-respects-the-maxretries-cap
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-delivered-and-abandoned-messages-are-never-swept
	 */
	public function testProcessRetriesSelectionMatrix(): void {
		$past = (new \DateTime('-1 hour'))->format('c');
		$future = (new \DateTime('+1 hour'))->format('c');

		$rows = [
			// due failed — eligible.
			['status' => 'failed', 'retryCount' => 2, 'nextAttempt' => $past, 'subscription' => 'sub-uuid'],
			// not yet due — skipped.
			['status' => 'failed', 'retryCount' => 1, 'nextAttempt' => $future, 'subscription' => 'sub-uuid'],
			// over cap — skipped.
			['status' => 'failed', 'retryCount' => 5, 'nextAttempt' => $past, 'subscription' => 'sub-uuid'],
			// terminal — must never be returned by the query, but guard anyway.
			['status' => 'abandoned', 'retryCount' => 5, 'nextAttempt' => null, 'subscription' => 'sub-uuid'],
			['status' => 'delivered', 'retryCount' => 1, 'nextAttempt' => null, 'subscription' => 'sub-uuid'],
		];

		$entities = [];
		foreach ($rows as $idx => $row) {
			$entities[] = ObjectServiceMockBuilder::objectEntity($this, $row, 'm-' . $idx);
		}

		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'push', 'sink' => 'https://sink.example/hook'],
			'sub-uuid'
		);

		$this->objectService->method('findAll')->willReturn(['results' => $entities, 'total' => count($entities)]);
		$this->objectService->method('find')->willReturn($subscription);

		// Count writes by what they DO, not merely that saveObject was reached:
		// the sweep now also writes when it dead-letters an exhausted message,
		// and counting every write would conflate the two.
		$delivered = 0;
		$abandoned = 0;
		$this->stubHttpResponse(200, 'ok');
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$delivered, &$abandoned, $entities) {
				if (($object['status'] ?? '') === 'abandoned') {
					$abandoned++;
				} else {
					$delivered++;
				}

				return $entities[0];
			}
		);

		$count = $this->service->processRetries(5);

		// Only the single due, under-cap, non-terminal failed message is delivered.
		$this->assertSame(1, $count);
		$this->assertSame(1, $delivered);

		// The over-cap message is now DEAD-LETTERED rather than silently skipped.
		// Skipping left it in `failed` for ever, re-selected and re-skipped by
		// every subsequent pass, and never reaching a state an operator could
		// filter on.
		$this->assertSame(1, $abandoned, 'an exhausted message must reach a terminal state');
	}//end testProcessRetriesSelectionMatrix()

	/**
	 * REQ-DLR-003: replaying an abandoned message resets it to pending, stamps
	 * the operator, preserves attempts[], and re-enters delivery.
	 *
	 * @return void
	 */
	public function testReplayMessageResetsAndStamps(): void {
		$captured = null;

		$abandoned = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'status' => 'abandoned',
				'retryCount' => 5,
				'subscription' => 'sub-uuid',
				'attempts' => [['at' => 'x', 'statusCode' => 503, 'error' => null]],
			],
			'msg-uuid'
		);

		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'push', 'sink' => 'https://sink.example/hook'],
			'sub-uuid'
		);

		// find() is called: (1) replayMessage load, then deliverMessage->find
		// subscription, then final re-load. Return the abandoned message first,
		// subscription on the style lookup, then the (reset) message.
		$this->objectService->method('find')->willReturnCallback(
			function (string $id, ?ObjectFindOptions $options = null) use ($abandoned, $subscription) {
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === 'event_subscription') {
					return $subscription;
				}

				return $abandoned;
			}
		);

		$this->stubHttpResponse(200, 'ok');
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured, $abandoned) {
				// Capture the reset (first) save; ignore the delivery save.
				if ($captured === null) {
					$captured = $object;
				}

				return $abandoned;
			}
		);

		$this->service->replayMessage('msg-uuid', 'alice');

		$this->assertSame('pending', $captured['status']);
		$this->assertSame(0, $captured['retryCount']);
		$this->assertSame('alice', $captured['replayedBy']);
		$this->assertNotEmpty($captured['replayedAt']);
		// attempts[] preserved.
		$this->assertCount(1, $captured['attempts']);
	}//end testReplayMessageResetsAndStamps()

	/**
	 * A replayed failed delivery is signed exactly as a first delivery is: the
	 * replayed POST carries a signature that verifies under the subscription's
	 * current secret over the bytes that were sent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#scenario-a-replayed-delivery-is-signed-like-a-first-one
	 */
	public function testAReplayedDeliveryIsSignedLikeAFirstOne(): void {
		$secret = 'current-secret';
		$failed = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'status' => 'failed',
				'retryCount' => 3,
				'subscription' => 'sub-uuid',
				'payload' => ['type' => 'nl.example.event', 'id' => 'e-1'],
				'attempts' => [['at' => 'x', 'statusCode' => 503, 'error' => null]],
			],
			'msg-uuid'
		);
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'push', 'sink' => 'https://sink.example/hook', 'protocolSettings' => ['signingSecret' => $secret]],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturnCallback(
			static fn (string $id, ?ObjectFindOptions $options = null) => ($options?->schema === 'event_subscription' ? $subscription : $failed)
		);
		$this->objectService->method('saveObject')->willReturn($failed);

		$posts = [];
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('ok');
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(
			function (string $url, array $opts) use (&$posts, $response) {
				$posts[] = $opts;
				return $response;
			}
		);
		$this->clientService->method('newClient')->willReturn($client);

		$this->service->replayMessage('msg-uuid', 'alice');

		$this->assertCount(1, $posts, 'the replay re-enters delivery once');
		$header = ($posts[0]['headers']['X-OpenConnector-Signature'] ?? '');
		$this->assertMatchesRegularExpression('/^t=\d+,v1=[0-9a-f]{64}$/', $header);
		preg_match('/t=(\d+),v1=([0-9a-f]+)/', $header, $m);
		$this->assertSame(hash_hmac('sha256', $m[1] . '.' . $posts[0]['body'], $secret), $m[2]);
		$this->assertSame('msg-uuid', $posts[0]['headers']['X-OpenConnector-Event-Id']);
	}//end testAReplayedDeliveryIsSignedLikeAFirstOne()

	/**
	 * REQ-DLR-003: replaying a delivered message is rejected with a state error.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-replaying-a-delivered-message-is-rejected
	 */
	public function testReplayMessageRejectsDeliveredState(): void {
		$delivered = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'delivered', 'subscription' => 'sub-uuid'],
			'msg-uuid'
		);
		$this->objectService->method('find')->willReturn($delivered);

		$this->expectException(\OCA\Integriq\Exception\InvalidMessageStateException::class);
		$this->service->replayMessage('msg-uuid', 'alice');
	}//end testReplayMessageRejectsDeliveredState()

	/**
	 * REQ-DLR-004: discard sets the terminal discarded state with an audit
	 * stamp and nextAttempt=null.
	 *
	 * @return void
	 */
	public function testDiscardMessageMarksDiscarded(): void {
		$captured = null;

		$abandoned = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'abandoned', 'subscription' => 'sub-uuid'],
			'msg-uuid'
		);
		$this->objectService->method('find')->willReturn($abandoned);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured, $abandoned) {
				$captured = $object;
				return $abandoned;
			}
		);

		$this->service->discardMessage('msg-uuid', 'bob');

		$this->assertSame('discarded', $captured['status']);
		$this->assertNull($captured['nextAttempt']);
		$this->assertSame('bob', $captured['discardedBy']);
		$this->assertNotEmpty($captured['discardedAt']);
	}//end testDiscardMessageMarksDiscarded()

	/**
	 * REQ-DLR-004: discard on a pending message is rejected.
	 *
	 * @return void
	 */
	public function testDiscardMessageRejectsPendingState(): void {
		$pending = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'pending', 'subscription' => 'sub-uuid'],
			'msg-uuid'
		);
		$this->objectService->method('find')->willReturn($pending);

		$this->expectException(\OCA\Integriq\Exception\InvalidMessageStateException::class);
		$this->service->discardMessage('msg-uuid', 'bob');
	}//end testDiscardMessageRejectsPendingState()

	/**
	 * emitCloudEvent persists an `event` object carrying the given type/source/subject/data
	 * and fans it out via processEvent — @spec peppol-access-point-connector REQ-004.
	 *
	 * @return void
	 */
	public function testEmitCloudEventPersistsAndProcesses(): void {
		$captured = null;
		$eventEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['type' => 'nl.conduction.peppol.delivery.status', 'source' => '/peppol/transmissions/tx-1'],
			'event-uuid-1'
		);

		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured, $eventEntity) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$captured = $object;
				return $eventEntity;
			}
		);
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$messages = $this->service->emitCloudEvent(
			'nl.conduction.peppol.delivery.status',
			'/peppol/transmissions/tx-1',
			'tx-1',
			['transmissionId' => 'AP-TX-123', 'status' => 'sent']
		);

		$this->assertIsArray($messages);
		$this->assertSame('nl.conduction.peppol.delivery.status', $captured['type']);
		$this->assertSame('/peppol/transmissions/tx-1', $captured['source']);
		$this->assertSame('tx-1', $captured['subject']);
		$this->assertSame('AP-TX-123', $captured['data']['transmissionId']);
	}//end testEmitCloudEventPersistsAndProcesses()

	/**
	 * Run a private EventService method on the service under test.
	 *
	 * @param string $method The method name.
	 * @param mixed  ...$args The arguments.
	 *
	 * @return mixed
	 */
	private function invokePrivate(string $method, mixed ...$args): mixed {
		return (new \ReflectionMethod(EventService::class, $method))->invoke($this->service, ...$args);
	}//end invokePrivate()

	/**
	 * getSelfSchemaIds logs a schema slug it cannot resolve and still answers the ones it can.
	 *
	 * @return void
	 */
	public function testGetSelfSchemaIdsSkipsASlugThatFailsToResolve(): void {
		$row = new ObjectEntity();
		$row->setSchema('42');
		$this->objectService->method('findAll')->willReturnCallback(
			static function (array $config) use ($row): array {
				if ($config['filters']['schema'] === 'event') {
					throw new \Exception('db down');
				}

				return ['results' => [$row, ['not' => 'an entity']]];
			}
		);
		$this->logger->expects($this->once())->method('warning')
			->with('[EventService] could not resolve own schema id for "event": db down');

		$this->assertSame(['42'], $this->service->getSelfSchemaIds());
	}//end testGetSelfSchemaIdsSkipsASlugThatFailsToResolve()

	/**
	 * processEvent logs a failure to read the subscriptions and rethrows it.
	 *
	 * @return void
	 */
	public function testProcessEventLogsAndRethrowsAFailure(): void {
		$failure = new \Exception('subscriptions unreadable');
		$this->objectService->method('findAll')->willThrowException($failure);
		$this->logger->expects($this->once())->method('error')
			->with('Failed to process event: subscriptions unreadable', $this->callback(
				static fn (array $context): bool => $context['exception'] === $failure && is_array($context['event'])
			));

		$this->expectExceptionObject($failure);
		$this->service->processEvent(ObjectServiceMockBuilder::objectEntity($this, ['type' => 't'], 'ev-1'));
	}//end testProcessEventLogsAndRethrowsAFailure()

	/**
	 * processQueuedEvents skips an event that can no longer be read, and with none left reads no subscriptions.
	 *
	 * @return void
	 */
	public function testProcessQueuedEventsSkipsAnEventThatIsGone(): void {
		$this->objectService->method('find')->willThrowException(new \Exception('gone'));
		$this->objectService->expects($this->never())->method('findAll');
		$this->logger->expects($this->once())->method('info')
			->with('[EventService] queued event ev-gone no longer exists; skipped');

		$this->assertSame(0, $this->service->processQueuedEvents(['ev-gone']));
	}//end testProcessQueuedEventsSkipsAnEventThatIsGone()

	/**
	 * A subscription matches only an event of one of its types and from its source.
	 *
	 * @return void
	 */
	public function testSubscriptionMatchesOnTypeAndSource(): void {
		$event = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'object.created', 'source' => '/register/1'], 'ev-1');
		$cases = [
			[['types' => ['object.updated']], false],
			[['types' => ['object.created'], 'source' => '/register/2'], false],
			[['types' => ['object.created'], 'source' => '/register/1'], true],
			[[], true],
		];

		foreach ($cases as [$subscriptionData, $expected]) {
			$subscription = ObjectServiceMockBuilder::objectEntity($this, $subscriptionData, 'sub-1');
			$this->assertSame($expected, $this->invokePrivate('doesEventMatchSubscription', $event, $subscription), json_encode($subscriptionData));
		}
	}//end testSubscriptionMatchesOnTypeAndSource()

	/**
	 * The exact, prefix, suffix and expression filter dialects each reject an event that does not satisfy them.
	 *
	 * @return void
	 */
	public function testEachFilterDialectRejectsANonMatchingEvent(): void {
		$event = ['type' => 'object.created', 'source' => '/register/1', 'count' => 3];
		$cases = [
			[[['exact' => ['type' => 'object.created']]], true],
			[[['exact' => ['type' => 'object.updated']]], false],
			[[['prefix' => ['source' => '/register/']]], true],
			[[['prefix' => ['source' => '/schema/']]], false],
			[[['suffix' => ['type' => '.created']]], true],
			[[['suffix' => ['type' => '.deleted']]], false],
			[[['expression' => 'count > 2']], true],
			[[['expression' => 'count > 5']], false],
			[[['exact' => ['type' => 'object.created']], ['expression' => 'count > 2', 'prefix' => ['source' => '/x']]], false],
			[[['unknown-dialect' => ['type' => 'nope']]], true],
		];

		foreach ($cases as [$filters, $expected]) {
			$this->assertSame($expected, $this->invokePrivate('evaluateFilters', $event, $filters), json_encode($filters));
		}
	}//end testEachFilterDialectRejectsANonMatchingEvent()

	/**
	 * Retry-After is read as delta seconds or as an HTTP date; anything else is ignored.
	 *
	 * @return void
	 */
	public function testRetryAfterIsReadAsSecondsOrAnHttpDate(): void {
		$this->assertSame(120, $this->invokePrivate('parseRetryAfter', ' 120 '));
		$this->assertNull($this->invokePrivate('parseRetryAfter', ''));
		$this->assertNull($this->invokePrivate('parseRetryAfter', 'not a date at all'));
		$this->assertSame(0, $this->invokePrivate('parseRetryAfter', gmdate('D, d M Y H:i:s \G\M\T', time() - 3600)));

		$future = $this->invokePrivate('parseRetryAfter', gmdate('D, d M Y H:i:s \G\M\T', time() + 600));
		$this->assertGreaterThanOrEqual(595, $future);
		$this->assertLessThanOrEqual(600, $future);
	}//end testRetryAfterIsReadAsSecondsOrAnHttpDate()

	/**
	 * A message that names no subscription is not delivered and nothing is looked up.
	 *
	 * @return void
	 */
	public function testAMessageWithoutASubscriptionIsNotDelivered(): void {
		$this->objectService->expects($this->never())->method('find');
		$this->objectService->expects($this->never())->method('saveObject');

		$message = ObjectServiceMockBuilder::objectEntity($this, ['payload' => []], 'message-1');
		$this->assertFalse($this->invokePrivate('attemptDelivery', $message));
	}//end testAMessageWithoutASubscriptionIsNotDelivered()

	/**
	 * A mapping action object without an id is not looked up.
	 *
	 * @return void
	 */
	public function testAMappingActionObjectWithoutAnIdIsNull(): void {
		$this->objectService->expects($this->never())->method('find');

		$this->assertNull($this->invokePrivate('findMappingActionObject', '', 'source'));
	}//end testAMappingActionObjectWithoutAnIdIsNull()

	/**
	 * A listener failing on DeliveryConcludedEvent is logged and does not escape.
	 *
	 * @return void
	 */
	public function testAFailingDeliveryConcludedListenerIsLogged(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('dispatchTyped')
			->with($this->callback(
				static fn (DeliveryConcludedEvent $event): bool => $event->getSourceApp() === 'dossiq'
					&& $event->getCorrelationId() === 'corr-1'
					&& $event->getError() === 'remote said no'
					&& $event->getAttempts() === 2
					&& $event->getStatus() === DeliveryConcludedEvent::STATUS_ABANDONED
			))
			->willThrowException(new \RuntimeException('listener broke'));
		$this->logger->expects($this->once())->method('error')
			->with('DeliveryConcludedEvent dispatch failed: listener broke', $this->callback(
				static fn (array $context): bool => $context['messageId'] === 'message-1' && $context['sourceApp'] === 'dossiq'
			));

		$service = new EventService(
			objectService: $this->objectService,
			clientService: $this->clientService,
			logger: $this->logger,
			signatureService: new WebhookSignatureService($this->logger),
			synchronizationService: $this->synchronizationService,
			jobService: $this->jobService,
			callService: $this->callService,
			engineFlowRunner: $this->engineFlowRunner,
			eventDispatcher: $dispatcher,
		);
		$messageData = [
			'error' => 'remote said no',
			'attempts' => [['at' => 'a'], ['at' => 'b']],
			'payload' => ['data' => ['delivery' => ['sourceApp' => 'dossiq', 'correlationId' => 'corr-1']]],
		];

		(new \ReflectionMethod(EventService::class, 'dispatchDeliveryConcluded'))->invoke(
			$service,
			ObjectServiceMockBuilder::objectEntity($this, $messageData, 'message-1'),
			$messageData,
			DeliveryConcludedEvent::STATUS_ABANDONED,
			'2026-12-07T10:00:00+00:00'
		);
	}//end testAFailingDeliveryConcludedListenerIsLogged()

	/**
	 * The retry ceiling of a message comes from its subscription, and falls back to the default when it cannot be read.
	 *
	 * @return void
	 */
	public function testTheRetryCeilingComesFromTheSubscription(): void {
		$this->objectService->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(new \RuntimeException('down')),
			null,
			ObjectServiceMockBuilder::objectEntity($this, ['retryPolicy' => ['maxRetries' => 9]], 'sub-1')
		);

		$this->assertSame(5, $this->invokePrivate('maxRetriesForMessage', []));
		$this->assertSame(5, $this->invokePrivate('maxRetriesForMessage', ['subscription' => 'sub-1']));
		$this->assertSame(5, $this->invokePrivate('maxRetriesForMessage', ['subscription' => 'sub-1']));
		$this->assertSame(9, $this->invokePrivate('maxRetriesForMessage', ['subscription' => 'sub-1']));
	}//end testTheRetryCeilingComesFromTheSubscription()

	/**
	 * A failure to abandon an exhausted message is logged and the sweep carries on.
	 *
	 * @return void
	 */
	public function testAFailureToAbandonAnExhaustedMessageIsLogged(): void {
		$message = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'failed', 'retryCount' => 7], 'message-1');
		$this->objectService->method('findAll')->willReturn(['results' => [$message]]);
		$this->objectService->expects($this->once())->method('saveObject')->willThrowException(new \RuntimeException('disk full'));
		$this->logger->expects($this->never())->method('warning');
		$this->logger->expects($this->once())->method('error')
			->with('Could not abandon exhausted event message "message-1": disk full');

		$this->assertSame(0, $this->service->processRetries());
	}//end testAFailureToAbandonAnExhaustedMessageIsLogged()

	/**
	 * A pending message as the pull reads it.
	 *
	 * @param string $uuid    The message id.
	 * @param string $created Its `created` time.
	 *
	 * @return ObjectEntity The message.
	 */
	private function pendingMessage(string $uuid, string $created): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending', 'created' => $created], $uuid);
	}//end pendingMessage()

	/**
	 * #1276: the first page reads oldest first without a created bound, and an
	 * empty page answers a null cursor.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-an-empty-result-returns-a-null-cursor
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-a-pull-call-without-a-cursor-returns-the-first-page
	 */
	public function testPullEventsReadsOldestFirstAndAnEmptyPageHasNoCursor(): void {
		$this->objectService->expects($this->once())->method('findAll')
			->with(
				[
					'filters' => [
						'register' => 'integriq',
						'schema' => 'event_message',
						'subscription' => 'sub-1',
						'status' => 'pending',
					],
					'sort' => ['created' => 'ASC'],
					'limit' => 10,
				],
				false,
				false
			)
			->willReturn(['results' => []]);

		$this->assertSame(
			['messages' => [], 'cursor' => null],
			$this->service->pullEvents(ObjectServiceMockBuilder::objectEntity($this, [], 'sub-1'), 10, null)
		);
	}//end testPullEventsReadsOldestFirstAndAnEmptyPageHasNoCursor()

	/**
	 * #1276: the cursor carries the last second and the ids sent in it, so the
	 * next page reads from that second on and repeats nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-a-pull-call-without-a-cursor-returns-the-first-page
	 */
	public function testPullEventsPagesOnCreatedWithoutRepeatsOrSkips(): void {
		$a = $this->pendingMessage('a', '2026-12-08T10:00:00+00:00');
		$b = $this->pendingMessage('b', '2026-12-08T10:00:01+00:00');
		$c = $this->pendingMessage('c', '2026-12-08T10:00:01+00:00');
		$d = $this->pendingMessage('d', '2026-12-08T10:00:02+00:00');
		$calls = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use (&$calls, $a, $b, $c, $d) {
				$calls[] = $config;
				$from = ($config['filters']['created']['gte'] ?? '');
				$rows = array_values(
					array_filter(
						[$a, $b, $c, $d],
						fn (ObjectEntity $row): bool => $row->getObject()['created'] >= $from
					)
				);
				return ['results' => array_slice($rows, 0, $config['limit'])];
			}
		);

		$subscription = ObjectServiceMockBuilder::objectEntity($this, [], 'sub-1');
		$first = $this->service->pullEvents($subscription, 2, null);
		$second = $this->service->pullEvents($subscription, 2, $first['cursor']);
		$third = $this->service->pullEvents($subscription, 2, $second['cursor']);

		$ids = fn (array $page): array => array_map(fn (ObjectEntity $row): string => $row->getUuid(), $page['messages']);
		$this->assertSame(['a', 'b'], $ids($first));
		$this->assertSame(['c', 'd'], $ids($second));
		$this->assertSame([], $ids($third));
		$this->assertNull($third['cursor']);
		$this->assertSame(['gte' => '2026-12-08T10:00:01+00:00'], $calls[1]['filters']['created']);
		$this->assertSame(3, $calls[1]['limit']);
		$this->assertArrayNotHasKey('id', $calls[1]['filters']);
	}//end testPullEventsPagesOnCreatedWithoutRepeatsOrSkips()

	/**
	 * #1276: pages that stay within one second carry forward every id sent in it.
	 *
	 * @return void
	 */
	public function testPullEventsWithinOneSecondCarriesTheSentIdsForward(): void {
		$rows = [
			$this->pendingMessage('a', '2026-12-08T10:00:00+00:00'),
			$this->pendingMessage('b', '2026-12-08T10:00:00+00:00'),
			$this->pendingMessage('c', '2026-12-08T10:00:00+00:00'),
		];
		$limits = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use (&$limits, $rows) {
				$limits[] = $config['limit'];
				return ['results' => array_slice($rows, 0, $config['limit'])];
			}
		);

		$subscription = ObjectServiceMockBuilder::objectEntity($this, [], 'sub-1');
		$first = $this->service->pullEvents($subscription, 1, null);
		$second = $this->service->pullEvents($subscription, 1, $first['cursor']);
		$third = $this->service->pullEvents($subscription, 1, $second['cursor']);

		$this->assertSame('a', $first['messages'][0]->getUuid());
		$this->assertSame('b', $second['messages'][0]->getUuid());
		$this->assertSame('c', $third['messages'][0]->getUuid());
		$this->assertSame([1, 2, 3], $limits, 'the second-page cursor still names a, so the third read skips a and b');
		$decoded = json_decode(base64_decode(strtr($second['cursor'], '-_', '+/')), true);
		$this->assertSame(['a', 'b'], $decoded['s']);
	}//end testPullEventsWithinOneSecondCarriesTheSentIdsForward()

	/**
	 * #1276: a cursor this app did not write (an old uuid cursor) reads from the start.
	 *
	 * @return void
	 */
	public function testPullEventsReadsAForeignCursorFromTheStart(): void {
		$this->objectService->expects($this->once())->method('findAll')
			->with($this->callback(fn (array $config): bool => isset($config['filters']['created']) === false && $config['limit'] === 5))
			->willReturn(['results' => [$this->pendingMessage('a', '2026-12-08T10:00:00+00:00')]]);

		$page = $this->service->pullEvents(ObjectServiceMockBuilder::objectEntity($this, [], 'sub-1'), 5, 'message-9');

		$this->assertCount(1, $page['messages']);
		$this->assertIsString($page['cursor']);
	}//end testPullEventsReadsAForeignCursorFromTheStart()
}//end class
