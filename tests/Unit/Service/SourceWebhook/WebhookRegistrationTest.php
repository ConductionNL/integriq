<?php

/**
 * The generic webhook registration lifecycle of a source, against a fake call
 * engine. The two provider shapes the Jira and Tempo sync registered in code
 * (one filtered webhook signed with a broker secret; one subscription per event
 * whose secrets the provider answers) are configuration here.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\SourceWebhook
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\SourceWebhook\SourceRequests;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCA\Integriq\Service\SourceWebhook\WebhookFlowsUnreadable;
use OCA\Integriq\Service\SourceWebhook\WebhookRegistration;
use OCA\Integriq\Service\SourceWebhook\WebhookSecrets;
use OCA\Integriq\Service\SourceWebhook\WebhookStateWrites;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Create, keep, recreate, refresh, delete, per-event secrets and the failure paths.
 */
class WebhookRegistrationTest extends TestCase {
	/**
	 * The hook address of the enabled flow.
	 */
	private const HOOK = 'https://cloud.example/index.php/apps/openregister/api/v1/flows/hooks/0123456789abcdef0123456789abcdef';

	/**
	 * The answers the fake provider gives, in order.
	 *
	 * @var list<array{status: int, body: array<mixed>, error: string}>
	 */
	private array $answers = [];

	/**
	 * The requests the fake provider received.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $calls = [];

	/**
	 * The secrets the broker holds, by credential id.
	 *
	 * @var array<string, string>
	 */
	private array $vault = ['webhook-secret' => 's3cret-value'];

	/**
	 * The secrets written to the broker: credential id and value.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $written = [];

	/**
	 * Whether the broker refuses a write.
	 *
	 * @var bool
	 */
	private bool $refuseWrite = false;

	/**
	 * The flow, null when it does not exist.
	 *
	 * @var array{enabled: bool, hookUrl: string}|null
	 */
	private ?array $flow = ['enabled' => true, 'hookUrl' => self::HOOK];

	/**
	 * Whether the flow catalogue cannot be read.
	 *
	 * @var bool
	 */
	private bool $flowUnreadable = false;

	/**
	 * The source as stored: its data, updated by every state write.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = [];

	/**
	 * Every flow lookup: [flow reference, organisation].
	 *
	 * @var array<int, array{0: string, 1: string|null}>
	 */
	private array $lookups = [];

	/**
	 * The organisation of the source ensure() builds.
	 *
	 * @var string|null
	 */
	private ?string $organisation = null;

	/**
	 * The registration's own state writes.
	 *
	 * @var WebhookStateWrites
	 */
	private WebhookStateWrites $writes;

	/**
	 * Per state write: whether it was marked as the registration's own.
	 *
	 * @var list<bool>
	 */
	private array $marked = [];

	/**
	 * Fresh fakes per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->writes = new WebhookStateWrites();
	}//end setUp()

	/**
	 * One filtered webhook signed with a secret from the broker; the id is the tail of `self`.
	 *
	 * @param list<string> $projects The project keys.
	 *
	 * @return array<string, mixed>
	 */
	private static function filteredWebhook(array $projects): array {
		return [
			'flow'         => 'flow-uuid',
			'variables'    => ['projects' => $projects],
			'secret'       => ['credentialRef' => ['credentialId' => 'webhook-secret']],
			'registration' => [
				'create'    => [
					'method' => 'POST',
					'path'   => '/rest/webhooks/1.0/webhook',
					'body'   => [
						'name'        => 'Integriq sync',
						'url'         => '{{ hookUrl }}',
						'events'      => ['jira:issue_created', 'jira:issue_updated', 'comment_created'],
						'filters'     => ['issue-related-events-section' => 'project in ({{ variables.projects|sort|join(\', \') }})'],
						'excludeBody' => false,
						'secret'      => '{{ secret }}',
					],
				],
				'idPath'    => 'self',
				'idPattern' => '#/webhook/([0-9]+)$#',
				'delete'    => ['method' => 'DELETE', 'path' => '/rest/webhooks/1.0/webhook/{{ id }}'],
			],
		];
	}//end filteredWebhook()

