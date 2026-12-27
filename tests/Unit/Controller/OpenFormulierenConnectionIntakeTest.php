<?php

/**
 * The Open Formulieren intake acts as its connection's account.
 *
 * Runs the real path: OpenFormulierenController, the real
 * OpenFormulierenConnection, the real DestinationSubmitter and
 * OpenRegister's own `runAs()` (copied into the ObjectService stub) over a
 * real active-user slot. The world's ObjectService refuses a write without
 * the right, as OpenRegister does, and records the uid active at each write.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#requirement-the-intake-acts-as-the-open-formulieren-connections-account-req-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\OpenFormulierenController;
use OCA\Integriq\Service\Dso\DsoConnectionAlerts;
use OCA\Integriq\Service\OpenFormulieren\AttachingSubmitter;
use OCA\Integriq\Service\OpenFormulieren\AttachmentHandover;
use OCA\Integriq\Service\OpenFormulieren\DestinationSubmitter;
use OCA\Integriq\Service\OpenFormulieren\FormFieldMapper;
use OCA\Integriq\Tests\Helpers\DsoConnectionWorld;
use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Exception\FormSubmitRefusedException;
use OCA\OpenRegister\Service\Form\FormSubmission;
use OCA\OpenRegister\Service\Form\FormSubmitServiceInterface;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Signed submissions without a login, stored as the connection's account.
 */
class OpenFormulierenConnectionIntakeTest extends TestCase {
	use DsoConnectionWorld;

	/**
	 * The world's ObjectService.
	 *
	 * @var ORObjectService
	 */
	private ORObjectService $objectService;

	/**
	 * Every alert sent: reason and channel.
	 *
	 * @var list<array{reason: string, channel: string}>
	 */
	private array $alerted = [];


	/**
	 * The submission payload the request carries.
	 *
	 * @var array<string, mixed>
	 */
	private array $payload = [];

	/**
	 * The signature header the request carries.
	 *
	 * @var string
	 */
	private string $signature = '';

	/**
	 * Every create OpenRegister's submit path made: key, writes, payload, the session's uid.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $created = [];

	/**
	 * Answer every submit with this status instead of creating, when set.
	 *
	 * @var int|null
	 */
	private ?int $refuseWith = null;

