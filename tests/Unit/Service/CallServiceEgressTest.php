<?php

/**
 * Unit tests: CallService refuses an internal, metadata or plain-http target, and every redirect to one (integriq#1004).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Exception\EgressRefusedException;
use OCA\Integriq\Service\Security\EgressGuard;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;
use Twig\Loader\ArrayLoader;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * The egress guard in CallService, through call().
 */
class CallServiceEgressTest extends TestCase {

	/**
	 * Objects saved through the object service: [object, schema].
	 *
	 * @var array<int,array{object:array<string,mixed>,schema:string|null}>
	 */
	private array $saved = [];

	/**
	 * The HTTP client double.
	 *
	 * @var Client&MockObject
	 */
	private Client $client;

	/**
	 * A CallService with a real egress guard whose DNS answers from a fixed table.
	 *
	 * @param bool $guarded Whether the guard is injected.
	 *
	 * @return CallService
	 */
	private function service(bool $guarded = true): CallService {
		$objectService = $this->createMock(originalClassName: ObjectService::class);
		$objectService->method('saveObject')->willReturnCallback(
			function ($object = [], ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$this->saved[] = ['object' => $object, 'schema' => $options->target->schema];
				$entity = new ObjectEntity();
				$entity->setUuid('saved-' . count($this->saved));
				$entity->setObject($object);
				return $entity;
			}
		);

		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);
		$appConfig->method('getValueInt')->willReturnArgument(2);
		$appConfig->method('getValueBool')->willReturnArgument(2);
		$appConfig->method('getValueString')->willReturnArgument(2);

		$clock = $this->createMock(originalClassName: ClockInterface::class);
		$clock->method('now')->willReturn(new DateTimeImmutable('2026-12-08T12:00:00+00:00'));

		$brokered = $this->createMock(originalClassName: BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$guard = null;
		if ($guarded === true) {
			$guard = new class () extends EgressGuard {
				/**
				 * Fixed answers instead of DNS.
				 *
				 * @param string $host The host.
				 *
				 * @return array<int,string>
				 */
				protected function addressesOf(string $host): array {
					return match ($host) {
						'zaken.example.invalid' => ['93.184.216.34'],
						'intern.example.invalid' => ['10.0.0.5'],
						default => [$host],
					};
				}//end addressesOf()
			};
		}

		$service = new CallService(
			objectService: $objectService,
			loader: new ArrayLoader([]),
			authenticationService: $this->createMock(originalClassName: AuthenticationService::class),
			appConfig: $appConfig,
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			brokeredCallService: $brokered,
			sensitiveFieldRegistry: new SensitiveFieldRegistry(),
			bodyCapturePolicy: new BodyCapturePolicy(
				appConfig: $appConfig,
				clock: $clock,
				userSession: $this->createMock(originalClassName: IUserSession::class)
			),
		);

		$this->client = $this->createMock(originalClassName: Client::class);
		$property = new ReflectionProperty(CallService::class, 'client');
		$property->setValue($service, $this->client);
		(new ReflectionProperty(CallService::class, 'egressGuard'))->setValue($service, $guard);
		// Settled even when null: inside a Nextcloud the container would otherwise supply the real guard.
		(new ReflectionProperty(CallService::class, 'egressGuardSettled'))->setValue($service, true);

		return $service;
	}//end service()

	/**
	 * An enabled source at a location.
	 *
	 * @param string $location The source location.
	 *
	 * @return ObjectEntity
	 */
	private function source(string $location): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('7d3f0c1e-5b2a-4c8d-9e6f-0a1b2c3d4e5f');
		$source->setObject(['name' => 'zaken', 'isEnabled' => true, 'location' => $location]);