	/**
	 * One subscription per event; each answer carries its shared secret, written to the broker.
	 *
	 * @return array<string, mixed>
	 */
	private static function perEventSubscriptions(): array {
		return [
			'flow'         => 'flow-uuid',
			'registration' => [
				'perEvent'   => ['worklog.created', 'worklog.updated', 'worklog.deleted'],
				'create'     => ['method' => 'POST', 'path' => '/webhooks/subscriptions', 'body' => ['url' => '{{ hookUrl }}', 'name' => 'Integriq sync', 'event' => '{{ event }}']],
				'idPath'     => 'id',
				'read'       => ['method' => 'GET', 'path' => '/webhooks/subscriptions/{{ id }}'],
				'refresh'    => ['method' => 'PATCH', 'path' => '/webhooks/subscriptions/{{ id }}/refresh', 'when' => ['path' => 'active', 'equals' => false]],
				'delete'     => ['method' => 'DELETE', 'path' => '/webhooks/subscriptions/{{ id }}'],
				'secretFrom' => ['path' => 'sharedSecret', 'credentialRef' => ['credentialId' => 'tempo-secrets']],
			],
		];
	}//end perEventSubscriptions()

	/**
	 * One repository hook per listed repository, as the github-issues package registers them.
	 *
	 * @param list<string> $repositories The repositories, `owner/name`.
	 *
	 * @return array<string, mixed>
	 */
	private static function repositoryHooks(array $repositories): array {
		return [
			'flow'         => 'flow-uuid',
			'variables'    => ['organisation' => 'acme', 'repositories' => $repositories],
			'secret'       => ['credentialRef' => ['credentialId' => 'webhook-secret']],
			'registration' => [
				'perValue'    => 'variables.repositories',
				'create'      => [
					'method' => 'POST',
					'path'   => '/repos/{{ key }}/hooks',
					'body'   => ['name' => 'web', 'events' => ['issues', 'issue_comment'], 'config' => ['url' => '{{ hookUrl }}', 'secret' => '{{ secret }}']],
				],
				'idPath'      => 'id',
				'delete'      => ['method' => 'DELETE', 'path' => '/repos/{{ key }}/hooks/{{ id }}'],
				'fingerprint' => ['hookUrl', 'variables.repositories'],
			],
		];
	}//end repositoryHooks()

	/**
	 * A provider answer.
	 *
	 * @param array<mixed> $body   The body.
	 * @param int          $status The status.
	 *
	 * @return array{status: int, body: array<mixed>, error: string}
	 */
	private static function answer(array $body=[], int $status=200): array {
		$error = '';
		if ($status < 200 || $status > 299) {
			$error = 'The source answered HTTP '.$status.'.';
		}

		return ['status' => $status, 'body' => $body, 'error' => $error];
	}//end answer()

	/**
	 * Store a source with a webhook configuration.
	 *
	 * @param array<string, mixed> $webhook The webhook configuration.
	 * @param bool                 $enabled Whether the source is enabled.
	 *
	 * @return void
	 */
	private function store(array $webhook, bool $enabled=true): void {
		$this->stored = ['isEnabled' => $enabled, 'configuration' => ['headers' => ['Accept' => 'application/json'], 'webhook' => $webhook]];
	}//end store()

	/**
	 * Run one ensure pass on the stored source.
	 *
	 * @param array<string, mixed> $options The ensure options.
	 *
	 * @return array{outcome: string, error?: string}
	 */
	private function ensure(array $options=[]): array {
		$source = new ObjectEntity();
		$source->setUuid('source-uuid');
		$source->setOrganisation($this->organisation);
		$source->setObject($this->stored);

		return $this->registration()->ensure(source: $source, options: $options);
	}//end ensure()

