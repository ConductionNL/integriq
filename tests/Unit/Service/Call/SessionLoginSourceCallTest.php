<?php

/**
 * Tests for the session-login sender.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Call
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

namespace OCA\Integriq\Tests\Unit\Service\Call;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\Integriq\Service\Call\SessionCallRecorder;
use OCA\Integriq\Service\Call\SessionLoginSettings;
use OCA\Integriq\Service\Call\SessionLoginSourceCall;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Login, send with the token, renew once on 401, logout, and the read-only guard on the login.
 *
 * Synthetic values only: the token and credential below are invented.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
 */
class SessionLoginSourceCallTest extends TestCase {

	/**
	 * Every request the client double received: [method, url, options].
	 *
	 * @var array<int,array{0:string,1:string,2:array<string,mixed>}>
	 */
	private array $sent = [];

	/**
	 * The answers the client double gives, in order.
	 *
	 * @var array<int,Response|\Throwable>
	 */
	private array $answers = [];

	/**
	 * The broker double.
	 *
	 * @var BrokeredCallServiceInterface&MockObject
	 */
	private BrokeredCallServiceInterface $broker;

	/**
	 * Every login the recorder double received: [source uuid, exchange].
	 *
	 * @var array<int,array{0:string|null,1:array<string,mixed>}>
	 */
	private array $recorded = [];

	/**
	 * A sender whose client records every request and answers from $answers.
	 *
	 * @return SessionLoginSourceCall
	 */
	private function sender(): SessionLoginSourceCall {
		$client = $this->createMock(originalClassName: Client::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options = []): Response {
				$this->sent[] = [$method, $url, $options];
				$answer = array_shift($this->answers);
				if ($answer instanceof \Throwable) {
					throw $answer;
				}

				return $answer ?? new Response(200, [], '{}');
			}
		);

		$this->broker = $this->createMock(originalClassName: BrokeredCallServiceInterface::class);
		$this->broker->method('hydrateInjectableCredentials')->willReturnCallback(
			static function (array $sourceData): array {
				$sourceData['configuration']['authentication']['login']['body']['accessToken'] = 'resolved-secret';
				return $sourceData;
			}
		);

		$recorder = $this->createMock(originalClassName: SessionCallRecorder::class);
		$recorder->method('record')->willReturnCallback(
			function (ObjectEntity $source, array $exchange): void {
				$this->recorded[] = [$source->getUuid(), $exchange];
			}
		);

