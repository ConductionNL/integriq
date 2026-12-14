<?php

/**
 * Unit tests for SourceProbeNode (`openconnector.source-probe`).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use DateTime;
use DateTimeImmutable;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\RejectedPromise;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Flow\SourceCallNode;
use OCA\Integriq\Flow\SourceProbeNode;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\PeerCertificateReader;
use OCA\Integriq\Service\ResponseDecoder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowConcurrency;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\ObjectService as OpenRegisterObjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use UnexpectedValueException;

/**
 * Tests for the source probe flow node.
 */
class SourceProbeNodeTest extends TestCase {

	/**
	 * The call engine double.
	 *
	 * @var CallService&MockObject
	 */
	private $callService;

	/**
	 * The certificate reader double.
	 *
	 * @var PeerCertificateReader&MockObject
	 */
	private $certificates;

	/**
	 * The node under test.
	 *
	 * @var SourceProbeNode
	 */
	private SourceProbeNode $node;

	/**
	 * Build the probe over a real source-call node with doubles for its delegates.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->callService = $this->createMock(CallService::class);
		$this->certificates = $this->createMock(PeerCertificateReader::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->willReturn('/apps/integriq/img/flow-source-probe.svg');

		$source = new ObjectEntity();
		$source->setUuid('11111111-1111-1111-1111-111111111111');
		$source->setObject(['location' => 'https://cloud.example.nl', 'isEnabled' => true]);
		$objectService = $this->createMock(OpenRegisterObjectService::class);
		$objectService->method('find')->willReturn($source);

		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturn($owner);

		$flowOwner = new FlowOwner(
			userManager: $userManager,
			userSession: $this->createMock(IUserSession::class),
			l10n: $l10n
		);

		$sourceCallNode = new SourceCallNode(
			callService: $this->callService,
			concurrency: new FlowConcurrency(),
			objectService: $objectService,
			flowOwner: $flowOwner,
			l10n: $l10n,
			urlGenerator: $urlGenerator,
			logger: $this->createMock(LoggerInterface::class),
			decoder: new ResponseDecoder()
		);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturn(new DateTime('2026-12-13T08:00:00+00:00'));

		$this->node = new SourceProbeNode(
			sourceCallNode: $sourceCallNode,
			certificates: $this->certificates,
			objectService: $objectService,
			timeFactory: $timeFactory,
			l10n: $l10n,
			urlGenerator: $urlGenerator
		);

	}//end setUp()

	/**
	 * The palette metadata is present and app-namespaced.
	 *
	 * @return void
	 */
	public function testPaletteMetadata(): void {
		$this->assertSame('openconnector.source-probe', $this->node->getId());
		$this->assertNotSame('', $this->node->getDisplayName());
		$this->assertNotSame('', $this->node->getDescription());
		$this->assertNotSame('', $this->node->getIcon());

		$keys = $this->node->configKeys();
		foreach ($this->node->configForm() as $field) {
			$this->assertContains($field['key'], $keys);
		}

	}//end testPaletteMetadata()

	/**
	 * A source that answers is up, with its status, latency, body and certificate end.
	 *
	 * @return void
	 */
	public function testAnsweringSourceIsUpWithLatencyAndCertificateEnd(): void {
		$this->callService->method('callAsync')->willReturn(
			new FulfilledPromise($this->callLog(statusCode: 200, body: '{"versionstring":"31.0.4","maintenance":false}', responseTime: 42.2))
		);
		$this->certificates->expects($this->once())
			->method('notAfter')
			->with('https://cloud.example.nl')
			->willReturn(new DateTimeImmutable('2027-03-01T00:00:00+00:00'));

		$out = $this->node->execute(
			new FlowNodeCall([['json' => ['host' => 'cloud.example.nl']]], $this->config(), $this->context())
		);

		$this->assertCount(1, $out);
		$json = $out[0]['json'];
		$this->assertSame('cloud.example.nl', $json['host']);
		$this->assertTrue($json['probe']['up']);
		$this->assertSame(200, $json['probe']['status']);
		$this->assertSame(42, $json['probe']['latencyMs']);
		$this->assertSame('31.0.4', $json['probe']['body']['versionstring']);
		$this->assertNull($json['probe']['error']);
		$this->assertSame('2027-03-01T00:00:00+00:00', $json['probe']['certificateValidUntil']);
		$this->assertSame('2026-12-13T08:00:00+00:00', $json['probe']['checkedAt']);
		$this->assertSame(['host', 'probe'], array_keys($json));

	}//end testAnsweringSourceIsUpWithLatencyAndCertificateEnd()