	/**
	 * The registration over the fakes.
	 *
	 * @return WebhookRegistration
	 */
	private function registration(): WebhookRegistration {
		$requests = $this->createMock(SourceRequests::class);
		$requests->method('send')->willReturnCallback(
			function (ObjectEntity $source, array $request): array {
				$this->calls[] = $request;
				return (array_shift($this->answers) ?? self::answer(status: 500));
			}
		);

		$secrets = $this->createMock(WebhookSecrets::class);
		$secrets->method('read')->willReturnCallback(fn (array $ref): string => ($this->vault[$ref['credentialId'] ?? ''] ?? ''));
		$secrets->method('write')->willReturnCallback(
			function (array $ref, string $secret): bool {
				if ($this->refuseWrite === true) {
					return false;
				}

				$this->written[] = [(string) $ref['credentialId'], $secret];
				return true;
			}
		);

		$flows = $this->createMock(WebhookFlows::class);
		$flows->method('find')->willReturnCallback(
			function (string $flowId, ?string $organisation=null): ?array {
				$this->lookups[] = [$flowId, $organisation];
				if ($this->flowUnreadable === true) {
					throw new WebhookFlowsUnreadable(message: 'The flow catalogue could not be read; see the Nextcloud log.');
				}

				return $this->flow;
			}
		);

		$store = $this->createMock(ConnectionStoreInterface::class);
		$store->method('updateSource')->willReturnCallback(
			function (string $uuid, array $changes): void {
				$this->marked[] = $this->writes->allows(uuid: $uuid);
				$this->stored['configuration'] = array_replace($this->stored['configuration'], $changes['configuration']);
			}
		);

		return new WebhookRegistration(requests: $requests, secrets: $secrets, flows: $flows, templates: new WebhookTemplates(), store: $store, writes: $this->writes);
	}//end registration()

	/**
	 * The kept state.
	 *
	 * @return array<string, mixed>
	 */
	private function state(): array {
		return (array) ($this->stored['configuration']['webhook']['state'] ?? []);
	}//end state()

	/**
	 * Enabling registers one webhook with the hook address, the filter and the broker secret, and keeps only its id.
	 *
	 * @return void
	 */
	public function testEnablingRegistersTheWebhook(): void {
		$this->store(webhook: self::filteredWebhook(projects: ['BETA', 'ALPHA']));
		$this->answers = [self::answer(body: ['self' => 'https://provider.example/rest/webhooks/1.0/webhook/42'], status: 201)];

		self::assertSame(['outcome' => 'registered'], $this->ensure());

		self::assertSame('POST', $this->calls[0]['method']);
		self::assertSame('/rest/webhooks/1.0/webhook', $this->calls[0]['path']);
		self::assertSame(self::HOOK, $this->calls[0]['body']['url']);
		self::assertSame('project in (ALPHA, BETA)', $this->calls[0]['body']['filters']['issue-related-events-section']);
		self::assertSame('s3cret-value', $this->calls[0]['body']['secret']);
		self::assertSame(['jira:issue_created', 'jira:issue_updated', 'comment_created'], $this->calls[0]['body']['events']);
		self::assertSame(['default' => '42'], $this->state()['ids']);
		self::assertNotSame('', $this->state()['fingerprint']);
		self::assertStringNotContainsString('s3cret-value', (string) json_encode($this->stored));
		self::assertSame(['Accept' => 'application/json'], $this->stored['configuration']['headers']);
	}//end testEnablingRegistersTheWebhook()

	/**
	 * The registration's state write is marked as its own while it runs, and only then,
	 * so the state guard lets it through and keeps the state on every other write.
	 *
	 * @return void
	 */
	public function testTheStateWriteIsMarkedAsTheRegistrations(): void {
		$this->store(webhook: self::filteredWebhook(projects: ['ALPHA']));
		$this->answers = [self::answer(body: ['self' => 'https://provider.example/rest/webhooks/1.0/webhook/42'], status: 201)];

		self::assertSame(['outcome' => 'registered'], $this->ensure());

		self::assertSame([true], $this->marked);
		self::assertFalse($this->writes->allows(uuid: 'source-uuid'));
	}//end testTheStateWriteIsMarkedAsTheRegistrations()

