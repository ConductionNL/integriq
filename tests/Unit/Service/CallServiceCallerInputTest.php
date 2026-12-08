<?php

/**
 * The render boundary of an outbound call (security review #3043).
 *
 * Only what the source authored is rendered as Twig. Per-call request data
 * (api-f1) and an outside caller's input (iq-a-f2) are sent as data, a
 * template left in per-call data is logged (pp-f1), and a proxy never
 * forwards the caller's credential headers (iq-a-f4).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Datasource\DatasourceQuery;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\RenderBoundarySimulatingObjectService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Twig\Loader\ArrayLoader;

/**
 * Pins the render boundary between the source's authored call config and the
 * data a call carries.
 */
final class CallServiceCallerInputTest extends TestCase {

	/**
	 * The stored source every test calls.
	 *
	 * @var array<string, mixed>
	 */
	private const SOURCE = [
		'name' => 'data-source',
		'isEnabled' => true,
		'location' => 'https://api.example.invalid',
		'apikey' => 'live-secret-key',
		'configuration' => [
			'headers' => ['X-Api-Key' => '{{ source.apikey }}', 'X-Shared' => 'source'],
			'query' => ['tenant' => '{{ source.name }}'],
		],
	];

	/**
	 * The outbound Guzzle config of the last dispatched call.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $captured = null;

	/**
	 * Warning contexts about unrendered per-call templates.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $warnings = [];

	/**
	 * Call the stored source with a per-call config and return what was sent.
	 *
	 * @param array  $config   The per-call config.
	 * @param string $method   The HTTP method.
	 * @param array  $override Source fields replacing the stored ones.
	 *
	 * @return array<string, mixed> The outbound Guzzle config.
	 */
	private function send(array $config, string $method = 'GET', array $override = []): array {
		$double = new RenderBoundarySimulatingObjectService();
		$double->stored['src-uuid'] = array_replace(self::SOURCE, $override);

		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string $message, array $context = []): void {
				if (str_contains($message, 'not rendered as Twig') === true) {
					$this->warnings[] = $context;
				}
			}
		);

		$service = new CallService(
			$double,
			new ArrayLoader([]),
			$this->createMock(AuthenticationService::class),
			$appConfig,
			$logger,
			$brokered,
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);

		$client = $this->createMock(Client::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $config) {
				$this->captured = $config;
				return new Response(200, [], '{"ok":true}');
			}
		);
		$property = new ReflectionProperty(CallService::class, 'client');
		$property->setAccessible(true);
		$property->setValue($service, $client);

		$source = new ObjectEntity();
		$source->setUuid('src-uuid');
		$source->setObject($double->stored['src-uuid']);

		$this->captured = null;
		$service->call(source: $source, endpoint: '/v1/items', method: $method, config: $config);
		$this->assertNotNull($this->captured, 'The outbound request must have been dispatched.');

		return $this->captured;
	}//end send()

	/**
	 * A proxy caller's query, header and body reach the upstream literally,
	 * and the source's own rendered query and headers win over the caller's.
	 *
	 * @return void
	 */
	public function testCallerInputIsNotRenderedAndSourceWins(): void {
		$secret = '{{ source.apikey }}';
		$range = '{% for i in 1..100000000 %}{% endfor %}';
		$sent = $this->send(
			config: [
				CallService::CALLER_INPUT => [
					'query' => ['q' => $secret, 'spin' => $range, 'tenant' => 'caller'],
					'headers' => ['x_trace' => $secret, 'x-api-key' => 'caller-key', 'accept' => 'application/json'],
					'body' => '{"name": "{{ source.location }}"}',
				],
			],
			method: 'POST'
		);

		$this->assertSame($secret, $sent['query']['q']);
		$this->assertSame($range, $sent['query']['spin']);
		$this->assertSame('data-source', $sent['query']['tenant'], 'the source-authored query is rendered and wins');
		$this->assertSame($secret, $sent['headers']['x_trace']);
		$this->assertSame('live-secret-key', $sent['headers']['X-Api-Key'], 'the source-authored header is rendered and wins');
		$this->assertArrayNotHasKey('x-api-key', $sent['headers']);
		$this->assertSame('application/json', $sent['headers']['accept']);
		$this->assertSame('{"name": "{{ source.location }}"}', $sent['body']);
		$this->assertArrayNotHasKey(CallService::CALLER_INPUT, $sent);
		$this->assertStringNotContainsString('live-secret-key', (string)json_encode([$sent['query'], $sent['body'], $sent['headers']['x_trace']]));
	}//end testCallerInputIsNotRenderedAndSourceWins()

	/**
	 * Api-f1: per-call json, query and headers are sent literally and win over
	 * the source's value for the same key, while the source config is rendered.
	 *
	 * @return void
	 */
	public function testPerCallDataIsSentLiterallyAndSourceConfigIsRendered(): void {
		$sent = $this->send(
			config: [
				'json' => ['x' => '{{ source.location }}', 'k' => '{{ source.apikey }}'],
				'query' => ['q' => '{{ source.apikey }}'],
				'headers' => ['x-shared' => '{{ source.apikey }}'],
			],
			method: 'POST'
		);

		$this->assertSame(['x' => '{{ source.location }}', 'k' => '{{ source.apikey }}'], $sent['json']);
		$this->assertSame('{{ source.apikey }}', $sent['query']['q']);
		$this->assertSame('data-source', $sent['query']['tenant']);
		$this->assertSame('live-secret-key', $sent['headers']['X-Api-Key']);
		$this->assertSame('{{ source.apikey }}', $sent['headers']['x-shared'], 'the per-call header wins, unrendered');
		$this->assertArrayNotHasKey('X-Shared', $sent['headers']);
	}//end testPerCallDataIsSentLiterallyAndSourceConfigIsRendered()

	/**
	 * Api-f1: a string body passed per call is sent byte for byte.
	 *
	 * @return void
	 */
	public function testPerCallBodyIsNotRendered(): void {
		$body = '{"text": "{{ source.apikey }}", "loop": "{% for i in 1..3 %}x{% endfor %}"}';
		$sent = $this->send(config: ['body' => $body], method: 'POST');

		$this->assertSame($body, $sent['body']);
	}//end testPerCallBodyIsNotRendered()

	/**
	 * Api-f1: the page lands in a per-call body, and a cursor page is never rendered.
	 *
	 * @return void
	 */
	public function testPaginationPageIsAppliedAfterRendering(): void {
		$sent = $this->send(
			config: [
				'body' => '{"query":"x"}',
				'pagination' => ['paginationIn' => 'body', 'paginationQuery' => 'page', 'page' => 3],
			],
			method: 'POST'
		);
		$this->assertSame(['query' => 'x', 'page' => 3], json_decode($sent['body'], true));

		$cursor = '{{ source.apikey }}';
		$sent = $this->send(config: ['pagination' => ['paginationQuery' => 'cursor', 'page' => $cursor]]);
		$this->assertSame($cursor, $sent['query']['cursor']);
	}//end testPaginationPageIsAppliedAfterRendering()

	/**
	 * Pp-f1: a template left in per-call data is sent literally and logged
	 * once, naming the source and the keys but never the values.
	 *
	 * @return void
	 */
	public function testUnrenderedPerCallTemplateIsLoggedOnce(): void {
		$sent = $this->send(
			config: [
				'headers' => ['Authorization' => 'Bearer {{ source.apikey }}'],
				'query' => ['since' => "{{ 'now'|date('Y-m-d') }}", 'plain' => 'x'],
			]
		);

		$this->assertSame('Bearer {{ source.apikey }}', $sent['headers']['Authorization']);
		$this->assertCount(1, $this->warnings);
		$this->assertSame('src-uuid', $this->warnings[0]['source']);
		$this->assertSame(['query.since', 'headers.Authorization'], $this->warnings[0]['keys']);
		$this->assertStringNotContainsString('source.apikey', (string)json_encode($this->warnings));

		$this->warnings = [];
		$this->send(config: ['query' => ['plain' => 'x']]);
		$this->assertSame([], $this->warnings, 'no template, no warning');
	}//end testUnrenderedPerCallTemplateIsLoggedOnce()

	/**
	 * Cookie, Authorization and other credential or hop-by-hop headers are not proxied (iq-a-f4).
	 *
	 * @return void
	 */
	public function testCredentialHeadersAreNotForwarded(): void {
		$forwarded = EndpointService::forwardableHeaders(
			headers: [
				'cookie' => 'nc_session_id=abc; nc_token=def',
				'authorization' => 'Basic dXNlcjpwYXNzd29yZA==',
				'proxy_authorization' => 'Basic x',
				'requesttoken' => 'csrf',
				'x_api_key' => 'consumer-key',
				'apikey' => 'consumer-key',
				'x_auth_token' => 't',
				'host' => 'nextcloud.example',
				'connection' => 'keep-alive',
				'content_length' => '12',
				'x_forwarded_for' => '203.0.113.7',
				'accept' => 'application/hal+json',
				'content_type' => 'application/json',
				'accept_crs' => 'EPSG:4326',
				'x_doelbinding' => 'BRPACT',
				'if_match' => '"etag"',
			]
		);

		$this->assertSame(
			[
				'accept' => 'application/hal+json',
				'content_type' => 'application/json',
				'accept_crs' => 'EPSG:4326',
				'x_doelbinding' => 'BRPACT',
				'if_match' => '"etag"',
			],
			$forwarded
		);
	}//end testCredentialHeadersAreNotForwarded()

	/**
	 * A dashboard datasource hands its caller's params over as caller input.
	 *
	 * @return void
	 */
	public function testDatasourceParamsAreCallerInput(): void {
		$query = new DatasourceQuery(sourceId: 's', valueExpr: 'v', params: ['q' => '{{ source.apikey }}'], ttl: null);

		$this->assertSame([CallService::CALLER_INPUT => ['query' => ['q' => '{{ source.apikey }}']]], $query->requestConfig());
		$this->assertSame([], (new DatasourceQuery(sourceId: 's', valueExpr: 'v', params: [], ttl: null))->requestConfig());
	}//end testDatasourceParamsAreCallerInput()
}//end class
