<?php

/**
 * The `integriq.source-webhook-ensure` flow step and the adapters behind it:
 * the call engine sender, the broker secrets and the flow hook address.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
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

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Controller\SourceWebhookController;
use OCA\Integriq\Flow\SourceWebhookEnsureNode;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\FlowReferenceResolver;
use OCA\Integriq\Service\SourceWebhook\BrokerWebhookSecrets;
use OCA\Integriq\Service\SourceWebhook\CallServiceSourceRequests;
use OCA\Integriq\Service\SourceWebhook\OpenRegisterWebhookFlows;
use OCA\Integriq\Service\SourceWebhook\SourceRequests;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCA\Integriq\Service\SourceWebhook\WebhookRegistration;
use OCA\Integriq\Service\SourceWebhook\WebhookSecrets;
use OCA\Integriq\Service\SourceWebhook\WebhookStateWrites;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use UnexpectedValueException;

/**
 * The step writes an outcome per item, never throws for one source, and honours a dry run.
 */
class SourceWebhookEnsureNodeTest extends TestCase {
	/**
	 * The requests sent.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $sent = [];

	/**
	 * A source with a fixed hook address and a simple registration.
	 *
	 * @param bool $enabled Whether the source is enabled.
	 *
	 * @return ObjectEntity
	 */
	private static function source(bool $enabled=true): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('source-uuid');
		$source->setObject(
			[
				'isEnabled'     => $enabled,
				'configuration' => [
					'webhook' => [
						'url'          => 'https://cloud.example/hook',
						'registration' => [
							'create' => ['method' => 'POST', 'path' => '/hooks', 'body' => ['target' => '{{ hookUrl }}', 'scope' => '{{ variables.scope }}']],
							'delete' => ['method' => 'DELETE', 'path' => '/hooks/{{ id }}'],
						],
					],
				],
			]
		);

