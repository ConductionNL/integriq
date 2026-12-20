<?php

/**
 * The Tempo webhook route: the subscription check and a delivery while disabled.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\RawRequestBody;
use OCA\Integriq\Controller\TempoWebhookController;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookDeliveries;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\SourceReader;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCA\Integriq\Service\JiraTempoSync\TempoWebhookReceiver;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles\FakeSystemOperation;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * REQ-JTS-016: the GET answers Tempo's challenge only while enabled; a delivery while disabled reads nothing.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
class TempoWebhookControllerTest extends TestCase {
	/**
	 * Enabled: the challenge is echoed as text/plain; a malformed one is refused.
	 *
	 * @return void
	 */
	public function testTheChallengeIsEchoedWhileEnabled(): void {
		$controller = $this->controller(enabled: true);

		$answer = $controller->verify(randomString: 'Some-Long_Value1');
		self::assertSame(expected: 200, actual: $answer->getStatus());
		self::assertSame(expected: 'Some-Long_Value1', actual: $answer->getData());
		self::assertSame(expected: 400, actual: $controller->verify(randomString: '<script>')->getStatus());
		self::assertSame(expected: 400, actual: $controller->verify()->getStatus());
	}//end testTheChallengeIsEchoedWhileEnabled()

	/**
	 * Disabled: the challenge and a delivery answer 404 and nothing is read.
	 *
	 * @return void
	 */
	public function testDisabledAnswers404(): void {
		$controller = $this->controller(enabled: false);

		self::assertSame(expected: 404, actual: $controller->verify(randomString: 'abc')->getStatus());
		self::assertSame(expected: '', actual: $controller->verify(randomString: 'abc')->getData());
		$answer = $controller->receive();
		self::assertSame(expected: 404, actual: $answer->getStatus());
		self::assertSame(expected: ['outcome' => 'disabled'], actual: $answer->getData());
	}//end testDisabledAnswers404()

	/**
	 * The controller over an in-memory setting.
	 *
	 * @param bool $enabled Whether the sync is enabled.
	 *
	 * @return TempoWebhookController The controller.
	 */
	private function controller(bool $enabled): TempoWebhookController {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default=''): string => ($key === SyncSettings::SETTINGS_KEY) ? (string) json_encode(['enabled' => $enabled]) : $default
		);
		$settings = new SyncSettings(appConfig: $appConfig);
		$reader   = $this->createMock(originalClassName: SourceReader::class);
		$reader->expects($this->never())->method('get');
		$receiver = new TempoWebhookReceiver(
			settings: $settings,
			credentials: (new FakeSystemOperation(secrets: []))->credentials(),
			deliveries: new JiraWebhookDeliveries(cacheFactory: $this->createMock(originalClassName: ICacheFactory::class)),
			reader: $reader,
			upserter: $this->createMock(originalClassName: ObjectUpserter::class),
			logger: new NullLogger()
		);

		return new TempoWebhookController(
			appName: 'integriq',
			request: $this->createMock(originalClassName: IRequest::class),
			receiver: $receiver,
			rawBody: new RawRequestBody(),
			settings: $settings
		);
	}//end controller()
}//end class