		return new SessionLoginSourceCall(broker: $this->broker, client: $client, recorder: $recorder);
	}//end sender()

	/**
	 * A session-login source, read-only with its login and logout declared.
	 *
	 * @param array<string,mixed> $extra Fields to replace.
	 *
	 * @return ObjectEntity
	 */
	private static function source(array $extra = []): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('5e55a0b1-0000-4000-8000-000000000001');
		$source->setObject(
			array_replace(
				[
					'location'      => 'https://books.example.invalid/',
					'auth'          => 'session-login',
					'readOnly'      => true,
					'readOnlyAllow' => [
						['method' => 'POST', 'endpoint' => '/v1/session'],
						['method' => 'DELETE', 'endpoint' => '/v1/session'],
					],
					'configuration' => [
						'authentication' => [
							'login'  => [
								'method'    => 'POST',
								'endpoint'  => '/v1/session',
								'body'      => ['accessToken' => ['credentialRef' => ['credentialName' => 'example-token']], 'source' => 'test'],
								'tokenPath' => 'token',
							],
							'send'   => ['header' => 'Authorization', 'prefix' => ''],
							'logout' => ['method' => 'DELETE', 'endpoint' => '/v1/session'],
						],
					],
				],
				$extra
			)
		);

		return $source;
	}//end source()

	/**
	 * One call to the source.
	 *
	 * @param string            $method The method.
	 * @param string            $path   The path on the source.
	 * @param ObjectEntity|null $source The source, the default one when null.
	 *
	 * @return array{source: ObjectEntity, method: string, url: string, options: array}
	 */
	private static function call(string $method, string $path, ?ObjectEntity $source = null): array {
		return [
			'source'  => ($source ?? self::source()),
			'method'  => $method,
			'url'     => 'https://books.example.invalid' . $path,
			'options' => ['headers' => ['Authorization' => 'stale', 'Accept' => 'application/json']],
		];
	}//end call()

	/**
	 * Only `auth: session-login` (any case) applies.
	 *
	 * @return void
	 */
	public function testItAppliesOnlyToSessionLoginSources(): void {
		$this->assertTrue(condition: SessionLoginSourceCall::applies(sourceData: ['auth' => ' Session-Login ']));
		$this->assertFalse(condition: SessionLoginSourceCall::applies(sourceData: ['auth' => 'passwork-session']));
		$this->assertFalse(condition: SessionLoginSourceCall::applies(sourceData: []));
	}//end testItAppliesOnlyToSessionLoginSources()

	/**
	 * The first call logs in with the resolved credential and carries the session token.
	 *
	 * @return void
	 */
	public function testTheFirstCallLogsInAndCarriesTheToken(): void {
		$sender        = $this->sender();
		$this->answers = [new Response(200, [], '{"token":"t1"}'), new Response(200, [], '[]')];

		$response = $sender->send(request: self::call(method: 'GET', path: '/v1/ledger?limit=2000'));
		$sender->send(request: self::call(method: 'GET', path: '/v1/relation'));

		$this->assertSame(expected: 200, actual: $response->getStatusCode());
		$this->assertSame(expected: ['POST', 'https://books.example.invalid/v1/session'], actual: [$this->sent[0][0], $this->sent[0][1]]);
		$this->assertSame(expected: ['accessToken' => 'resolved-secret', 'source' => 'test'], actual: $this->sent[0][2]['json']);
		$this->assertSame(expected: 't1', actual: $this->sent[1][2]['headers']['Authorization']);
		$this->assertSame(expected: 'application/json', actual: $this->sent[1][2]['headers']['Accept']);
		$this->assertCount(expectedCount: 3, haystack: $this->sent, message: 'the second call reuses the session');
	}//end testTheFirstCallLogsInAndCarriesTheToken()

	/**
	 * A 401 logs in again and repeats the call once, with the new token.
	 *
	 * @return void
	 */
	public function testAnExpiredSessionIsRenewedOnce(): void {
		$sender        = $this->sender();
		$this->answers = [
			new Response(200, [], '{"token":"t1"}'),
			new Response(401),
			new Response(200, [], '{"token":"t2"}'),
			new Response(401),
		];

		$response = $sender->send(request: self::call(method: 'GET', path: '/v1/ledger'));

		$this->assertSame(expected: 401, actual: $response->getStatusCode(), message: 'repeated once, never more');
		$this->assertCount(expectedCount: 4, haystack: $this->sent);
		$this->assertSame(expected: 't2', actual: $this->sent[3][2]['headers']['Authorization']);
	}//end testAnExpiredSessionIsRenewedOnce()

	/**
	 * A read-only source that does not declare its login sends nothing and answers 502.
	 *
	 * @return void
	 */
	public function testAnUndeclaredLoginOnAReadOnlySourceSendsNothing(): void {
		$sender = $this->sender();
		$this->broker->expects($this->never())->method('hydrateInjectableCredentials');

		$response = $sender->send(request: self::call(method: 'GET', path: '/v1/ledger', source: self::source(extra: ['readOnlyAllow' => []])));

		$this->assertSame(expected: 502, actual: $response->getStatusCode());
		$this->assertStringContainsString(needle: 'POST /v1/session is not one of its declared calls', haystack: (string)$response->getBody());
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testAnUndeclaredLoginOnAReadOnlySourceSendsNothing()

	/**
	 * The logout carries the token and ends the session; without a session nothing is sent.
	 *
	 * @return void
	 */
	public function testTheLogoutEndsTheSession(): void {
		$sender = $this->sender();
		$this->assertSame(expected: 204, actual: $sender->send(request: self::call(method: 'DELETE', path: '/v1/session'))->getStatusCode());
		$this->assertSame(expected: [], actual: $this->sent);

		$this->answers = [new Response(200, [], '{"token":"t1"}'), new Response(200), new Response(204), new Response(200, [], '{"token":"t2"}')];
		$sender->send(request: self::call(method: 'GET', path: '/v1/ledger'));
		$sender->send(request: self::call(method: 'delete', path: '/v1/session?x=1'));
		$sender->send(request: self::call(method: 'GET', path: '/v1/ledger'));

		$this->assertSame(expected: ['DELETE', 't1'], actual: [strtoupper($this->sent[2][0]), $this->sent[2][2]['headers']['Authorization']]);
		$this->assertSame(expected: 'POST', actual: $this->sent[3][0], message: 'the next call logs in again');
	}//end testTheLogoutEndsTheSession()

	/**
	 * A refused login, an answer without a token, a transfer failure and an unresolvable credential all answer 502.
	 *
	 * @return void
	 */
	public function testLoginFailuresAnswer502WithoutASecret(): void {
		$sender        = $this->sender();
		$this->answers = [
			new Response(403, [], '{"token":"ignored"}'),
			new Response(200, [], '{"other":"x"}'),
			new ConnectException('down', new Request('POST', 'https://books.example.invalid/v1/session')),
		];

		$bodies = [];
		for ($i = 0; $i < 3; $i++) {
			$response = $sender->send(request: self::call(method: 'GET', path: '/v1/ledger'));
			$this->assertSame(expected: 502, actual: $response->getStatusCode());
			$bodies[] = (string)$response->getBody();
		}

		$this->assertStringContainsString(needle: 'HTTP 403', haystack: $bodies[0]);
		$this->assertStringContainsString(needle: 'without a token', haystack: $bodies[1]);
		$this->assertStringContainsString(needle: 'ConnectException', haystack: $bodies[2]);
		$this->assertStringNotContainsString(needle: 'resolved-secret', haystack: implode(' ', $bodies));
	}//end testLoginFailuresAnswer502WithoutASecret()

	/**
	 * Every login, renewed or failed, is recorded with method, path, status and duration; never the credential or token.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-session-login-is-in-the-call-log-without-its-secrets
	 */
	public function testEachLoginIsRecordedWithoutItsSecrets(): void {
		$sender        = $this->sender();
		$this->answers = [
			new Response(200, [], '{"token":"t1"}'),
			new Response(401),
			new Response(200, [], '{"token":"t2"}'),
			new Response(200, [], '[]'),
			new Response(200),
		];

		$sender->send(request: self::call(method: 'GET', path: '/v1/ledger'));
		$sender->send(request: self::call(method: 'DELETE', path: '/v1/session'));

		$this->assertCount(expectedCount: 2, haystack: $this->recorded, message: 'the login and its renewal; the logout is an ordinary call');
		[$uuid, $exchange] = $this->recorded[0];
		$this->assertSame(expected: '5e55a0b1-0000-4000-8000-000000000001', actual: $uuid);
		$this->assertSame(expected: ['method', 'path', 'statusCode', 'statusMessage', 'durationMs'], actual: array_keys($exchange));
		$this->assertSame(expected: ['POST', '/v1/session', 200], actual: [$exchange['method'], $exchange['path'], $exchange['statusCode']]);
		$this->assertGreaterThanOrEqual(expected: 0, actual: $exchange['durationMs']);
		$flat = json_encode($this->recorded);
		$this->assertStringNotContainsString(needle: 'resolved-secret', haystack: $flat);
		$this->assertStringNotContainsString(needle: 't1', haystack: $flat);
		$this->assertStringNotContainsString(needle: 't2', haystack: $flat);
	}//end testEachLoginIsRecordedWithoutItsSecrets()

	/**
	 * A login that fails to transfer is recorded with status 0, and a failing recorder does not fail the login.
	 *
	 * @return void
	 */
	public function testAFailedTransferIsRecordedAndARecorderFailureIsHarmless(): void {
		$sender        = $this->sender();
		$this->answers = [new ConnectException('down', new Request('POST', 'https://books.example.invalid/v1/session'))];
		$sender->send(request: self::call(method: 'GET', path: '/v1/ledger'));
		$this->assertSame(expected: 0, actual: $this->recorded[0][1]['statusCode']);
		$this->assertStringContainsString(needle: 'ConnectException', haystack: $this->recorded[0][1]['statusMessage']);

		$client = $this->createMock(originalClassName: Client::class);
		$client->method('request')->willReturnOnConsecutiveCalls(new Response(200, [], '{"token":"t1"}'), new Response(200, [], '[]'));
		$recorder = $this->createMock(originalClassName: SessionCallRecorder::class);
		$recorder->method('record')->willThrowException(new \RuntimeException('log store down'));

		$sender   = new SessionLoginSourceCall(broker: $this->broker, client: $client, recorder: $recorder);
		$response = $sender->send(request: self::call(method: 'GET', path: '/v1/ledger'));

		$this->assertSame(expected: 200, actual: $response->getStatusCode());
	}//end testAFailedTransferIsRecordedAndARecorderFailureIsHarmless()

	/**
	 * A credential the broker cannot resolve answers 502 and sends nothing.
	 *
	 * @return void
	 */
	public function testAnUnresolvableCredentialSendsNothing(): void {
		$client = $this->createMock(originalClassName: Client::class);
		$client->expects($this->never())->method('request');
		$broker = $this->createMock(originalClassName: BrokeredCallServiceInterface::class);
		$broker->method('hydrateInjectableCredentials')->willThrowException(new BrokeredCallConfigurationException(message: 'no such credential'));

		$response = (new SessionLoginSourceCall(broker: $broker, client: $client))->send(request: self::call(method: 'GET', path: '/v1/ledger'));

		$this->assertSame(expected: 502, actual: $response->getStatusCode());
		$this->assertStringContainsString(needle: 'no such credential', haystack: (string)$response->getBody());
	}//end testAnUnresolvableCredentialSendsNothing()

	/**
	 * A source without an http(s) location, or a token at a nested path, is read as declared.
	 *
	 * @return void
	 */
	public function testSettingsEdges(): void {
		$sender   = $this->sender();
		$source   = self::source(extra: ['location' => 'ftp://x']);
		$response = $sender->send(request: self::call(method: 'GET', path: '/v1/ledger', source: $source));
		$this->assertStringContainsString(needle: 'http(s) location', haystack: (string)$response->getBody());

		$settings = new SessionLoginSettings(
			sourceData: [
				'configuration' => [
					'authentication' => ['login' => ['tokenPath' => 'data.session'], 'send' => ['header' => 'X-Session', 'prefix' => 'Bearer ']],
				],
			]
		);
		$answer = new Response(200, [], '{"data":{"session":"t9"}}');
		$this->assertSame(expected: ['X-Session' => 'Bearer t9'], actual: $settings->headerFrom(response: $answer));
		$this->assertFalse(condition: $settings->isLogout(method: 'DELETE', url: 'https://books.example.invalid/v1/session'));
		$this->assertSame(expected: 'POST', actual: $settings->loginLine()->method);
		$this->assertSame(expected: [], actual: $settings->loginOptions(resolved: [])['json']);
	}//end testSettingsEdges()
}//end class