		return $source;
	}//end source()

	/**
	 * The call logs written, oldest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function callLogs(): array {
		return array_values(
			array_map(
				static fn (array $row): array => $row['object'],
				array_filter($this->saved, static fn (array $row): bool => $row['schema'] === 'call_log')
			)
		);
	}//end callLogs()

	/**
	 * Targets no source may call without an allowlist entry, metadata ones never.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function refusedTargets(): array {
		return [
			'cloud metadata by address' => ['https://169.254.169.254', '/latest/meta-data/'],
			'cloud metadata by name'    => ['https://metadata.google.internal', '/computeMetadata/v1/'],
			'a private address'         => ['https://intern.example.invalid', '/api'],
			'loopback'                  => ['https://127.0.0.1:8080', '/index.php'],
			'plain http'                => ['http://zaken.example.invalid', '/api'],
			'an endpoint that swaps the host' => ['https://zaken.example.invalid', '@169.254.169.254/latest'],
		];
	}//end refusedTargets()

	/**
	 * A refused target sends nothing and leaves a 403 in the call log.
	 *
	 * @param string $location The source location.
	 * @param string $endpoint The endpoint.
	 *
	 * @return void
	 */
	#[DataProvider('refusedTargets')]
	public function testARefusedTargetIsNotCalled(string $location, string $endpoint): void {
		$service = $this->service();
		$this->client->expects($this->never())->method('request');

		$service->call(source: $this->source(location: $location), endpoint: $endpoint);

		$this->assertSame(expected: 403, actual: $this->callLogs()[0]['statusCode']);
	}//end testARefusedTargetIsNotCalled()

	/**
	 * A public https target is called, with every redirect judged before it is followed.
	 *
	 * @return void
	 */
	public function testAPublicTargetIsCalledAndItsRedirectsAreJudged(): void {
		$service = $this->service();
		$options = null;
		$this->client->expects($this->once())->method('request')->willReturnCallback(
			static function (string $method, string $url, array $requestOptions) use (&$options): Response {
				$options = $requestOptions;
				return new Response(200, [], '{}');
			}
		);

		$service->call(source: $this->source(location: 'https://zaken.example.invalid'), endpoint: '/api');

		$this->assertSame(expected: 200, actual: $this->callLogs()[0]['statusCode']);
		$onRedirect = $options['allow_redirects']['on_redirect'];
		$this->assertIsCallable(actual: $onRedirect);

		$this->expectException(exception: EgressRefusedException::class);
		$onRedirect(null, null, 'http://169.254.169.254/latest/meta-data/');
	}//end testAPublicTargetIsCalledAndItsRedirectsAreJudged()

	/**
	 * A redirect the guard refuses ends the call as a 403, not an exception.
	 *
	 * @return void
	 */
	public function testARefusedRedirectIsLoggedAs403(): void {
		$service = $this->service();
		$this->client->method('request')->willThrowException(
			new EgressRefusedException(message: 'The host "169.254.169.254" is link-local.')
		);

		$service->call(source: $this->source(location: 'https://zaken.example.invalid'), endpoint: '/api');

		$this->assertSame(expected: 403, actual: $this->callLogs()[0]['statusCode']);
	}//end testARefusedRedirectIsLoggedAs403()

	/**
	 * A source that turned redirects off keeps them off.
	 *
	 * @return void
	 */
	public function testRedirectsTurnedOffStayOff(): void {
		$method = new ReflectionMethod(CallService::class, 'guardRedirects');

		$config = $method->invoke($this->service(), ['allow_redirects' => false]);

		$this->assertFalse(condition: $config['allow_redirects']);
	}//end testRedirectsTurnedOffStayOff()

	/**
	 * Without a guard (a hand-built service) nothing changes.
	 *
	 * @return void
	 */
	public function testWithoutAGuardTheCallGoesOut(): void {
		$service = $this->service(guarded: false);
		$this->client->expects($this->once())->method('request')->willReturn(new Response(200, [], '{}'));

		$service->call(source: $this->source(location: 'http://127.0.0.1:8080'), endpoint: '/index.php');

		$this->assertSame(expected: 200, actual: $this->callLogs()[0]['statusCode']);
	}//end testWithoutAGuardTheCallGoesOut()
	/**
	 * egressRefusalFor() names the refusal for a refused URL and answers null for an allowed one.
	 *
	 * @return void
	 */
	public function testEgressRefusalForNamesTheRefusal(): void {
		$service = $this->service();

		$refusal = $service->egressRefusalFor(url: 'https://intern.example.invalid/api');

		$this->assertIsString(actual: $refusal);
		$this->assertStringContainsString(needle: 'intern.example.invalid', haystack: $refusal);
		$this->assertNull(actual: $service->egressRefusalFor(url: 'https://zaken.example.invalid/api'));
	}//end testEgressRefusalForNamesTheRefusal()

	/**
	 * An allowed redirect hop runs the source's own on_redirect callback afterwards.
	 *
	 * @return void
	 */
	public function testAnAllowedRedirectRunsTheEarlierCallback(): void {
		$method = new ReflectionMethod(CallService::class, 'guardRedirects');
		$seen = [];
		$earlier = static function ($request, $response, $uri) use (&$seen): void {
			$seen[] = (string)$uri;
		};

		$config = $method->invoke($this->service(), ['allow_redirects' => ['max' => 3, 'on_redirect' => $earlier]]);
		$config['allow_redirects']['on_redirect'](null, null, 'https://zaken.example.invalid/next');

		$this->assertSame(expected: 3, actual: $config['allow_redirects']['max']);
		$this->assertSame(expected: ['https://zaken.example.invalid/next'], actual: $seen);
	}//end testAnAllowedRedirectRunsTheEarlierCallback()

	/**
	 * renderValue() keeps non-string scalars in an array and renders the templated strings.
	 *
	 * @return void
	 */
	public function testRenderValueKeepsScalarsInArrays(): void {
		$method = new ReflectionMethod(CallService::class, 'renderValue');

		$rendered = $method->invoke(
			$this->service(),
			['n' => 5, 'flag' => true, 'name' => '{{ source.name }}', 'nested' => ['x' => '{{ source.name }}!']],
			['name' => 'zaken']
		);

		$this->assertSame(
			expected: ['n' => 5, 'flag' => true, 'name' => 'zaken', 'nested' => ['x' => 'zaken!']],
			actual: $rendered
		);
	}//end testRenderValueKeepsScalarsInArrays()
}//end class
