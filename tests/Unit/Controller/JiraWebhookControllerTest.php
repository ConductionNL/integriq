<?php

/**
 * Tests for JiraWebhookController, the public Jira Cloud delivery endpoint.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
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

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\JiraWebhookController;
use OCA\Integriq\Controller\RawRequestBody;
use OCA\Integriq\Service\JiraTempoSync\CaseFollowUps;
use OCA\Integriq\Service\JiraTempoSync\CaseIndex;
use OCA\Integriq\Service\JiraTempoSync\FollowSink;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRelations;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRemoval;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCases;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookDeliveries;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookReceiver;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\SourceReader;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles\FakeSystemOperation;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The controller hands the raw body and the two Jira headers to the receiver
 * and answers its outcome with its status. Under PHPUnit the raw body is empty,
 * so a correct signature is the HMAC of the empty string.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class JiraWebhookControllerTest extends TestCase {

	private const SECRET = 'test-secret';

	/**
	 * While the sync is off a delivery answers 404 and Jira is not read.
	 *
	 * @return void
	 */
	public function testADeliveryWhileDisabledAnswers404(): void {
		$answer = $this->controller(enabled: false, headers: [])->receive();

		self::assertSame(404, $answer->getStatus());
		self::assertSame(['outcome' => 'disabled'], $answer->getData());
	}//end testADeliveryWhileDisabledAnswers404()

	/**
	 * A delivery without a valid X-Hub-Signature is refused with 401.
	 *
	 * @return void
	 */
	public function testAnUnsignedDeliveryIsRefused(): void {
		$headers = ['X-Atlassian-Webhook-Identifier' => 'delivery-1'];
		foreach (['', 'sha256='.hash_hmac('sha256', '', 'another-secret')] as $signature) {
			$answer = $this->controller(enabled: true, headers: $headers + ['X-Hub-Signature' => $signature])->receive();

			self::assertSame(401, $answer->getStatus());
			self::assertSame(['outcome' => 'refused'], $answer->getData());
		}
	}//end testAnUnsignedDeliveryIsRefused()

	/**
	 * The signature header reaches the receiver: a signed delivery without a
	 * delivery id gets past the signature and is refused for the missing id.
	 *
	 * @return void
	 */
	public function testTheSignatureHeaderIsPassedOn(): void {
		$answer = $this->controller(enabled: true, headers: ['X-Hub-Signature' => $this->signature()])->receive();

		self::assertSame(400, $answer->getStatus());
		self::assertSame(['outcome' => 'no-delivery-id'], $answer->getData());
	}//end testTheSignatureHeaderIsPassedOn()

	/**
	 * The delivery id header reaches the receiver too: a signed, identified
	 * delivery with an empty body is not an event and answers 202 ignored.
	 *
	 * @return void
	 */
	public function testASignedIdentifiedDeliveryReachesTheEventCheck(): void {
		$headers = ['X-Hub-Signature' => $this->signature(), 'X-Atlassian-Webhook-Identifier' => 'delivery-1'];
		$answer  = $this->controller(enabled: true, headers: $headers)->receive();

		self::assertSame(202, $answer->getStatus());
		self::assertSame(['outcome' => 'ignored'], $answer->getData());
	}//end testASignedIdentifiedDeliveryReachesTheEventCheck()

	/**
	 * The signature of the empty raw body under the test secret.
	 *
	 * @return string
	 */
	private function signature(): string {
		return 'sha256='.hash_hmac('sha256', '', self::SECRET);
	}//end signature()

	/**
	 * The controller over an in-memory setting and a request with the given headers.
	 *
	 * @param bool                  $enabled Whether the sync is enabled.
	 * @param array<string, string> $headers The request headers.
	 *
	 * @return JiraWebhookController The controller.
	 */
	private function controller(bool $enabled, array $headers): JiraWebhookController {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default=''): string => ($key === SyncSettings::SETTINGS_KEY)
				? (string) json_encode(['enabled' => $enabled, 'dryRun' => true, 'site' => 'https://example.atlassian.net', 'projects' => ['ABC'], 'webhookSecret' => 'credential-1'])
				: $default
		);

		$cache = $this->createMock(originalClassName: ICache::class);
		$cache->method('hasKey')->willReturn(false);
		$cache->method('set')->willReturn(true);
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		$reader = $this->createMock(originalClassName: SourceReader::class);
		$reader->expects($this->never())->method('get');
		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->expects($this->never())->method('upsert');
		$cases = $this->createMock(originalClassName: CaseIndex::class);

		$receiver = new JiraWebhookReceiver(
			settings: new SyncSettings(appConfig: $appConfig),
			credentials: (new FakeSystemOperation(secrets: ['credential-1' => self::SECRET]))->credentials(),
			deliveries: new JiraWebhookDeliveries(cacheFactory: $factory),
			reader: $reader,
			upserter: $upserter,
			removal: new JiraCaseRemoval(cases: $cases, upserter: $upserter),
			followUps: new CaseFollowUps(notes: $this->createMock(originalClassName: NoteSink::class), follows: $this->createMock(originalClassName: FollowSink::class)),
			logger: new NullLogger(),
			cases: new JiraIssueCases(relations: new JiraCaseRelations(index: $cases))
		);

		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => ($headers[$name] ?? ''));

		return new JiraWebhookController(
			appName: 'integriq',
			request: $request,
			receiver: $receiver,
			rawBody: new RawRequestBody()
		);
	}//end controller()
}//end class
