<?php

/**
 * Golden characterization of the action dispatch of EventService::attemptDeliveryDispatch().
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Broker\BrokerPublication;
use OCA\Integriq\Broker\BrokerResult;
use OCA\Integriq\Broker\BrokerTransportInterface;
use OCA\Integriq\Broker\BrokerTransportRegistryInterface;
use OCA\Integriq\Exception\BrokerTransportException;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\JobService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Every action kind a subscription can carry, dispatched through
 * attemptDeliveryDispatch() and recorded against a golden file: each
 * collaborator call with its arguments, each saved message and the result.
 *
 * Regenerate the golden file on the code it must describe with
 * EVENT_ACTION_GOLDEN=1.
 */
#[CoversClass(\OCA\Integriq\Service\EventService::class)]
#[UsesClass(\OCA\Integriq\Service\Event\ActionDelivery::class)]
#[UsesClass(\OCA\Integriq\Broker\BrokerPublication::class)]
#[UsesClass(\OCA\Integriq\Broker\BrokerResult::class)]
class EventServiceActionDispatchGoldenTest extends TestCase {

	private const GOLDEN = __DIR__ . '/../../fixtures/event/action-dispatch.json';

	/**
	 * Every collaborator call, in order.
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $log = [];

	/**
	 * The current case.
	 *
	 * @var array<string, mixed>
	 */
	private array $case = [];

	/**
	 * Mask values that change between runs.
	 *
	 * @param mixed $value The value.
	 * @param string $key The key it sits under.
	 *
	 * @return mixed
	 */
	private function mask(mixed $value, string $key = ''): mixed {
		if (is_array($value) === true) {
			$masked = [];
			foreach ($value as $innerKey => $inner) {
				$masked[$innerKey] = $this->mask(value: $inner, key: (string)$innerKey);
			}

			return $masked;
		}

		if (preg_match('/At$|time|date|duration/i', $key) === 1 && $value !== null) {
			return '<' . gettype($value) . '>';
		}

		if (is_string($value) === true) {
			return preg_replace('/\d{4}-\d{2}-\d{2}T[0-9:.+\-Z]+/', '<date>', $value);
		}

		return $value;
	}//end mask()

	/**
	 * How the case answers one collaborator.
	 *
	 * @param string $name The collaborator call.
	 *
	 * @return string
	 */
	private function answer(string $name): string {
		return (string)($this->case['answers'][$name] ?? 'ok');
	}//end answer()