	/**
	 * A world with one Open Formulieren connection whose account holds the rights,
	 * and an enabled form mapping that every authenticated account can read.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->resetWorld();
		$this->addAccount(uid: 'of-intake', grants: ['create', 'update']);
		$this->addOpenFormulierenConsumer(userId: 'of-intake');
		$this->addOther(
			schema: 'openformulieren_form_mapping',
			uuid: 'mapping-melding',
			data: [
				'formSlug' => 'melding',
				'isEnabled' => true,
				'fieldMapping' => [
					'title' => ['type' => 'template', 'value' => 'Melding: {{onderwerp}}'],
					'summary' => ['type' => 'from', 'value' => 'toelichting'],
					'channel' => ['type' => 'const', 'value' => 'web'],
				],
			],
			adminOnly: false
		);
		$this->objectService = $this->buildWorldObjectService();
		$this->alerted = [];
		$this->created = [];
		$this->refuseWith = null;

		// PHPUnit's CLI request body is empty, so a signature over '' is valid.
		$this->signature = $this->signOpenFormulieren('');
		$this->payload = [
			'form' => ['slug' => 'melding'],
			'submission' => ['uuid' => 'of-sub-1', 'submittedAt' => '2026-10-04T20:00:00+02:00'],
			'values' => ['onderwerp' => 'Losse tegel', 'toelichting' => 'Bij nummer 1'],
			'auth' => ['plugin' => 'digid', 'bsn' => '999999990'],
			'attachments' => [['key' => 'foto', 'url' => 'https://files.example/foto.jpg', 'filename' => 'foto.jpg']],
		];

	}//end setUp()

	/**
	 * Build the controller over the real connection and submit path.
	 *
	 * @return OpenFormulierenController The controller.
	 */
	private function controller(): OpenFormulierenController {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(
			fn (string $name): string => ($name === 'X-OpenFormulieren-Signature' ? $this->signature : '')
		);
		$request->method('getParams')->willReturnCallback(fn (): array => $this->payload);

		$alerts = $this->createMock(DsoConnectionAlerts::class);
		$alerts->method('notify')->willReturnCallback(
			function (string $reason, string $channel = 'dso'): bool {
				$this->alerted[] = ['reason' => $reason, 'channel' => $channel];
				return true;
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new OpenFormulierenController(
			'integriq',
			$request,
			$this->buildWorldOpenFormulierenConnection(objectService: $this->objectService),
			$alerts,
			$l10n,
			new NullLogger(),
			new AttachingSubmitter(
				submitter: new DestinationSubmitter(
					objectService: $this->objectService,
					fieldMapper: new FormFieldMapper(),
					formSubmit: $this->formSubmit(),
					userSession: $this->worldSession,
					dispatcher: $this->createMock(originalClassName: IEventDispatcher::class)
				),
				attachments: new AttachmentHandover(jobList: $this->createMock(originalClassName: IJobList::class), logger: new NullLogger()),
				userSession: $this->worldSession
			)
		);

	}//end controller()

	/**
	 * OpenRegister's submit path as this world sees it: one case per idempotency
	 * key, created as whoever the session holds at that moment.
	 *
	 * @return FormSubmitServiceInterface
	 */
	private function formSubmit(): FormSubmitServiceInterface {
		$fake = $this->createMock(FormSubmitServiceInterface::class);
		$fake->method('submit')->willReturnCallback(
			function (FormSubmission $submission, ?string $key = null): array {
				if ($this->refuseWith !== null) {
					throw new FormSubmitRefusedException('Refused', $this->refuseWith);
				}

				foreach ($this->created as $index => $earlier) {
					if ($earlier['key'] === $key) {
						return ['reference' => 'CASE-' . ($index + 1), 'id' => 'case-' . ($index + 1)];
					}
				}

				$this->created[] = [
					'key' => $key,
					'writes' => $submission->writes,
					'payload' => $submission->payload,
					'uid' => $this->worldSession->getUser()?->getUID(),
				];

				return ['reference' => 'CASE-' . count($this->created), 'id' => 'case-' . count($this->created)];
			}
		);

		return $fake;
	}//end formSubmit()

	/**
	 * The submissions the world holds.
	 *
	 * @return list<ObjectEntity> The stored submissions.
	 */
	private function submissions(): array {
		return array_values(array_map(static fn (array $stored): ObjectEntity => $stored['entity'], $this->worldSubmissions));

	}//end submissions()

	/**
	 * A signed submit without a login creates its case as the connection's
	 * account, in the same request, and stages no submission.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-the-case-is-created-as-the-configured-account
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-a-valid-submit-returns-the-case-reference
	 *
	 * @spec openspec/specs/consumer-management/spec.md#scenario-a-valid-open-formulieren-signature-resolves-to-the-consumer-s-account
	 *
	 * @spec openspec/specs/consumer-management/spec.md#scenario-a-valid-open-formulieren-signature-resolves-to-the-consumers-account
	 */
	public function testASignedSubmissionCreatesItsCaseAsTheConnectionAccount(): void {
		$this->assertNull($this->worldSession->getUser(), 'precondition: no login');

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame('CASE-1', $response->getData()['reference']);
		$this->assertCount(1, $this->created);
		$this->assertSame('of-sub-1', $this->created[0]['key'], 'the submission id is the idempotency key');
		$this->assertSame('of-intake', $this->created[0]['uid'], 'the case is created as the connection account');
		$this->assertSame(
			['title' => 'Melding: Losse tegel', 'summary' => 'Bij nummer 1', 'channel' => 'web', 'externalReference' => 'of-sub-1'],
			$this->created[0]['payload']
		);
		$this->assertSame(['dossiq', 'case'], [$this->created[0]['writes'][0]['register'], $this->created[0]['writes'][0]['schema']]);
		$this->assertSame([], $this->submissions(), 'no openformulieren_submission is staged');
		$this->assertNull($this->worldSession->getUser(), 'the previous (anonymous) user is restored');
		$this->assertSame([], $this->alerted);

	}//end testASignedSubmissionCreatesItsCaseAsTheConnectionAccount()

	/**
	 * The control: the inbound path writes no `openformulieren_submission` at all.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#requirement-an-open-formulieren-submit-must-create-its-case-in-the-inbound-request-req-010
	 */
	public function testTheInboundPathWritesNoSubmissionObject(): void {
		$this->controller()->inbound();

		$writes = array_filter($this->worldWrites, static fn (array $write): bool => $write['schema'] === 'openformulieren_submission');
		$this->assertSame([], $writes);
		$this->assertCount(1, $this->created);

	}//end testTheInboundPathWritesNoSubmissionObject()

	/**
	 * A bad signature answers 401 and writes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-invalid-signature-is-rejected
	 */
	public function testABadSignatureAnswers401AndWritesNothing(): void {
		$this->signature = 't=' . time() . ',v1=' . str_repeat('0', 64);

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame('invalid signature', $response->getData()['error']);
		$this->assertSame([], $this->worldWrites);

	}//end testABadSignatureAnswers401AndWritesNothing()

	/**
	 * No signature header at all answers 401 and writes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-missing-signature-is-rejected
	 */
	public function testAMissingSignatureAnswers401AndWritesNothing(): void {
		$this->signature = '';

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame([], $this->worldWrites);
		$this->assertSame([], $this->created);

	}//end testAMissingSignatureAnswers401AndWritesNothing()

	/**
	 * No Open Formulieren connection: 503, nothing written, admins alerted.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#scenario-no-active-source-configured-fails-closed
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-no-active-source-configured-fails-closed
	 */
	public function testNoConnectionAnswers503AndWritesNothing(): void {
		$this->worldConsumers = [];

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('openformulieren_connection_not_configured', $response->getData()['error']);
		$this->assertSame([], $this->worldWrites);
		$this->assertSame([['reason' => 'no_connection', 'channel' => 'openformulieren']], $this->alerted);

	}//end testNoConnectionAnswers503AndWritesNothing()

	/**
	 * A connection without an account: 503, nothing written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#scenario-a-missing-account-fails-loud
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-a-missing-account-fails-loud
	 */
	public function testAConnectionWithoutAnAccountAnswers503(): void {
		$this->addOpenFormulierenConsumer(userId: '');

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('openformulieren_account_unavailable', $response->getData()['error']);
		$this->assertSame([], $this->worldWrites);
		$this->assertSame('no_account', $this->alerted[0]['reason']);

	}//end testAConnectionWithoutAnAccountAnswers503()

	/**
	 * A disabled account: 503, nothing written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#scenario-a-missing-account-fails-loud
	 */
	public function testADisabledAccountAnswers503(): void {
		$this->addAccount(uid: 'of-intake', grants: ['create', 'update'], enabled: false);

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('openformulieren_account_unavailable', $response->getData()['error']);
		$this->assertSame([], $this->worldWrites);

	}//end testADisabledAccountAnswers503()

	/**
	 * An account without create on the enabled mapping's destination writes
	 * nothing; create alone is enough, nothing is updated later.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#scenario-an-account-without-rights-writes-nothing-half
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-an-account-without-create-on-a-destination-writes-nothing
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-an-account-without-rights-writes-nothing
	 * @spec openspec/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-account-must-hold-create-on-each-active-mappings-destination-schema-req-011
	 */
	public function testAnAccountWithoutCreateOnTheDestinationWritesNothing(): void {
		$this->addAccount(uid: 'of-intake', grants: ['read', 'update']);

		$response = $this->controller()->inbound();

		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		$this->assertSame(expected: 'openformulieren_account_lacks_rights', actual: $response->getData()['error']);
		$this->assertSame(expected: [], actual: $this->worldWrites, message: 'no case is left behind');
		$this->assertSame(expected: [], actual: $this->created);

		$this->addAccount(uid: 'of-intake', grants: ['create']);
		$this->assertSame(expected: Http::STATUS_CREATED, actual: $this->controller()->inbound()->getStatus(), message: 'create alone is enough');

	}//end testAnAccountWithoutCreateOnTheDestinationWritesNothing()

	/**
	 * Rights that cannot be checked fail closed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#scenario-an-account-without-rights-writes-nothing-half
	 */
	public function testRightsThatCannotBeCheckedFailClosed(): void {
		$this->worldHasPermissionHandler = false;

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('openformulieren_account_lacks_rights', $response->getData()['error']);
		$this->assertSame([], $this->worldWrites);

	}//end testRightsThatCannotBeCheckedFailClosed()

	/**
	 * Two Open Formulieren connections: the intake does not guess.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#scenario-no-active-source-configured-fails-closed
	 */
	public function testTwoConnectionsAnswer503(): void {
		$this->addOpenFormulierenConsumer(userId: 'of-intake', uuid: 'consumer-of-2');

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('openformulieren_connection_not_configured', $response->getData()['error']);
		$this->assertSame([], $this->worldWrites);

	}//end testTwoConnectionsAnswer503()

	/**
	 * A destination that cannot be written now answers 503 so the sender retries.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-a-submission-that-was-not-stored-is-answered-with-503
	 */
	public function testARefusedWriteAnswers503(): void {
		$this->refuseWith = 503;

		$response = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('submission_not_stored', $response->getData()['error']);
		$this->assertSame([], $this->created);
		$this->assertSame([['reason' => 'submission_not_stored', 'channel' => 'openformulieren']], $this->alerted);

	}//end testARefusedWriteAnswers503()

	/**
	 * A redelivered submit answers with the first case's reference and creates no second case.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-a-redelivered-submit-creates-one-case
	 */
	public function testARepeatedDeliveryCreatesOneCase(): void {
		$first = $this->controller()->inbound();
		$second = $this->controller()->inbound();

		$this->assertSame(Http::STATUS_CREATED, $first->getStatus());
		$this->assertSame(Http::STATUS_CREATED, $second->getStatus());
		$this->assertSame($first->getData()['reference'], $second->getData()['reference']);
		$this->assertCount(1, $this->created);

	}//end testARepeatedDeliveryCreatesOneCase()
}//end class