	/**
	 * The same configuration on the next pass keeps the webhook without a call.
	 *
	 * @return void
	 */
	public function testAnUnchangedWebhookIsKept(): void {
		$this->store(webhook: self::filteredWebhook(projects: ['ALPHA']));
		$this->answers = [self::answer(body: ['self' => '/rest/webhooks/1.0/webhook/42'], status: 201)];
		$this->ensure();
		$this->calls = [];

		self::assertSame(['outcome' => 'kept'], $this->ensure());
		self::assertSame([], $this->calls);
	}//end testAnUnchangedWebhookIsKept()

	/**
	 * A changed project list deletes the old webhook and registers a new one.
	 *
	 * @return void
	 */
	public function testAChangedProjectListReRegisters(): void {
		$this->store(webhook: self::filteredWebhook(projects: ['ALPHA']));
		$this->answers = [self::answer(body: ['self' => '/rest/webhooks/1.0/webhook/42'], status: 201)];
		$this->ensure();
		$before = $this->state()['fingerprint'];

		$this->stored['configuration']['webhook']['variables']['projects'] = ['ALPHA', 'GAMMA'];
		$this->calls   = [];
		$this->answers = [self::answer(status: 204), self::answer(body: ['self' => '/rest/webhooks/1.0/webhook/43'], status: 201)];

		self::assertSame(['outcome' => 'registered'], $this->ensure());
		self::assertSame(['DELETE', '/rest/webhooks/1.0/webhook/42'], [$this->calls[0]['method'], $this->calls[0]['path']]);
		self::assertSame('project in (ALPHA, GAMMA)', $this->calls[1]['body']['filters']['issue-related-events-section']);
		self::assertSame(['default' => '43'], $this->state()['ids']);
		self::assertNotSame($before, $this->state()['fingerprint']);
	}//end testAChangedProjectListReRegisters()

	/**
	 * A rotated secret re-registers too, though the secret itself is never kept.
	 *
	 * @return void
	 */
	public function testARotatedSecretReRegisters(): void {
		$this->store(webhook: self::filteredWebhook(projects: ['ALPHA']));
		$this->answers = [self::answer(body: ['self' => '/rest/webhooks/1.0/webhook/42'], status: 201)];
		$this->ensure();

		$this->vault['webhook-secret'] = 'rotated-value';
		$this->answers = [self::answer(status: 204), self::answer(body: ['self' => '/rest/webhooks/1.0/webhook/44'], status: 201)];

		self::assertSame(['outcome' => 'registered'], $this->ensure());
		self::assertSame(['default' => '44'], $this->state()['ids']);
	}//end testARotatedSecretReRegisters()

	/**
	 * Switching the source off deletes the webhook; one the provider already lost counts as removed.
	 *
	 * @return void
	 */
	public function testDisablingTheSourceRemovesTheWebhook(): void {
		$webhook = self::filteredWebhook(projects: ['ALPHA']);
		$webhook['state'] = ['ids' => ['default' => '42'], 'fingerprint' => 'x'];
		$this->store(webhook: $webhook, enabled: false);
		$this->answers = [self::answer(status: 404)];

		self::assertSame(['outcome' => 'removed'], $this->ensure());
		self::assertSame('DELETE', $this->calls[0]['method']);
		self::assertSame([], $this->state()['ids']);
	}//end testDisablingTheSourceRemovesTheWebhook()

	/**
	 * A disabled or missing flow, a dry run and the caller's switch keep nothing registered or send nothing.
	 *
	 * @return void
	 */
	public function testTheFlowAndTheCallerDecideActivity(): void {
		$webhook = self::filteredWebhook(projects: ['ALPHA']);
		$webhook['state'] = ['ids' => ['default' => '42'], 'fingerprint' => 'x'];
		$this->store(webhook: $webhook);

		self::assertSame(['outcome' => 'dry-run'], $this->ensure(options: ['dryRun' => true]));
		self::assertSame([], $this->calls);

		$this->flow    = ['enabled' => false, 'hookUrl' => self::HOOK];
		$this->answers = [self::answer(status: 500)];
		self::assertSame(['outcome' => 'remove-failed', 'error' => 'The provider refused a removal.'], $this->ensure());
		self::assertSame(['default' => '42'], $this->state()['ids']);

		$this->flow    = null;
		$this->answers = [self::answer(status: 204)];
		self::assertSame(['outcome' => 'removed'], $this->ensure());

		$this->flow = ['enabled' => true, 'hookUrl' => self::HOOK];
		self::assertSame(['outcome' => 'absent'], $this->ensure(options: ['active' => false]));
	}//end testTheFlowAndTheCallerDecideActivity()

