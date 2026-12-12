<?php

/**
 * Unit tests for ScriptRunnerClient.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Script
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Script;

use OCA\Integriq\Service\Script\ScriptRunFailedException;
use OCA\Integriq\Service\Script\ScriptRunnerClient;
use OCP\App\IAppManager;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * GIVEN AppAPI and the runner ExApp in some state WHEN the client asks for
 * health or runs a script THEN it answers, caches and fails as documented.
 */
#[CoversClass(ScriptRunnerClient::class)]
#[UsesClass(ScriptRunFailedException::class)]
class ScriptRunnerClientTest extends TestCase {

	/**
	 * AppAPI's PublicFunctions class name.
	 */
	private const PUBLIC_FUNCTIONS = 'OCA\\AppAPI\\PublicFunctions';

	/**
	 * Whether app_api is enabled.
	 *
	 * @var IAppManager&MockObject
	 */
	private IAppManager&MockObject $appManager;

	/**
	 * Resolves PublicFunctions.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The fake PublicFunctions: records calls, answers from its fields.
	 *
	 * @var object
	 */
	private object $publicFunctions;

	/**
	 * Fresh doubles per test; make sure the AppAPI class name resolves.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->publicFunctions = new class {
			/** @var array<string, mixed>|null */
			public ?array $exApp = ['enabled' => true];
			/** @var mixed */
			public mixed $answer = null;
			/** @var \Throwable|null */
			public ?\Throwable $throw = null;
			/** @var list<array<int, mixed>> */
			public array $calls = [];

			public function getExApp(string $appId): ?array {
				$this->calls[] = ['getExApp', $appId];
				return $this->exApp;
			}