	/**
	 * A source answering with an error status is down, and the run goes on even when the step says stop.
	 *
	 * @return void
	 */
	public function testErrorStatusIsDownAndDoesNotStopTheRun(): void {
		$this->callService->method('callAsync')->willReturn(
			new FulfilledPromise($this->callLog(statusCode: 503, body: 'Maintenance', responseTime: 12.0, statusMessage: 'Service Unavailable'))
		);
		$this->certificates->method('notAfter')->willReturn(new DateTimeImmutable('2026-12-01T00:00:00+00:00'));

		$context = $this->context() + ['step' => ['onError' => 'stop']];
		$out = $this->node->execute(new FlowNodeCall([['json' => []]], $this->config(), $context));

		$probe = $out[0]['json']['probe'];
		$this->assertFalse($probe['up']);
		$this->assertSame(503, $probe['status']);
		$this->assertNull($probe['latencyMs']);
		$this->assertStringContainsString('503', (string)$probe['error']);
		$this->assertSame('2026-12-01T00:00:00+00:00', $probe['certificateValidUntil']);
		$this->assertArrayNotHasKey(FlowNodeSupport::ERROR_KEY, $out[0]['json']);

	}//end testErrorStatusIsDownAndDoesNotStopTheRun()

	/**
	 * A source that cannot be reached at all is down without a status.
	 *
	 * @return void
	 */
	public function testUnreachableSourceIsDownWithoutStatus(): void {
		$this->callService->method('callAsync')->willReturn(
			new RejectedPromise(new RuntimeException('Connection refused'))
		);
		$this->certificates->method('notAfter')->willReturn(null);

		$out = $this->node->execute(new FlowNodeCall([['json' => []]], $this->config(), $this->context()));

		$probe = $out[0]['json']['probe'];
		$this->assertFalse($probe['up']);
		$this->assertNull($probe['status']);
		$this->assertStringContainsString('Connection refused', (string)$probe['error']);
		$this->assertNull($probe['certificateValidUntil']);

	}//end testUnreachableSourceIsDownWithoutStatus()

	/**
	 * With the certificate switched off, no handshake is made, and the result goes under the named field.
	 *
	 * @return void
	 */
	public function testCertificateOffMakesNoHandshake(): void {
		$this->callService->method('callAsync')->willReturn(
			new FulfilledPromise($this->callLog(statusCode: 200, body: '{}', responseTime: 5.0))
		);
		$this->certificates->expects($this->never())->method('notAfter');

		$config = ['certificate' => false, 'output' => 'workplace'] + $this->config();
		$out = $this->node->execute(new FlowNodeCall([['json' => []]], $config, $this->context()));

		$this->assertTrue($out[0]['json']['workplace']['up']);
		$this->assertNull($out[0]['json']['workplace']['certificateValidUntil']);

	}//end testCertificateOffMakesNoHandshake()

	/**
	 * One certificate read per source, however many items probe it.
	 *
	 * @return void
	 */
	public function testCertificateIsReadOncePerSource(): void {
		$this->callService->method('callAsync')->willReturn(
			new FulfilledPromise($this->callLog(statusCode: 200, body: '{}', responseTime: 5.0))
		);
		$this->certificates->expects($this->once())->method('notAfter')->willReturn(null);

		$out = $this->node->execute(new FlowNodeCall([['json' => []], ['json' => []]], $this->config(), $this->context()));

		$this->assertCount(2, $out);

	}//end testCertificateIsReadOncePerSource()

	/**
	 * Empty input makes no call.
	 *
	 * @return void
	 */
	public function testEmptyInputMakesNoCall(): void {
		$this->callService->expects($this->never())->method('callAsync');

		$this->assertSame([], $this->node->execute(new FlowNodeCall([], $this->config(), $this->context())));

	}//end testEmptyInputMakesNoCall()

	/**
	 * A certificate flag that is not a boolean is refused at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsNonBooleanCertificate(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/certificate/');

		$this->node->validateConfig(['certificate' => 'yes'] + $this->config());

	}//end testValidateRejectsNonBooleanCertificate()

	/**
	 * The source-call rules apply: a step without a source is refused at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsMissingSource(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/source/');

		$this->node->validateConfig(['endpoint' => '/status.php']);

	}//end testValidateRejectsMissingSource()

	/**
	 * A probe step configuration.
	 *
	 * @return array<string, mixed> The configuration.
	 */
	private function config(): array {
		return ['source' => 'nextcloud-public', 'endpoint' => '/status.php'];
	}//end config()

	/**
	 * A run context naming an owner.
	 *
	 * @return array<string, mixed> The context.
	 */
	private function context(): array {
		return ['triggeredBy' => 'alice', 'stepId' => 'step-probe'];
	}//end context()

	/**
	 * A CallLog shaped as `CallService` returns one.
	 *
	 * @param int    $statusCode    The HTTP status.
	 * @param string $body          The response body.
	 * @param float  $responseTime  The measured duration in milliseconds.
	 * @param string $statusMessage The reason phrase.
	 *
	 * @return ObjectEntity The CallLog.
	 */
	private function callLog(int $statusCode, string $body, float $responseTime, string $statusMessage='OK'): ObjectEntity {
		$callLog = new ObjectEntity();
		$callLog->setUuid('22222222-2222-2222-2222-222222222222');
		$callLog->setObject(
			[
				'statusCode' => $statusCode,
				'statusMessage' => $statusMessage,
				'response' => [
					'statusCode' => $statusCode,
					'statusMessage' => $statusMessage,
					'responseTime' => $responseTime,
					'headers' => ['Content-Type' => ['application/json']],
					'body' => $body,
					'encoding' => 'UTF-8',
				],
			]
		);

		return $callLog;
	}//end callLog()
}//end class