	/**
	 * An unreadable flow catalogue is reported and leaves the registration alone: no call, no state write.
	 *
	 * @return void
	 */
	public function testAnUnreadableCatalogueLeavesTheRegistrationAlone(): void {
		$webhook          = self::filteredWebhook(projects: ['ALPHA']);
		$webhook['state'] = ['ids' => ['default' => '42'], 'fingerprint' => 'kept-fingerprint'];
		$this->store(webhook: $webhook);
		$this->flowUnreadable = true;

		self::assertSame(
			['outcome' => 'flow-unreadable', 'error' => 'The flow catalogue could not be read; see the Nextcloud log.'],
			$this->ensure()
		);
		self::assertSame([], $this->calls);
		self::assertSame(['ids' => ['default' => '42'], 'fingerprint' => 'kept-fingerprint'], $this->state());
	}//end testAnUnreadableCatalogueLeavesTheRegistrationAlone()

	/**
	 * A flow named by slug is looked up in the source's organisation (finding 46).
	 *
	 * @return void
	 */
	public function testAFlowSlugIsLookedUpInTheSourcesOrganisation(): void {
		$webhook         = self::filteredWebhook(projects: ['ALPHA']);
		$webhook['flow'] = 'jira-issue-webhook';
		$this->store(webhook: $webhook);
		$this->organisation = 'org-1';
		$this->answers      = [self::answer(body: ['self' => 'https://provider.example/rest/webhooks/1.0/webhook/7'], status: 201)];

		self::assertSame(['outcome' => 'registered'], $this->ensure());
		self::assertSame([['jira-issue-webhook', 'org-1']], $this->lookups);
	}//end testAFlowSlugIsLookedUpInTheSourcesOrganisation()

	/**
	 * Nothing is registered without the secret, without a hook address, or without configuration.
	 *
	 * @return void
	 */
	public function testNothingIsRegisteredWithoutItsParts(): void {
		$this->store(webhook: self::filteredWebhook(projects: ['ALPHA']));
		unset($this->vault['webhook-secret']);
		self::assertSame(['outcome' => 'no-secret'], $this->ensure());

		$this->flow = ['enabled' => true, 'hookUrl' => ''];
		self::assertSame(['outcome' => 'no-hook-url'], $this->ensure());

		$this->stored = ['configuration' => []];
		self::assertSame(['outcome' => 'not-configured'], $this->ensure());
		self::assertSame([], $this->calls);
	}//end testNothingIsRegisteredWithoutItsParts()

	/**
	 * An answer without an id is a failure, and the next pass tries again.
	 *
	 * @return void
	 */
	public function testAnAnswerWithoutAnIdFails(): void {
		$this->store(webhook: self::filteredWebhook(projects: ['ALPHA']));
		$this->answers = [self::answer(body: ['self' => 'https://provider.example/elsewhere'], status: 201)];

		self::assertSame(['outcome' => 'register-failed', 'error' => 'The provider answered without an id or secret.'], $this->ensure());
		self::assertSame('', $this->state()['fingerprint']);
	}//end testAnAnswerWithoutAnIdFails()