		return $source;
	}//end source()

	/**
	 * Translations that return the text.
	 *
	 * @return IL10N
	 */
	private function l10n(): IL10N {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);

		return $l10n;
	}//end l10n()

	/**
	 * The registration over a provider that answers every create with id 7.
	 *
	 * @param ConnectionStoreInterface $store The store.
	 *
	 * @return WebhookRegistration
	 */
	private function registration(ConnectionStoreInterface $store): WebhookRegistration {
		$requests = $this->createMock(SourceRequests::class);
		$requests->method('send')->willReturnCallback(
			function (ObjectEntity $source, array $request): array {
				$this->sent[] = $request;
				return ['status' => 201, 'body' => ['id' => 7], 'error' => ''];
			}
		);

		return new WebhookRegistration(
			requests: $requests,
			secrets: $this->createMock(WebhookSecrets::class),
			flows: $this->createMock(WebhookFlows::class),
			templates: new WebhookTemplates(),
			store: $store,
			writes: new WebhookStateWrites()
		);
	}//end registration()

	/**
	 * A store that knows one source by uuid and by slug.
	 *
	 * @param ObjectEntity|null $source The source, null for none.
	 *
	 * @return ConnectionStoreInterface
	 */
	private function store(?ObjectEntity $source): ConnectionStoreInterface {
		$store = $this->createMock(ConnectionStoreInterface::class);
		$store->method('findSourceRaw')->willReturnCallback(static fn (string $uuid): ?ObjectEntity => ($uuid === 'source-uuid' ? $source : null));
		$store->method('findSourceBySlug')->willReturnCallback(static fn (string $slug): ?ObjectEntity => ($slug === 'provider' ? $source : null));
		$store->method('readSourceRaw')->willReturnArgument(0);

		return $store;
	}//end store()

	/**
	 * A node over a store.
	 *
	 * @param ConnectionStoreInterface $store The store.
	 *
	 * @return SourceWebhookEnsureNode
	 */
	private function node(ConnectionStoreInterface $store): SourceWebhookEnsureNode {
		return new SourceWebhookEnsureNode(
			registration: $this->registration(store: $store),
			store: $store,
			l10n: $this->l10n(),
			urlGenerator: $this->createMock(IURLGenerator::class)
		);
	}//end node()

	/**
	 * Each item's source is ensured and the outcome written under the output key.
	 *
	 * @return void
	 */
	public function testEachItemGetsItsOutcome(): void {
		$node  = $this->node(store: $this->store(source: self::source()));
		$items = [['json' => ['source' => 'source-uuid']], ['json' => ['source' => 'provider']], ['json' => ['source' => 'missing']]];

		$out = $node->execute(new FlowNodeCall(items: $items, config: ['source' => '{{ json.source }}', 'variables' => ['scope' => 'all'], 'output' => 'hook']));

		self::assertSame(['outcome' => 'registered', 'source' => 'source-uuid'], $out[0]['json']['hook']);
		self::assertSame('registered', $out[1]['json']['hook']['outcome']);
		self::assertSame(['outcome' => 'unknown-source', 'source' => 'missing'], $out[2]['json']['hook']);
		self::assertSame(['target' => 'https://cloud.example/hook', 'scope' => 'all'], $this->sent[0]['body']);
	}//end testEachItemGetsItsOutcome()

	/**
	 * The step's variables are rendered per item: a whole placeholder hands over the list itself.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#scenario-the-caller-supplies-the-projects
	 */
	public function testTheVariablesAreRenderedPerItem(): void {
		$source = self::source();
		$data   = (array) $source->getObject();
		$data['configuration']['webhook']['registration']['create']['body']['scope'] = 'project in ("{{ variables.projects|join(\'", "\') }}")';
		$source->setObject($data);
		$node  = $this->node(store: $this->store(source: $source));
		$items = [['json' => ['settings' => ['projects' => ['ALPHA', 'GO']]]]];

		$node->execute(new FlowNodeCall(items: $items, config: ['source' => 'source-uuid', 'variables' => ['projects' => '{{ settings.projects }}']]));

		self::assertSame(expected: ['target' => 'https://cloud.example/hook', 'scope' => 'project in ("ALPHA", "GO")'], actual: $this->sent[0]['body']);
	}//end testTheVariablesAreRenderedPerItem()

	/**
	 * A dry run sends nothing; `active: false` removes; a failure is an outcome.
	 *
	 * @return void
	 */
	public function testDryRunSwitchOffAndFailure(): void {
		$node = $this->node(store: $this->store(source: self::source()));

		$out = $node->execute(new FlowNodeCall(items: [['json' => []]], config: ['source' => 'source-uuid'], context: ['dryRun' => true]));
		self::assertSame('dry-run', $out[0]['json']['webhook']['outcome']);
		self::assertSame([], $this->sent);

		$out = $node->execute(new FlowNodeCall(items: [['json' => []]], config: ['source' => 'source-uuid', 'active' => false]));
		self::assertSame('absent', $out[0]['json']['webhook']['outcome']);

		$failing = $this->store(source: self::source());
		$failing->method('updateSource')->willThrowException(new RuntimeException('The source source-uuid does not exist'));
		$out = $this->node(store: $failing)->execute(new FlowNodeCall(items: [['json' => []]], config: ['source' => 'source-uuid']));
		self::assertSame(['outcome' => 'failed', 'error' => 'The source source-uuid does not exist', 'source' => 'source-uuid'], $out[0]['json']['webhook']);
	}//end testDryRunSwitchOffAndFailure()

	/**
	 * A source that hands its calls to a connected app registers no hook of its own.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#scenario-a-handed-over-source-removes-its-own-hooks
	 */
	public function testAHandedOverSourceRegistersNoHook(): void {
		$source = self::source();
		$data   = (array) $source->getObject();
		$data['configuration']['preferSource'] = ['source' => 'example-app', 'whenSet' => 'registration.state.installed'];
		$source->setObject($data);
		$app = new ObjectEntity();
		$app->setObject(['configuration' => ['registration' => ['state' => ['installed' => true]]]]);
		$store = $this->createMock(ConnectionStoreInterface::class);
		$store->method('findSourceRaw')->willReturn(null);
		$store->method('findSourceBySlug')->willReturnCallback(static fn (string $slug): ?ObjectEntity => ['provider' => $source, 'example-app' => $app][$slug] ?? null);
		$store->method('readSourceRaw')->willReturnArgument(0);

		$out = $this->node(store: $store)->execute(new FlowNodeCall(items: [['json' => []]], config: ['source' => 'provider']));

		self::assertSame('absent', $out[0]['json']['webhook']['outcome']);
		self::assertSame([], $this->sent);
	}//end testAHandedOverSourceRegistersNoHook()

	/**
	 * A preferred source that does not exist leaves the source's own hook in place.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#requirement-a-source-hands-its-calls-to-a-connected-preferred-source
	 */
	public function testAMissingPreferredSourceKeepsTheHook(): void {
		$source = self::source();
		$data   = (array) $source->getObject();
		$data['configuration']['preferSource'] = ['source' => 'missing-app'];
		$source->setObject($data);

		$out = $this->node(store: $this->store(source: $source))->execute(new FlowNodeCall(items: [['json' => []]], config: ['source' => 'provider']));

		self::assertSame('registered', $out[0]['json']['webhook']['outcome']);
	}//end testAMissingPreferredSourceKeepsTheHook()

	/**
	 * An unusable configuration is refused at save time.
	 *
	 * @return void
	 */
	public function testAnUnusableConfigurationIsRefused(): void {
		$node = $this->node(store: $this->store(source: null));
		self::assertSame(['source', 'active', 'variables', 'output'], $node->configKeys());
		self::assertSame('integriq.source-webhook-ensure', $node->getId());
		self::assertNotSame([], $node->configForm());

		$this->expectException(UnexpectedValueException::class);
		$node->validateConfig(config: ['source' => 'source-uuid', 'active' => 'yes']);
	}//end testAnUnusableConfigurationIsRefused()

	/**
	 * The call engine adapter sends the body as JSON, withholds bodies and reads the answer.
	 *
	 * @return void
	 */
	public function testTheCallEngineAdapter(): void {
		$callLog = new ObjectEntity();
		$callLog->setObject(['statusCode' => 201, 'response' => ['body' => '{"id":5}']]);
		$engine = $this->createMock(CallServiceInterface::class);
		$engine->expects($this->once())->method('call')->with(
			$this->isInstanceOf(ObjectEntity::class),
			'/hooks',
			'POST',
			['json' => ['a' => 1]],
			false,
			true,
			false,
			false,
			false,
			null,
			null,
			true,
			true
		)->willReturn($callLog);

		$answer = (new CallServiceSourceRequests(callService: $engine))->send(source: self::source(), request: ['method' => 'post', 'path' => '/hooks', 'body' => ['a' => 1]]);
		self::assertSame(['status' => 201, 'body' => ['id' => 5], 'error' => ''], $answer);

		$failing = $this->createMock(CallServiceInterface::class);
		$failing->method('call')->willThrowException(new RuntimeException('refused'));
		self::assertSame(['status' => 0, 'body' => [], 'error' => 'refused'], (new CallServiceSourceRequests(callService: $failing))->send(source: self::source(), request: []));
	}//end testTheCallEngineAdapter()

	/**
	 * The broker adapter reads through the credential reference and fails closed.
	 *
	 * @return void
	 */
	public function testTheBrokerAdapter(): void {
		$brokered = $this->createMock(BrokeredCallServiceInterface::class);
		$brokered->method('resolveCredentialRef')->willReturnCallback(
			static function (array $ref): string {
				if (($ref['credentialId'] ?? '') !== 'known') {
					throw new RuntimeException('unknown');
				}

				return 'value';
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no broker'));
		$secrets = new BrokerWebhookSecrets(brokeredCalls: $brokered, container: $container);

		self::assertSame('value', $secrets->read(ref: ['credentialId' => 'known']));
		self::assertSame('', $secrets->read(ref: ['credentialId' => 'other']));
		self::assertFalse($secrets->write(ref: [], secret: 'x'));
		self::assertFalse($secrets->write(ref: ['credentialId' => 'known'], secret: 'x'));
		self::assertSame('OCA\OpenRegister\Service\Credential\CredentialBrokerService', BrokeredCallService::BROKER_CLASS);
	}//end testTheBrokerAdapter()

	/**
	 * The flow adapter reads the trigger's token and makes the hook address absolute.
	 *
	 * @return void
	 */
	public function testTheFlowAdapter(): void {
		$flow = new class {
			/**
			 * The flow's nodes.
			 *
			 * @return array<int, array<string, mixed>>
			 */
			public function getNodes(): array {
				return [['id' => 'a', 'type' => 'openregister.trigger-schedule'], ['id' => 'b', 'type' => 'openregister.trigger-webhook', 'config' => ['token' => 'abc']]];
			}

			/**
			 * Whether the flow is enabled.
			 *
			 * @return bool
			 */
			public function getEnabled(): bool {
				return true;
			}
		};
		$catalogue = new class ($flow) {
			/**
			 * Constructor.
			 *
			 * @param object $flow The flow.
			 */
			public function __construct(private readonly object $flow) {
			}

			/**
			 * The flow by uuid.
			 *
			 * @param string $uuid The uuid.
			 *
			 * @return object
			 */
			public function find(string $uuid): object {
				if ($uuid !== 'flow-uuid') {
					throw new DoesNotExistException('not found');
				}

				return $this->flow;
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($catalogue);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.example'.$path);
		// A configuration package names the flow by slug; the slug is looked up in the source's organisation.
		$references = $this->createMock(FlowReferenceResolver::class);
		$references->method('resolve')->willReturnCallback(
			static fn (string $reference, ?string $organisation): ?string => match ([$reference, $organisation]) {
				['flow-uuid', null], ['jira-issue-webhook', 'org-1'] => 'flow-uuid',
				['other', null] => 'other',
				default => null,
			}
		);
		$flows = new OpenRegisterWebhookFlows(container: $container, urls: $urls, references: $references, logger: $this->createMock(LoggerInterface::class));

		$found = ['enabled' => true, 'hookUrl' => 'https://cloud.example/index.php/apps/openregister/api/v1/flows/hooks/abc'];
		self::assertSame($found, $flows->find(flowId: 'flow-uuid'));
		self::assertSame($found, $flows->find(flowId: 'jira-issue-webhook', organisation: 'org-1'));
		self::assertNull($flows->find(flowId: 'jira-issue-webhook'), 'a slug without an organisation names no flow');
		self::assertNull($flows->find(flowId: 'other'));
	}//end testTheFlowAdapter()

	/**
	 * The "Register webhook" endpoint answers the outcome, 404 for an unknown source and 409 for a refusal.
	 *
	 * @return void
	 */
	public function testTheController(): void {
		$store   = $this->store(source: self::source());
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturn(true);
		$controller = new SourceWebhookController('integriq', $request, $this->registration(store: $store), $store, $this->l10n());

		self::assertSame(['outcome' => 'registered'], $controller->ensure(id: 'source-uuid')->getData());
		self::assertSame(404, $controller->ensure(id: 'missing')->getStatus());

		$unconfigured = new ObjectEntity();
		$unconfigured->setObject(['configuration' => []]);
		$other = $this->store(source: $unconfigured);
		$controller = new SourceWebhookController('integriq', $request, $this->registration(store: $other), $other, $this->l10n());
		$response   = $controller->ensure(id: 'source-uuid');
		self::assertSame(409, $response->getStatus());
		self::assertSame(['outcome' => 'not-configured'], $response->getData());
	}//end testTheController()
}//end class
