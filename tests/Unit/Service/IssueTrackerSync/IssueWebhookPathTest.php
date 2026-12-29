<?php

/**
 * Tests for the webhook path and the case store of the issue-tracker sync.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\CodeActivity\CodeActivityStore;
use OCA\Integriq\Service\CodeActivity\CodeActivityRecorder;
use OCA\Integriq\Service\CodeActivity\CodeActivityCaseLinker;
use OCA\Integriq\BackgroundJob\IssueTrackerPollJob;
use OCA\Integriq\Controller\IssueTrackerWebhookController;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCA\Integriq\Service\IssueTrackerSync\GitHubAdapterFactory;
use OCA\Integriq\Service\AppRegistration\AppRegistrationReader;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueMapper;
use OCA\Integriq\Service\IssueTrackerSync\InboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\InboundOutcome;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssuePoller;
use OCA\Integriq\Service\IssueTrackerSync\IssuePollRunner;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\Integriq\Service\IssueTrackerSync\IssueWebhookReceiver;
use OCA\Integriq\Service\IssueTrackerSync\OpenRegisterIssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\PollCursors;
use OCA\Integriq\Service\IssueTrackerSync\ProcessedDeliveries;
use OCA\Integriq\Tests\Helpers\PhpInputStream;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteWriterInterface;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * REQ-ITS-001 and REQ-ITS-003 on the webhook path (controller, receiver), the OpenRegister case
 * store, and the polling job's wiring (REQ-ITS-004).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class IssueWebhookPathTest extends TestCase {
	use SyncStateDoubles;

	/**
	 * A receiver over an in-memory store and the given configuration.
	 *
	 * @param string                    $config   The stored configuration JSON.
	 * @param CodeActivityRecorder|null $activity The code-activity recorder, if any.
	 *
	 * @return IssueWebhookReceiver
	 */
	private function receiver(string $config='{"repositories":["example-org/example-repo"],"defaultCaseType":"issue"}', ?CodeActivityRecorder $activity=null): IssueWebhookReceiver {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn($config);
		$store = $this->createMock(originalClassName: IssueCaseStore::class);
		$store->method('save')->willReturn('case-1');
		$sync = new InboundIssueSync(
			store: $store,
			mapper: new IssueCaseMapper(),
			deliveries: new ProcessedDeliveries(cacheFactory: $this->createMock(originalClassName: ICacheFactory::class)),
			state: $this->syncState(),
		);

		return new IssueWebhookReceiver(
			mapper: new GitHubIssueMapper(),
			sync: $sync,
			settings: new IssueSyncSettings(appConfig: $appConfig),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			activity: $activity
		);
	}//end receiver()

	/**
	 * A push delivery goes to the code-activity recorder with the stored configuration; without
	 * a recorder it is skipped as before.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-a-mapped-author-s-commits-and-pull-requests-become-events
	 */
	public function testAPushDeliveryIsRecordedAsCodeActivity(): void {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->expects($this->once())->method('saveObject')->willReturn($this->createMock(originalClassName: ObjectEntity::class));
		$activity = new CodeActivityRecorder(
			linker: new CodeActivityCaseLinker(cases: $this->createMock(originalClassName: IssueCaseStore::class)),
			store: new CodeActivityStore(objectService: $objects)
		);
		$config   = '{"repositories":["example-org/example-repo"],"defaultCaseType":"issue","userMap":{"alice-gh":"alice"}}';
		$delivery = [
			'headers' => ['x-github-event' => 'push', 'x-github-delivery' => 'd-1'],
			'body'    => (string) json_encode(value: ['repository' => ['full_name' => 'example-org/example-repo'], 'commits' => [['message' => 'x', 'author' => ['username' => 'alice-gh']]]]),
		];
		$never    = function (callable $apply): never {
			$this->fail('A push is not an issue event and must not reach the issue sync.');
		};

		$answer  = $this->receiver(config: $config, activity: $activity)->answer(delivery: $delivery, deliver: $never);
		$without = $this->receiver(config: $config)->answer(delivery: $delivery, deliver: $never);

		$this->assertSame(['status' => 200, 'data' => ['result' => 'code-activity', 'recorded' => 1]], $answer);
		$this->assertSame('skipped', $without['data']['result']);
	}//end testAPushDeliveryIsRecordedAsCodeActivity()

	/**
	 * A controller over a gate that lets the delivery through, or answers with its own response.
	 *
	 * @param WebhookGateInterface $gate     The gate.
	 * @param IssueWebhookReceiver $receiver The receiver.
	 * @param string               $event    The X-GitHub-Event header.
	 *
	 * @return IssueTrackerWebhookController
	 */
	private function controller(WebhookGateInterface $gate, IssueWebhookReceiver $receiver, string $event='issues'): IssueTrackerWebhookController {
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getHeader')->willReturnMap([['X-GitHub-Event', $event], ['X-GitHub-Delivery', 'd-1']]);

		return new IssueTrackerWebhookController(appName: 'integriq', request: $request, gate: $gate, receiver: $receiver);
	}//end controller()

	/**
	 * A gate that identifies every delivery and runs its operation.
	 *
	 * @return WebhookGateInterface
	 */
	private function openGate(): WebhookGateInterface {
		$gate = $this->createMock(originalClassName: WebhookGateInterface::class);
		$gate->method('identify')->willReturn(new DsoIdentity(account: $this->createMock(originalClassName: IUser::class), consumerUuid: 'c-1'));
		$gate->method('deliver')->willReturnCallback(static fn (DsoIdentity $identity, callable $operation): mixed => $operation());
		$gate->method('notStored')->willReturn(new JSONResponse(['error' => 'not stored'], Http::STATUS_SERVICE_UNAVAILABLE));

		return $gate;
	}//end openGate()

	/**
	 * The receiver parses a recorded payload and applies it to a case.
	 *
	 * @return void
	 */
	public function testTheReceiverParsesAndAppliesADelivery(): void {
		$receiver = $this->receiver();
		$event    = $receiver->parse(
			headers: ['X-GitHub-Event' => 'issues', 'X-GitHub-Delivery' => 'd-1'],
			body: (string) file_get_contents(filename: __DIR__.'/../../../fixtures/github-issues/issues.opened.json')
		);
		$this->assertNotNull(actual: $event);

		$this->assertSame(expected: InboundOutcome::CREATED, actual: $receiver->apply(event: $event)->result);
	}//end testTheReceiverParsesAndAppliesADelivery()

	/**
	 * The gate's own answer (a bad signature, say) is returned as is.
	 *
	 * @return void
	 */
	public function testTheControllerReturnsTheGatesRefusal(): void {
		$refusal = new JSONResponse(['error' => 'signature'], Http::STATUS_UNAUTHORIZED);
		$gate    = $this->createMock(originalClassName: WebhookGateInterface::class);
		$gate->method('identify')->willReturn($refusal);

		$this->assertSame(expected: $refusal, actual: $this->controller(gate: $gate, receiver: $this->receiver())->github());
	}//end testTheControllerReturnsTheGatesRefusal()

	/**
	 * A body that is not JSON is a 400; the request body in a unit test is empty.
	 *
	 * @return void
	 */
	public function testTheControllerRefusesABodyThatIsNotAnEvent(): void {
		$response = $this->controller(gate: $this->openGate(), receiver: $this->receiver())->github();

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
	}//end testTheControllerRefusesABodyThatIsNotAnEvent()

	/**
	 * An event type the sync does not handle is answered 200 and skipped.
	 *
	 * @return void
	 */
	public function testTheControllerSkipsAnUnhandledEvent(): void {
		$response = $this->controller(gate: $this->openGate(), receiver: $this->receiver(), event: 'ping')->github();

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(expected: InboundOutcome::SKIPPED, actual: $response->getData()['result']);
	}//end testTheControllerSkipsAnUnhandledEvent()

	/**
	 * A signed delivery is applied and its outcome answered; a failure to store it is the gate's 503.
	 *
	 * @return void
	 */
	public function testTheControllerAppliesADeliveryOrAnswersNotStored(): void {
		$body = (string) file_get_contents(filename: __DIR__.'/../../../fixtures/github-issues/issues.opened.json');
		$failingGate = $this->createMock(originalClassName: WebhookGateInterface::class);
		$failingGate->method('identify')->willReturn(new DsoIdentity(account: $this->createMock(originalClassName: IUser::class), consumerUuid: 'c-1'));
		$failingGate->method('deliver')->willThrowException(new RuntimeException('database gone'));
		$failingGate->method('notStored')->willReturn(new JSONResponse(['error' => 'not stored'], Http::STATUS_SERVICE_UNAVAILABLE));

		try {
			PhpInputStream::serve(body: $body);
			$applied = $this->controller(gate: $this->openGate(), receiver: $this->receiver())->github();
			PhpInputStream::serve(body: $body);
			$notSaved = $this->controller(gate: $failingGate, receiver: $this->receiver())->github();
		} finally {
			PhpInputStream::restore();
		}

		$this->assertSame(expected: Http::STATUS_OK, actual: $applied->getStatus());
		$this->assertSame(expected: InboundOutcome::CREATED, actual: $applied->getData()['result']);
		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $notSaved->getStatus());
	}//end testTheControllerAppliesADeliveryOrAnswersNotStored()

	/**
	 * The case store finds a case by its external reference, as an entity or a plain row.
	 *
	 * @return void
	 */
	public function testTheCaseStoreFindsACaseByItsReference(): void {
		$entity = new ObjectEntity();
		$entity->setObject(['externalReference' => 'github:example-org/example-repo#42', 'title' => 'T']);
		$entity->setUuid('uuid-42');
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('findAll')->willReturnOnConsecutiveCalls(
			['results' => [$entity]],
			[['externalReference' => 'github:example-org/example-repo#43', 'id' => 'uuid-43'], 'not a row'],
			['results' => []]
		);
		$store  = new OpenRegisterIssueCaseStore(objectService: $objects, notes: $this->createMock(originalClassName: NoteWriterInterface::class));
		$config = IssueSyncConfig::fromArray(data: []);

		$found = $store->findByReference(config: $config, reference: 'github:example-org/example-repo#42');
		$this->assertSame(expected: 'uuid-42', actual: $found['id']);
		$found = $store->findByReference(config: $config, reference: 'github:example-org/example-repo#43');
		$this->assertSame(expected: 'uuid-43', actual: $found['id']);
		$this->assertNull(actual: $store->findByReference(config: $config, reference: 'github:example-org/example-repo#44'));
	}//end testTheCaseStoreFindsACaseByItsReference()

	/**
	 * The case store saves through OpenRegister and files a note under the mapped user, or as the
	 * webhook's account without one.
	 *
	 * @return void
	 */
	public function testTheCaseStoreSavesAndFilesNotes(): void {
		$saved = new ObjectEntity();
		$saved->setUuid('uuid-new');
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->expects($this->once())->method('saveObject')->willReturn($saved);
		$notes = $this->createMock(originalClassName: NoteWriterInterface::class);
		$notes->expects($this->once())->method('createNote');
		$notes->expects($this->once())->method('postNote');
		$store = new OpenRegisterIssueCaseStore(objectService: $objects, notes: $notes);

		$savedId = $store->save(config: IssueSyncConfig::fromArray(data: []), case: ['fields' => ['title' => 'T'], 'id' => null]);
		$this->assertSame(expected: 'uuid-new', actual: $savedId);
		$store->addNote(caseId: 'uuid-new', note: ['message' => 'm', 'userId' => null]);
		$store->addNote(caseId: 'uuid-new', note: ['message' => 'm', 'userId' => 'admin']);
	}//end testTheCaseStoreSavesAndFilesNotes()

	/**
	 * An update writes the tracker fields over the stored case: OpenRegister's save replaces the
	 * object, and a case saved without its own fields lost its status and was refused by dossiq for
	 * a renumbered generated identifier (found by the Newman run of section 3 on a stack with dossiq).
	 *
	 * @return void
	 */
	public function testAnUpdateKeepsTheCasesOwnFields(): void {
		$stored = new ObjectEntity();
		$stored->setObject(['identifier' => '2026-1', 'status' => 'status-uuid', 'title' => 'Old']);
		$saved = new ObjectEntity();
		$saved->setUuid('uuid-42');
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturnOnConsecutiveCalls($stored, null);
		$written = [];
		$objects->expects($this->exactly(count: 2))->method('saveObject')
			->willReturnCallback(
				function (array $object) use ($saved, &$written): ObjectEntity {
					$written[] = $object;
					return $saved;
				}
			);
		$store = new OpenRegisterIssueCaseStore(objectService: $objects, notes: $this->createMock(originalClassName: NoteWriterInterface::class));
		$config = IssueSyncConfig::fromArray(data: []);

		$this->assertSame(expected: 'uuid-42', actual: $store->save(config: $config, case: ['fields' => ['title' => 'New'], 'id' => 'uuid-42']));
		$store->save(config: $config, case: ['fields' => ['title' => 'New'], 'id' => 'uuid-gone']);

		$this->assertSame(expected: ['identifier' => '2026-1', 'status' => 'status-uuid', 'title' => 'New'], actual: $written[0]);
		$this->assertSame(expected: ['title' => 'New'], actual: $written[1]);
	}//end testAnUpdateKeepsTheCasesOwnFields()

	/**
	 * The job logs a report when something ran and swallows a failure, naming only its class.
	 *
	 * @return void
	 */
	public function testThePollJobLogsItsRun(): void {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('{"repositories":["example-org/example-repo"]}');
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$logger->expects($this->never())->method('error');
		$runner = new IssuePollRunner(
			settings: new IssueSyncSettings(appConfig: $appConfig),
			adapters: new GitHubAdapterFactory(credentials: new AppRegistrationReader(container: $this->createMock(originalClassName: ContainerInterface::class)), logger: $logger),
			poller: new IssuePoller(
				inbound: new InboundIssueSync(
					store: $this->createMock(originalClassName: IssueCaseStore::class),
					mapper: new IssueCaseMapper(),
					deliveries: new ProcessedDeliveries(cacheFactory: $this->createMock(originalClassName: ICacheFactory::class)),
					state: $this->syncState(),
				),
				cursors: new PollCursors(appConfig: $appConfig),
				logger: $logger
			)
		);
		$job = new IssueTrackerPollJob(time: $this->createMock(originalClassName: ITimeFactory::class), runner: $runner, logger: $logger);

		$job->run(argument: null);
	}//end testThePollJobLogsItsRun()

	/**
	 * A run that throws is logged by class, and cron goes on.
	 *
	 * @return void
	 */
	public function testThePollJobSwallowsAFailure(): void {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willThrowException(new RuntimeException('config store down'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with($this->stringContains(string: 'RuntimeException'));
		$runner = new IssuePollRunner(
			settings: new IssueSyncSettings(appConfig: $appConfig),
			adapters: new GitHubAdapterFactory(credentials: new AppRegistrationReader(container: $this->createMock(originalClassName: ContainerInterface::class)), logger: $logger),
			poller: new IssuePoller(
				inbound: new InboundIssueSync(
					store: $this->createMock(originalClassName: IssueCaseStore::class),
					mapper: new IssueCaseMapper(),
					deliveries: new ProcessedDeliveries(cacheFactory: $this->createMock(originalClassName: ICacheFactory::class)),
					state: $this->syncState(),
				),
				cursors: new PollCursors(appConfig: $appConfig),
				logger: $logger
			)
		);

		(new IssueTrackerPollJob(time: $this->createMock(originalClassName: ITimeFactory::class), runner: $runner, logger: $logger))->run(argument: null);
	}//end testThePollJobSwallowsAFailure()

	/**
	 * A host-locked broker credential (not a string) is refused.
	 *
	 * @return void
	 */
	public function testAHostLockedCredentialIsRefused(): void {
		$broker = new class {
			/**
			 * The broker's resolve call.
			 *
			 * @param string $id    The credential id.
			 * @param string $appId The calling app.
			 *
			 * @return object
			 */
			public function resolveInjectable(string $id, string $appId): object {
				return new \stdClass();
			}//end resolveInjectable()
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'host-locked');
		(new AppRegistrationReader(container: $container))->read(credentialId: 'cred-1');
	}//end testAHostLockedCredentialIsRefused()

	/**
	 * Credential JSON that is not an object is refused.
	 *
	 * @return void
	 */
	public function testACredentialThatIsNotAnObjectIsRefused(): void {
		$this->expectException(exception: RuntimeException::class);
		AppRegistrationReader::decode(secret: '"text"');
	}//end testACredentialThatIsNotAnObjectIsRefused()
}//end class