	/**
	 * One subscription per event; the secrets go to the broker as one JSON object, the state holds only the ids.
	 *
	 * @return void
	 */
	public function testPerEventSecretsGoToTheBroker(): void {
		$this->store(webhook: self::perEventSubscriptions());
		$this->answers = [
			self::answer(body: ['id' => 1, 'sharedSecret' => 'secret-1']),
			self::answer(body: ['id' => 2, 'sharedSecret' => 'secret-2']),
			self::answer(body: ['id' => 3, 'sharedSecret' => 'secret-3']),
		];

		self::assertSame(['outcome' => 'registered'], $this->ensure());
		self::assertSame(['worklog.created', 'worklog.updated', 'worklog.deleted'], array_column(array_column($this->calls, 'body'), 'event'));
		self::assertSame(
			[['tempo-secrets', '{"worklog.created":"secret-1","worklog.updated":"secret-2","worklog.deleted":"secret-3"}']],
			$this->written
		);
		self::assertSame(['worklog.created' => '1', 'worklog.updated' => '2', 'worklog.deleted' => '3'], $this->state()['ids']);
		self::assertStringNotContainsString('secret-', (string) json_encode($this->stored));
	}//end testPerEventSecretsGoToTheBroker()

	/**
	 * A kept subscription the provider inactivated is refreshed; active ones are only read.
	 *
	 * @return void
	 */
	public function testAnInactiveSubscriptionIsRefreshed(): void {
		$this->store(webhook: self::perEventSubscriptions());
		$this->answers = [
			self::answer(body: ['id' => 1, 'sharedSecret' => 'a']),
			self::answer(body: ['id' => 2, 'sharedSecret' => 'b']),
			self::answer(body: ['id' => 3, 'sharedSecret' => 'c']),
		];
		$this->ensure();
		$this->calls   = [];
		$this->answers = [self::answer(body: ['active' => true]), self::answer(body: ['active' => false]), self::answer(), self::answer(body: ['active' => true])];

		self::assertSame(['outcome' => 'refreshed'], $this->ensure());
		self::assertSame(['GET', 'GET', 'PATCH', 'GET'], array_column($this->calls, 'method'));
		self::assertSame('/webhooks/subscriptions/2/refresh', $this->calls[2]['path']);

		$this->calls   = [];
		$this->answers = [self::answer(body: ['active' => true]), self::answer(body: ['active' => true]), self::answer(body: ['active' => true])];
		self::assertSame(['outcome' => 'kept'], $this->ensure());
	}//end testAnInactiveSubscriptionIsRefreshed()

	/**
	 * A refused secret write removes the new registrations again, so none is left at the provider.
	 *
	 * @return void
	 */
	public function testARefusedSecretWriteRollsTheRegistrationsBack(): void {
		$this->store(webhook: self::perEventSubscriptions());
		$this->refuseWrite = true;
		$this->answers     = [
			self::answer(body: ['id' => 1, 'sharedSecret' => 'a']),
			self::answer(body: ['id' => 2, 'sharedSecret' => 'b']),
			self::answer(body: ['id' => 3, 'sharedSecret' => 'c']),
			self::answer(),
			self::answer(),
			self::answer(),
		];

		$result = $this->ensure();
		self::assertSame('secret-store-failed', $result['outcome']);
		self::assertStringContainsString('removed again', $result['error']);
		self::assertSame(['POST', 'POST', 'POST', 'DELETE', 'DELETE', 'DELETE'], array_column($this->calls, 'method'));
		self::assertSame([], $this->state()['ids']);
		self::assertSame('', $this->state()['fingerprint']);
	}//end testARefusedSecretWriteRollsTheRegistrationsBack()

	/**
	 * A rollback the provider refuses keeps that id, so a later removal can retry it.
	 *
	 * @return void
	 */
	public function testARefusedRollbackKeepsTheIdForRemoval(): void {
		$this->store(webhook: self::perEventSubscriptions());
		$this->refuseWrite = true;
		$this->answers     = [
			self::answer(body: ['id' => 1, 'sharedSecret' => 'a']),
			self::answer(body: ['id' => 2, 'sharedSecret' => 'b']),
			self::answer(body: ['id' => 3, 'sharedSecret' => 'c']),
			self::answer(),
			self::answer(status: 500),
			self::answer(status: 404),
		];

		$result = $this->ensure();
		self::assertSame('secret-store-failed', $result['outcome']);
		self::assertStringContainsString('refused removing', $result['error']);
		self::assertSame(['worklog.updated' => '2'], $this->state()['ids']);
	}//end testARefusedRollbackKeepsTheIdForRemoval()