	/**
	 * The service over recording collaborators.
	 *
	 * @return EventService
	 */
	private function service(): EventService {
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null) {
				$register = $options?->register;
				$schema = $options?->schema;
				$this->log[] = ['or.find', $id, $schema];
				$answer = $this->answer('find.' . $schema);
				if ($answer === 'throws') {
					throw new RuntimeException('not found');
				}

				if ($answer === 'null') {
					return null;
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['name' => $schema . '-' . $id, 'location' => 'https://x.invalid'], $schema . '-' . $id);
			}
		);
		$objects->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->log[] = ['or.saveObject', $this->mask(value: $object), $schema, $uuid];
				return ObjectServiceMockBuilder::objectEntity($this, (array)$object, (string)$uuid);
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		foreach (['error', 'warning', 'info'] as $level) {
			$logger->method($level)->willReturnCallback(
				function ($message, array $context = []) use ($level) {
					$this->log[] = ['logger.' . $level, $message, array_keys($context)];
				}
			);
		}

		$sync = $this->createMock(SynchronizationService::class);
		$sync->method('synchronize')->willReturnCallback(
			function ($synchronization, ...$rest) {
				$traced = array_filter($rest, static fn ($argument): bool => $argument instanceof ExecutionTraceContext);
				$this->log[] = ['sync.synchronize', $synchronization->getUuid(), count($traced) > 0];
				if ($this->answer('synchronize') === 'throws') {
					throw new RuntimeException('sync broke');
				}

				return [];
			}
		);

		$jobs = $this->createMock(JobService::class);
		$jobs->method('executeJob')->willReturnCallback(
			function ($job, ...$rest) {
				$this->log[] = ['jobs.executeJob', $job->getUuid(), $rest];
				$answer = $this->answer('executeJob');
				if ($answer === 'throws') {
					throw new RuntimeException('job broke');
				}

				if ($answer === 'null') {
					return null;
				}

				if (str_starts_with($answer, 'level:') === true) {
					return ObjectServiceMockBuilder::objectEntity($this, ['level' => substr($answer, 6)], 'joblog-1');
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['status' => $answer], 'joblog-1');
			}
		);

		$flows = $this->createMock(originalClassName: EngineFlowRunnerInterface::class);
		$flows->method('runAsUser')->willReturnCallback(
			function ($flowId, $triggerSource, $runAs, $subject = []) {
				$this->log[] = ['flows.runAsUser', $flowId, $triggerSource, $runAs, $this->mask(value: $subject)];
				$answer = ($this->case['answers']['run'] ?? 'completed');
				if ($answer === 'throws') {
					throw new RuntimeException('run broke');
				}

				if ($runAs === '') {
					return ['status' => 422, 'data' => ['error' => 'No user'], 'reason' => 'No user to run the flow as: an administrator sets runAs'];
				}

				if ($answer === 'not-found') {
					return ['status' => 404, 'data' => ['error' => 'Flow not found']];
				}

				if ($answer === 'failed' || $answer === 'stopped') {
					return ['status' => 500, 'data' => ['uuid' => 'run-1', 'status' => $answer]];
				}

				return ['status' => 200, 'data' => ['uuid' => 'run-1', 'status' => $answer]];
			}
		);

		$call = $this->createMock(CallService::class);
		$call->method('call')->willReturnCallback(
			function ($source, $endpoint = '', $method = 'GET', $config = []) {
				$this->log[] = ['call.call', $source->getUuid(), $endpoint, $method, $this->mask(value: $config)];
				$answer = $this->answer('call');
				if ($answer === 'throws') {
					throw new RuntimeException('call broke');
				}

				$status = 200;
				if ($answer !== 'ok') {
					$status = (int)$answer;
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => $status, 'response' => ['statusCode' => $status, 'body' => '{}']], 'log-1');
			}
		);

		return new EventService(
			$objects,
			$this->createMock(IClientService::class),
			$logger,
			$this->createMock(WebhookSignatureService::class),
			$sync,
			$jobs,
			$call,
			$flows,
			brokerRegistry: $this->brokerRegistry(),
		);
	}//end service()

	/**
	 * A broker registry whose one transport answers as the case says, or none
	 * when the case names no publish answer.
	 *
	 * @return BrokerTransportRegistryInterface|null
	 */
	private function brokerRegistry(): ?BrokerTransportRegistryInterface {
		if (isset($this->case['answers']['publish']) === false) {
			return null;
		}

		$transport = $this->createMock(BrokerTransportInterface::class);
		$transport->method('publish')->willReturnCallback(
			function (BrokerPublication $publication, array $configuration) {
				$this->log[] = ['broker.publish', $publication->getTopic(), $configuration];
				$answer = $this->answer('publish');
				if ($answer === 'throws') {
					throw new RuntimeException('broker broke');
				}

				if ($answer === 'refused') {
					return BrokerResult::refused('b-1', 'no route', 312);
				}

				return BrokerResult::published('b-1', 'ref-1');
			}
		);

		$registry = $this->createMock(BrokerTransportRegistryInterface::class);
		$registry->method('get')->willReturnCallback(
			function (string $brokerId) use ($transport) {
				$this->log[] = ['broker.get', $brokerId];
				if ($this->answer('get') === 'throws') {
					throw new BrokerTransportException('unknown broker ' . $brokerId);
				}

				return $transport;
			}
		);

		return $registry;
	}//end brokerRegistry()

	/**
	 * The cases: subscription action, message data and collaborator answers.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function cases(): array {
		return [
			'no-subscription' => ['subscription' => null, 'answers' => ['find.subscription' => 'null']],
			'unknown-kind' => ['action' => ['kind' => 'carrier-pigeon']],
			'kind-not-array' => ['action' => 'webhookish', 'answers' => ['find.subscription' => 'null']],
			'sync-no-id' => ['action' => ['kind' => 'synchronization']],
			'sync-missing' => ['action' => ['kind' => 'synchronization', 'synchronizationId' => 's-1'], 'answers' => ['find.synchronization' => 'null']],
			'sync-find-throws' => ['action' => ['kind' => 'synchronization', 'synchronizationId' => 's-1'], 'answers' => ['find.synchronization' => 'throws']],
			'sync-runs' => ['action' => ['kind' => 'synchronization', 'synchronizationId' => 's-1']],
			'sync-fails' => ['action' => ['kind' => 'synchronization', 'synchronizationId' => 's-1'], 'answers' => ['synchronize' => 'throws']],
			'sync-retry-policy' => ['action' => ['kind' => 'synchronization'], 'retryPolicy' => ['maxRetries' => 1, 'initialDelaySeconds' => 5], 'message' => ['retryCount' => 1]],
			'job-no-id' => ['action' => ['kind' => 'job']],
			'job-missing' => ['action' => ['kind' => 'job', 'jobId' => 'j-1'], 'answers' => ['find.job' => 'null']],
			'job-runs' => ['action' => ['kind' => 'job', 'jobId' => 'j-1']],
			'job-null-log' => ['action' => ['kind' => 'job', 'jobId' => 'j-1'], 'answers' => ['executeJob' => 'null']],
			'job-fails' => ['action' => ['kind' => 'job', 'jobId' => 'j-1'], 'answers' => ['executeJob' => 'throws']],
			'notificaties-no-channel' => ['action' => ['kind' => 'notificaties']],
			'notificaties-no-source' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken']],
			'notificaties-source-missing' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken', 'sourceId' => 'src-1'], 'answers' => ['find.source' => 'null']],
			'notificaties-sends' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken', 'sourceId' => 'src-1', 'endpoint' => '/notificaties'], 'message' => ['eventId' => 'ev-1']],
			'notificaties-event-missing' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken', 'sourceId' => 'src-1'], 'message' => ['eventId' => 'ev-1'], 'answers' => ['find.event' => 'null']],
			'notificaties-500' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken', 'sourceId' => 'src-1'], 'message' => ['eventId' => 'ev-1'], 'answers' => ['call' => '500']],
			'notificaties-429' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken', 'sourceId' => 'src-1'], 'message' => ['eventId' => 'ev-1'], 'answers' => ['call' => '429']],
			'notificaties-call-throws' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken', 'sourceId' => 'src-1'], 'message' => ['eventId' => 'ev-1'], 'answers' => ['call' => 'throws']],
			'flow-no-id' => ['action' => ['kind' => 'flow']],
			'flow-missing' => ['action' => ['kind' => 'flow', 'flowId' => 'f-1', 'runAs' => 'operator'], 'answers' => ['run' => 'not-found']],
			'flow-runs' => [
				'action' => ['kind' => 'flow', 'flowId' => 'f-1', 'runAs' => 'operator'],
				'message' => ['eventId' => 'ev-1', 'payload' => ['zaak' => 'z-1']],
			],
			'flow-without-run-as' => ['action' => ['kind' => 'flow', 'flowId' => 'f-1'], 'message' => ['eventId' => 'ev-1']],
			'flow-run-fails' => ['action' => ['kind' => 'flow', 'flowId' => 'f-1', 'runAs' => 'operator'], 'answers' => ['run' => 'throws']],
			'flow-run-failed-status' => ['action' => ['kind' => 'flow', 'flowId' => 'f-1', 'runAs' => 'operator'], 'answers' => ['run' => 'failed']],
			'mapping-no-ids' => ['action' => ['kind' => 'mapping']],
			'broker-no-id' => ['action' => ['kind' => 'broker']],
			'broker-no-registry' => ['action' => ['kind' => 'broker', 'brokerId' => 'b-1', 'topic' => 't']],
			'broker-unknown-id' => ['action' => ['kind' => 'broker', 'brokerId' => 'b-1', 'topic' => 't'], 'answers' => ['publish' => 'ok', 'get' => 'throws']],
			'broker-published' => ['action' => ['kind' => 'broker', 'brokerId' => 'b-1', 'topic' => 't'], 'answers' => ['publish' => 'ok']],
			'broker-refused' => ['action' => ['kind' => 'broker', 'brokerId' => 'b-1', 'topic' => 't'], 'answers' => ['publish' => 'refused']],
			'broker-publish-throws' => ['action' => ['kind' => 'broker', 'brokerId' => 'b-1', 'topic' => 't'], 'answers' => ['publish' => 'throws']],
			'job-level-error' => ['action' => ['kind' => 'job', 'jobId' => 'j-1'], 'answers' => ['executeJob' => 'level:ERROR']],
			'job-find-throws' => ['action' => ['kind' => 'job', 'jobId' => 'j-1'], 'answers' => ['find.job' => 'throws']],
			'flow-find-null' => ['action' => ['kind' => 'flow', 'flowId' => '  ', 'runAs' => 'operator']],
			'flow-run-stopped' => ['action' => ['kind' => 'flow', 'flowId' => 'f-1', 'runAs' => 'operator'], 'answers' => ['run' => 'stopped']],
			'sync-retry-policy-capped' => ['action' => ['kind' => 'synchronization', 'synchronizationId' => 's-1'], 'retryPolicy' => ['maxRetries' => 2], 'message' => ['retryCount' => 1], 'answers' => ['synchronize' => 'throws']],
			'job-retry-policy' => ['action' => ['kind' => 'job'], 'retryPolicy' => ['maxRetries' => 1]],
			'flow-retry-policy' => ['action' => ['kind' => 'flow'], 'retryPolicy' => ['maxRetries' => 1]],
			'notificaties-retry-policy' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken', 'sourceId' => 'src-1'], 'retryPolicy' => ['maxRetries' => 1], 'answers' => ['find.source' => 'null']],
			'broker-retry-policy' => ['action' => ['kind' => 'broker', 'brokerId' => 'b-1', 'topic' => 't'], 'retryPolicy' => ['maxRetries' => 1], 'answers' => ['publish' => 'throws']],
			'broker-refused-retry-policy' => ['action' => ['kind' => 'broker', 'brokerId' => 'b-1', 'topic' => 't'], 'retryPolicy' => ['maxRetries' => 1], 'answers' => ['publish' => 'refused']],
			'notificaties-500-retry-policy' => ['action' => ['kind' => 'notificaties', 'channel' => 'zaken', 'sourceId' => 'src-1'], 'retryPolicy' => ['maxRetries' => 1], 'message' => ['eventId' => 'ev-1'], 'answers' => ['call' => '500']],
		];
	}//end cases()

	/**
	 * Run one case and describe what happened.
	 *
	 * @param array<string, mixed> $case The case.
	 *
	 * @return array<string, mixed>
	 */
	private function runCase(array $case): array {
		$this->case = $case;
		$this->log = [];
		$service = $this->service();

		$message = new ObjectEntity();
		$message->setUuid('msg-1');
		$message->setObject(array_merge(['status' => 'pending', 'subscription' => 'sub-1'], ($case['message'] ?? [])));

		$subscription = null;
		if (array_key_exists('subscription', $case) === false) {
			$subscription = new ObjectEntity();
			$subscription->setUuid('sub-1');
			$data = ['name' => 'sub', 'action' => ($case['action'] ?? null)];
			if (isset($case['retryPolicy']) === true) {
				$data['retryPolicy'] = $case['retryPolicy'];
			}

			$subscription->setObject($data);
		}

		$trace = new ExecutionTraceContext('golden');
		try {
			$method = new ReflectionMethod(EventService::class, 'attemptDeliveryDispatch');
			$outcome = ['return' => $method->invoke($service, $message, $subscription, $trace)];
		} catch (\Throwable $exception) {
			$outcome = ['throws' => get_class($exception), 'message' => $exception->getMessage()];
		}

		return ['outcome' => $outcome, 'log' => $this->log];
	}//end runCase()

	/**
	 * Every case behaves as the golden file records.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#scenario-a-failed-start-dead-letters-like-any-delivery
	 */
	public function testEveryCaseMatchesTheGoldenFile(): void {
		$actual = [];
		foreach ($this->cases() as $name => $case) {
			$actual[$name] = $this->runCase($case);
		}

		$encoded = json_encode($actual, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) . "\n";
		if (getenv('EVENT_ACTION_GOLDEN') === '1') {
			if (is_dir(dirname(self::GOLDEN)) === false) {
				mkdir(dirname(self::GOLDEN), 0777, true);
			}

			file_put_contents(self::GOLDEN, $encoded);
		}

		$this->assertSame(json_decode((string)file_get_contents(self::GOLDEN), true), json_decode($encoded, true));
	}//end testEveryCaseMatchesTheGoldenFile()
}//end class