			public function exAppRequest(string $appId, string $route, ?string $userId, string $method, array $params, array $options): mixed {
				$this->calls[] = ['exAppRequest', $appId, $route, $userId, $method, $params, $options];
				if ($this->throw !== null) {
					throw $this->throw;
				}

				return $this->answer;
			}
		};

		if (class_exists(self::PUBLIC_FUNCTIONS) === false) {
			class_alias(get_class($this->publicFunctions), self::PUBLIC_FUNCTIONS);
		}

		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('isEnabledForUser')->with('app_api')->willReturn(true);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->container->method('get')->with(self::PUBLIC_FUNCTIONS)->willReturn($this->publicFunctions);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A client over a cache factory that yields the given cache.
	 *
	 * @param ICache|null $cache The cache, or null for a factory that throws.
	 *
	 * @return ScriptRunnerClient
	 */
	private function client(?ICache $cache = null): ScriptRunnerClient {
		$factory = $this->createMock(ICacheFactory::class);
		if ($cache === null) {
			$factory->method('createDistributed')->willThrowException(new RuntimeException('no cache backend'));
		} else {
			$factory->expects($this->once())->method('createDistributed')->with('integriq_script_runner')->willReturn($cache);
		}

		return new ScriptRunnerClient(
			appManager: $this->appManager,
			container: $this->container,
			cacheFactory: $factory,
			logger: $this->logger
		);
	}//end client()

	/**
	 * A response with the given status and body.
	 *
	 * @param int   $status The status code.
	 * @param mixed $body   The body.
	 *
	 * @return IResponse
	 */
	private function response(int $status, mixed $body = null): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		return $response;
	}//end response()

	/**
	 * A cached '1' or '0' is answered without a request.
	 *
	 * @return void
	 */
	public function testCachedHealthIsAnsweredWithoutARequest(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->with('health')->willReturnOnConsecutiveCalls('1', '0');
		$cache->expects($this->never())->method('set');
		$this->container->expects($this->never())->method('get');

		$client = $this->client($cache);
		$this->assertTrue($client->isAvailable());
		$this->assertFalse($client->isAvailable());
	}//end testCachedHealthIsAnsweredWithoutARequest()

	/**
	 * A cache miss asks GET /health and caches a 2xx as '1' for 60 s.
	 *
	 * @return void
	 */
	public function testHealthyRunnerIsCachedAsAvailable(): void {
		$this->publicFunctions->answer = $this->response(204);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);
		$cache->expects($this->once())->method('set')->with('health', '1', 60);

		$this->assertTrue($this->client($cache)->isAvailable());
		$this->assertSame(
			['exAppRequest', 'flow-code-runner', '/health', null, 'GET', [], []],
			$this->publicFunctions->calls[1]
		);
	}//end testHealthyRunnerIsCachedAsAvailable()

	/**
	 * A non-2xx health answer is cached as '0'.
	 *
	 * @return void
	 */
	public function testUnhealthyRunnerIsCachedAsUnavailable(): void {
		$this->publicFunctions->answer = $this->response(300);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);
		$cache->expects($this->once())->method('set')->with('health', '0', 60);

		$this->assertFalse($this->client($cache)->isAvailable());
	}//end testUnhealthyRunnerIsCachedAsUnavailable()

	/**
	 * A 199 is not healthy either (lower bound).
	 *
	 * @return void
	 */
	public function testStatusBelow200IsUnavailable(): void {
		$this->publicFunctions->answer = $this->response(199);

		$this->assertFalse($this->client()->isAvailable());
	}//end testStatusBelow200IsUnavailable()

	/**
	 * Without a cache backend health is still answered.
	 *
	 * @return void
	 */
	public function testNoCacheBackendStillAnswers(): void {
		$this->publicFunctions->answer = $this->response(200);

		$this->assertTrue($this->client()->isAvailable());
	}//end testNoCacheBackendStillAnswers()

	/**
	 * AppAPI disabled: unavailable and no container lookup.
	 *
	 * @return void
	 */
	public function testAppApiDisabledIsUnavailable(): void {
		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('isEnabledForUser')->willReturn(false);
		$this->container->expects($this->never())->method('get');

		$this->assertFalse($this->client()->isAvailable());
	}//end testAppApiDisabledIsUnavailable()

	/**
	 * A disabled or unknown ExApp is unavailable without a request.
	 *
	 * @return void
	 */
	public function testDisabledExAppIsUnavailable(): void {
		$this->publicFunctions->exApp = ['enabled' => 0];
		$this->assertFalse($this->client()->isAvailable());

		$this->publicFunctions->exApp = null;
		$this->assertFalse($this->client()->isAvailable());

		$this->assertSame(['getExApp', 'flow-code-runner'], $this->publicFunctions->calls[0]);
		$this->assertCount(2, $this->publicFunctions->calls);
	}//end testDisabledExAppIsUnavailable()

	/**
	 * A throwing AppAPI is logged and treated as unreachable.
	 *
	 * @return void
	 */
	public function testThrowingRequestIsLoggedAndUnavailable(): void {
		$this->publicFunctions->throw = new RuntimeException('connection refused');
		$this->logger->expects($this->once())
			->method('error')
			->with('[ScriptRunnerClient] request to flow-code-runner/health failed: connection refused');

		$this->assertFalse($this->client()->isAvailable());
	}//end testThrowingRequestIsLoggedAndUnavailable()

	/**
	 * AppAPI's error array (not an IResponse) is logged and treated as unreachable.
	 *
	 * @return void
	 */
	public function testErrorAnswerIsLoggedAndUnavailable(): void {
		$this->publicFunctions->answer = ['error' => 'ExApp not found'];
		$this->logger->expects($this->once())
			->method('error')
			->with('[ScriptRunnerClient] flow-code-runner/health answered an error');

		$this->assertFalse($this->client()->isAvailable());
	}//end testErrorAnswerIsLoggedAndUnavailable()

	/**
	 * Run POSTs the request with the timeout rounded up plus 5 s and returns the decoded body.
	 *
	 * @return void
	 */
	public function testRunPostsAndReturnsDecodedBody(): void {
		$answer = ['items' => [['a' => 1]], 'logs' => ['hi'], 'durationMs' => 12];
		$this->publicFunctions->answer = $this->response(200, json_encode($answer));
		$request = ['source' => 'return items;', 'mode' => 'all', 'items' => [], 'limits' => ['timeoutMs' => 2500]];

		$this->assertSame($answer, $this->client()->run($request));
		$this->assertSame(
			['exAppRequest', 'flow-code-runner', '/run', null, 'POST', $request, ['timeout' => 8]],
			$this->publicFunctions->calls[1]
		);
	}//end testRunPostsAndReturnsDecodedBody()

	/**
	 * Without limits the timeout defaults to 1 s plus the 5 s margin.
	 *
	 * @return void
	 */
	public function testRunDefaultsTheTimeout(): void {
		$this->publicFunctions->answer = $this->response(200, '{"items":[]}');

		$this->assertSame(['items' => []], $this->client()->run(['source' => 'x']));
		$this->assertSame(['timeout' => 6], $this->publicFunctions->calls[1][6]);
	}//end testRunDefaultsTheTimeout()

	/**
	 * An unreachable runner names the ExApp.
	 *
	 * @return void
	 */
	public function testRunWithoutRunnerThrows(): void {
		$this->publicFunctions->exApp = ['enabled' => false];

		$this->expectException(ScriptRunFailedException::class);
		$this->expectExceptionMessage('This script rule needs the flow-code-runner ExApp, which is not installed, not enabled or not answering.');
		$this->client()->run(['source' => 'x']);
	}//end testRunWithoutRunnerThrows()

	/**
	 * Bodies that cannot be read, and what each is reported as.
	 *
	 * @return array<string, array{0: int, 1: mixed, 2: string}>
	 */
	public static function badAnswers(): array {
		return [
			'non-string body'   => [200, null, 'The script runner answered HTTP 200 without a readable body.'],
			'invalid json'      => [502, '<html>bad gateway', 'The script runner answered HTTP 502 without a readable body.'],
			'json scalar'       => [200, '"ok"', 'The script runner answered HTTP 200 without a readable body.'],
			'script error'      => [200, '{"error":"ReferenceError: y"}', 'The script failed: ReferenceError: y'],
			'error wins on 500' => [500, '{"error":"timeout","items":[]}', 'The script failed: timeout'],
			'no items'          => [200, '{"logs":[]}', 'The script runner answered HTTP 200 without a list of items.'],
			'items not a list'  => [200, '{"items":"x"}', 'The script runner answered HTTP 200 without a list of items.'],
			'non-2xx with items' => [500, '{"items":[]}', 'The script runner answered HTTP 500 without a list of items.'],
			'1xx with items'    => [199, '{"items":[]}', 'The script runner answered HTTP 199 without a list of items.'],
		];
	}//end badAnswers()

	/**
	 * Each bad answer becomes a ScriptRunFailedException with its message.
	 *
	 * @param int    $status  The status code.
	 * @param mixed  $body    The body.
	 * @param string $message The expected message.
	 *
	 * @return void
	 */
	#[DataProvider('badAnswers')]
	public function testRunRejectsBadAnswers(int $status, mixed $body, string $message): void {
		$this->publicFunctions->answer = $this->response($status, $body);

		$this->expectException(ScriptRunFailedException::class);
		$this->expectExceptionMessage($message);
		$this->client()->run(['source' => 'x']);
	}//end testRunRejectsBadAnswers()
}//end class