	/**
	 * A create that answers without its secret stops the pass and keeps what was made for removal.
	 *
	 * @return void
	 */
	public function testACreateWithoutItsSecretStops(): void {
		$this->store(webhook: self::perEventSubscriptions());
		$this->answers = [self::answer(body: ['id' => 1, 'sharedSecret' => 'a']), self::answer(body: ['id' => 2])];

		self::assertSame('register-failed', $this->ensure()['outcome']);
		self::assertSame(['worklog.created' => '1'], $this->state()['ids']);
		self::assertSame([], $this->written);
	}//end testACreateWithoutItsSecretStops()

	/**
	 * A fingerprint over named paths ignores other changes.
	 *
	 * @return void
	 */
	public function testANamedFingerprintIgnoresOtherChanges(): void {
		$webhook = self::filteredWebhook(projects: ['ALPHA']);
		$webhook['registration']['fingerprint'] = ['hookUrl', 'variables.projects'];
		$this->store(webhook: $webhook);
		$this->answers = [self::answer(body: ['self' => '/rest/webhooks/1.0/webhook/42'], status: 201)];
		$this->ensure();

		$this->vault['webhook-secret'] = 'rotated-value';
		$this->calls = [];
		self::assertSame(['outcome' => 'kept'], $this->ensure());
		self::assertSame([], $this->calls);
	}//end testANamedFingerprintIgnoresOtherChanges()

	/**
	 * `perValue` makes one registration per listed repository and keeps each id under it.
	 *
	 * @return void
	 */
	public function testOneHookPerRepository(): void {
		$this->store(webhook: self::repositoryHooks(repositories: ['acme/one', 'acme/two']));
		$this->answers = [self::answer(body: ['id' => 11], status: 201), self::answer(body: ['id' => 12], status: 201)];

		self::assertSame(['outcome' => 'registered'], $this->ensure());
		self::assertSame(['/repos/acme/one/hooks', '/repos/acme/two/hooks'], array_column($this->calls, 'path'));
		self::assertSame(self::HOOK, $this->calls[1]['body']['config']['url']);
		self::assertSame('s3cret-value', $this->calls[1]['body']['config']['secret']);
		self::assertSame(['acme/one' => '11', 'acme/two' => '12'], $this->state()['ids']);
	}//end testOneHookPerRepository()

	/**
	 * A repository added to the list replaces the hooks, each deleted at its own repository.
	 *
	 * @return void
	 */
	public function testARepositoryAddedReRegisters(): void {
		$this->store(webhook: self::repositoryHooks(repositories: ['acme/one']));
		$this->answers = [self::answer(body: ['id' => 11], status: 201)];
		$this->ensure();

		$this->stored['configuration']['webhook']['variables']['repositories'] = ['acme/one', 'acme/two'];
		$this->calls   = [];
		$this->answers = [self::answer(status: 204), self::answer(body: ['id' => 21], status: 201), self::answer(body: ['id' => 22], status: 201)];

		self::assertSame(['outcome' => 'registered'], $this->ensure());
		self::assertSame(['DELETE /repos/acme/one/hooks/11', 'POST /repos/acme/one/hooks', 'POST /repos/acme/two/hooks'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->calls));
		self::assertSame(['acme/one' => '21', 'acme/two' => '22'], $this->state()['ids']);
	}//end testARepositoryAddedReRegisters()

	/**
	 * An empty repository list removes what was registered and creates nothing.
	 *
	 * @return void
	 */
	public function testAnEmptyListRegistersNothing(): void {
		$this->store(webhook: self::repositoryHooks(repositories: ['acme/one']));
		$this->answers = [self::answer(body: ['id' => 11], status: 201)];
		$this->ensure();

		$this->stored['configuration']['webhook']['variables']['repositories'] = [];
		$this->calls   = [];
		$this->answers = [self::answer(status: 204)];

		$result = $this->ensure();
		self::assertSame('no-targets', $result['outcome']);
		self::assertStringContainsString('perValue', $result['error']);
		self::assertSame(['DELETE /repos/acme/one/hooks/11'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->calls));
		self::assertSame([], $this->state()['ids']);
	}//end testAnEmptyListRegistersNothing()

