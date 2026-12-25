<?php

/**
 * A call carries a source's request options, never its lifecycle settings.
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
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\RenderBoundarySimulatingObjectService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Twig\Loader\ArrayLoader;

/**
 * Drives a real CallService and inspects the Guzzle options it dispatches.
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-only-a-sources-request-options-reach-a-call-req-srl-001
 */
final class CallServiceRequestLifecycleSplitTest extends TestCase {

	/**
	 * The Guzzle method of the last dispatched call.
	 *
	 * @var string|null
	 */
	private ?string $method = null;

	/**
	 * The Guzzle options of the last dispatched call.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $captured = null;

	/**
	 * Call a source with the given configuration and return the dispatched options.
	 *
	 * @param array<string, mixed> $configuration The source's configuration.
	 *
	 * @return array<string, mixed> The Guzzle options.
	 */
	private function send(array $configuration): array {
		$double = new RenderBoundarySimulatingObjectService();
		$double->stored['src-uuid'] = [
			'name' => 'lifecycle-source',
			'isEnabled' => true,
			'location' => 'https://api.example.invalid',
			'configuration' => $configuration,
		];

		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$service = new CallService(
			$double,
			new ArrayLoader([]),
			$this->createMock(AuthenticationService::class),
			$appConfig,
			$this->createMock(LoggerInterface::class),
			$brokered,
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);

		$client = $this->createMock(Client::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) {
				$this->method   = $method;
				$this->captured = $options;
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
		$service->call(source: $source, endpoint: '/v1/items');
		$this->assertNotNull($this->captured, 'The outbound request must have been dispatched.');

		return $this->captured;
	}//end send()

	/**
	 * A flat source keeps its request options; its webhook, registration, probe, pace and paging stay out.
	 *
	 * The webhook template names a variable a call has no value for: rendering
	 * it with the call would fail, so it reaching Twig would show here.
	 *
	 * @return void
	 */
	public function testAFlatSourceSendsNoLifecycleSettings(): void {
		$options = $this->send(
			[
				'headers' => ['Accept' => 'application/json'],
				'headers.X-Source' => '{{ source.name }}',
				'query' => ['tenant' => 'a'],
				'timeout' => 7,
				'webhook' => ['registration' => ['create' => ['body' => ['url' => '{{ hookUrl.missing.deeper }}']]]],
				'registration' => ['manifest' => ['name' => 'an app']],
				'probeEndpoint' => '/myself',
				'probeSteps' => [['endpoint' => '/a', 'bodyHas' => 'id']],
				'pace' => ['minRemaining' => 5],
				'paging' => ['mode' => 'cursor'],
				'mockResponse' => ['status' => 500],
			]
		);

		$this->assertSame('application/json', $options['headers']['Accept']);
		$this->assertSame('lifecycle-source', $options['headers']['X-Source']);
		$this->assertSame(['tenant' => 'a'], $options['query']);
		$this->assertSame(7, $options['timeout']);
		foreach (['webhook', 'registration', 'probeEndpoint', 'probeSteps', 'pace', 'paging', 'mockResponse'] as $lifecycle) {
			$this->assertArrayNotHasKey($lifecycle, $options);
		}
	}//end testAFlatSourceSendsNoLifecycleSettings()

	/**
	 * Request options under `request` are rendered and sent, and win over the same top-level key.
	 *
	 * @return void
	 */
	public function testTheRequestObjectIsRenderedAndSent(): void {
		$options = $this->send(
			[
				'headers' => ['Accept' => 'text/plain'],
				'request' => [
					'headers' => ['Accept' => 'application/json', 'X-Source' => '{{ source.name }}'],
					'query' => ['expand' => 'all'],
				],
				'webhook' => ['events' => ['push']],
			]
		);

		$this->assertSame('application/json', $options['headers']['Accept']);
		$this->assertSame('lifecycle-source', $options['headers']['X-Source']);
		$this->assertSame(['expand' => 'all'], $options['query']);
		$this->assertArrayNotHasKey('request', $options);
		$this->assertArrayNotHasKey('webhook', $options);
	}//end testTheRequestObjectIsRenderedAndSent()

	/**
	 * A method override is a call setting, from the top level and from `request`, and is not sent on.
	 *
	 * @return void
	 */
	public function testAMethodOverrideStillApplies(): void {
		$options = $this->send(['request' => ['listMethod' => 'POST']]);

		$this->assertSame('POST', $this->method);
		$this->assertArrayNotHasKey('listMethod', $options);

		$this->send(['listMethod' => 'PUT']);
		$this->assertSame('PUT', $this->method);
	}//end testAMethodOverrideStillApplies()
}//end class