	/**
	 * A delete path that names a configured variable reaches the hook at that organisation.
	 *
	 * @return void
	 */
	public function testADeleteRendersTheVariables(): void {
		$webhook = self::repositoryHooks(repositories: []);
		unset($webhook['registration']['perValue']);
		$webhook['registration']['create']['path'] = '/orgs/{{ variables.organisation }}/hooks';
		$webhook['registration']['delete']['path'] = '/orgs/{{ variables.organisation }}/hooks/{{ id }}';
		$this->store(webhook: $webhook);
		$this->answers = [self::answer(body: ['id' => 7], status: 201)];
		$this->ensure();

		$this->calls   = [];
		$this->answers = [self::answer(status: 204)];
		self::assertSame(['outcome' => 'removed'], $this->ensure(options: ['active' => false]));
		self::assertSame('/orgs/acme/hooks/7', $this->calls[0]['path']);
	}//end testADeleteRendersTheVariables()

	/**
	 * A refusal the package explains answers with the package's explanation.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-refused-registration-explains-itself-from-configuration
	 */
	public function testARefusalTheConfigurationExplainsAnswersWithIt(): void {
		$webhook = self::filteredWebhook(projects: ['ALPHA']);
		$webhook['registration']['refusals'] = ['403' => 'The token needs permission to manage webhooks.'];
		$this->store(webhook: $webhook);
		$this->answers = [self::answer(status: 403)];

		self::assertSame(['outcome' => 'register-failed', 'error' => 'The token needs permission to manage webhooks.'], $this->ensure());
	}//end testARefusalTheConfigurationExplainsAnswersWithIt()

	/**
	 * A refusal of another status keeps the source's own error.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-refused-registration-explains-itself-from-configuration
	 */
	public function testARefusalWithoutAnExplanationKeepsTheSourcesError(): void {
		$webhook = self::filteredWebhook(projects: ['ALPHA']);
		$webhook['registration']['refusals'] = ['403' => 'The token needs permission to manage webhooks.', '500' => ['not' => 'text']];
		$this->store(webhook: $webhook);
		$this->answers = [self::answer(status: 500)];

		self::assertSame(['outcome' => 'register-failed', 'error' => 'The source answered HTTP 500.'], $this->ensure());
	}//end testARefusalWithoutAnExplanationKeepsTheSourcesError()
	/**
	 * A registration whose required variable is empty sends nothing and says which variable.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-registration-with-an-empty-required-variable-is-refused
	 */
	public function testAnEmptyRequiredVariableIsRefusedBeforeAnyCall(): void {
		$webhook = self::filteredWebhook(projects: []);
		$webhook['registration']['requires'] = ['projects'];
		$this->store(webhook: $webhook);

		$result = $this->ensure();

		self::assertSame('missing-variable', $result['outcome']);
		self::assertStringContainsString('variables.projects', $result['error']);
		self::assertSame([], $this->calls);
	}//end testAnEmptyRequiredVariableIsRefusedBeforeAnyCall()

	/**
	 * A required variable the caller fills in lets the registration go ahead.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-registration-with-an-empty-required-variable-is-refused
	 */
	public function testARequiredVariableFromTheCallerRegisters(): void {
		$webhook = self::filteredWebhook(projects: []);
		$webhook['registration']['requires'] = ['projects'];
		$this->store(webhook: $webhook);
		$this->answers = [self::answer(body: ['self' => '/rest/webhooks/1.0/webhook/7'], status: 201)];

		self::assertSame(['outcome' => 'registered'], $this->ensure(options: ['variables' => ['projects' => ['ALPHA']]]));
		self::assertStringContainsString('project in (ALPHA)', (string) json_encode($this->calls[0]['body']));
	}//end testARequiredVariableFromTheCallerRegisters()
}//end class
