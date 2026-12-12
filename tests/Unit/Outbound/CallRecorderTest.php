<?php

/**
 * Unit tests for CallRecorder's attempt bookkeeping: what a later attempt
 * stores of its response, and how an unreadable call or source is handled.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-every-outbound-call-is-a-record-with-its-request-and-its-response-req-ocd-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\BodyRedactor;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Outbound\Call\CallRecorder;
use OCA\Integriq\Service\Security\PersonalDataFields;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * One stored failed call; the source it went to is configured per test.
 */
#[CoversClass(CallRecorder::class)]
#[UsesClass(BodyRedactor::class)]
#[UsesClass(BodyCapturePolicy::class)]
#[UsesClass(PersonalDataFields::class)]
#[UsesClass(SensitiveFieldRegistry::class)]
class CallRecorderTest extends TestCase {

	/**
	 * The source the call went to.
	 *
	 * @var string
	 */
	private const SOURCE = '7d3f0c1e-5b2a-4c8d-9e6f-0a1b2c3d4e5f';

	/**
	 * Stored call records by uuid.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $records = [];

	/**
	 * What looking up the source answers: its data, null for no entity, or a throwable.
	 *
	 * @var array<string,mixed>|\Throwable|null
	 */
	private mixed $source = null;

	/**
	 * The `_multitenancy` flag of every call read.
	 *
	 * @var list<bool>
	 */
	private array $callReads = [];

	/**
	 * The recorder under test.
	 *
	 * @var CallRecorder
	 */
	private CallRecorder $recorder;

	/**
	 * Build the recorder on a capturing object service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->records = [
			'call-1' => [
				'source' => self::SOURCE,
				'target' => 'https://partner.example/api',
				'statusCode' => 502,
				'statusMessage' => 'Bad Gateway',
				'attempts' => 'not-a-list',
			],
		];

		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) {
				$this->records[(string)$options->uuid] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, (string)$options->uuid);
			}
		);
		$objectService->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true) {
				if ($options?->schema === 'source') {
					if ($this->source instanceof \Throwable) {
						throw $this->source;
					}

					if ($this->source === null) {
						return null;
					}

					return ObjectServiceMockBuilder::objectEntity($this, $this->source, (string)$id);
				}

				$this->callReads[] = $_multitenancy;
				if (isset($this->records[$id]) === false) {
					return null;
				}

				return ObjectServiceMockBuilder::objectEntity($this, $this->records[$id], (string)$id);
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnArgument(2);
		$this->recorder = new CallRecorder(
			$objectService,
			new BodyRedactor(new PersonalDataFields()),
			new BodyCapturePolicy($appConfig),
			new SensitiveFieldRegistry()
		);
	}//end setUp()

	/**
	 * A source whose investigation window is open for another hour.
	 *
	 * @return array<string,mixed> The source data.
	 */
	private static function openSource(): array {
		return ['bodyCaptureUntil' => (new \DateTimeImmutable('+1 hour'))->format('c')];
	}//end openSource()

	/**
	 * A stored attempts field that is not a list starts a fresh list.
	 *
	 * @return void
	 */
	public function testAStoredAttemptsFieldThatIsNotAListStartsAFreshOne(): void {
		$this->recorder->appendAttempt('call-1', ['statusCode' => 200, 'by' => 'alice', 'kind' => 'replayed']);

		$attempts = $this->records['call-1']['attempts'];
		$this->assertCount(1, $attempts);
		$this->assertSame('alice', $attempts[0]['by']);
		$this->assertSame('succeeded', $attempts[0]['outcome']);
		$this->assertSame(200, $this->records['call-1']['statusCode']);
	}//end testAStoredAttemptsFieldThatIsNotAListStartsAFreshOne()

	/**
	 * An unknown call is refused by the system read and by the organisation read alike.
	 *
	 * @return void
	 */
	public function testAnUnknownCallDoesNotExist(): void {
		try {
			$this->recorder->read('call-404');
			$this->fail('an unknown call must not read');
		} catch (DoesNotExistException $exception) {
			$this->assertSame('No call "call-404".', $exception->getMessage());
		}

		$this->expectException(DoesNotExistException::class);
		try {
			$this->recorder->readInOrganisation('call-404');
		} finally {
			$this->assertSame([false, true], $this->callReads, 'the system read is unscoped, the organisation read is not');
		}
	}//end testAnUnknownCallDoesNotExist()

	/**
	 * With the source's window closed an attempt's response is stored without its body, sensitive headers masked.
	 *
	 * @return void
	 */
	public function testAClosedWindowDropsTheAttemptsResponseBody(): void {
		$this->source = ['bodyCaptureUntil' => (new \DateTimeImmutable('-1 hour'))->format('c')];

		$this->recorder->appendAttempt(
			'call-1',
			[
				'statusCode' => 502,
				'response' => [
					'body' => '{"status":"down"}',
					'headers' => ['Cookie' => ['a=1', 'b=2'], 'Accept' => ['application/json']],
				],
			]
		);

		$response = $this->records['call-1']['response'];
		$this->assertArrayNotHasKey('body', $response);
		$this->assertSame(
			['Cookie' => [BodyRedactor::PLACEHOLDER, BodyRedactor::PLACEHOLDER], 'Accept' => ['application/json']],
			$response['headers']
		);
	}//end testAClosedWindowDropsTheAttemptsResponseBody()

	/**
	 * A source that cannot be read, or is no object, counts as a closed window.
	 *
	 * @return void
	 */
	public function testAnUnreadableSourceCountsAsAClosedWindow(): void {
		foreach ([new RuntimeException('source gone'), null] as $source) {
			$this->source = $source;

			$this->recorder->appendAttempt('call-1', ['statusCode' => 502, 'response' => ['body' => 'down', 'statusCode' => 502]]);

			$this->assertSame(['statusCode' => 502], $this->records['call-1']['response']);
		}
	}//end testAnUnreadableSourceCountsAsAClosedWindow()

	/**
	 * With the window open a response given as text is stored as the body; one that is neither text nor a map as nothing.
	 *
	 * @return void
	 */
	public function testAResponseGivenAsTextIsTheBody(): void {
		$this->source = self::openSource();

		$this->recorder->appendAttempt('call-1', ['statusCode' => 502, 'response' => 'gateway down']);
		$this->assertSame(['body' => 'gateway down'], $this->records['call-1']['response']);

		$this->recorder->appendAttempt('call-1', ['statusCode' => 502, 'response' => 42]);
		$this->assertSame([], $this->records['call-1']['response']);

		$this->recorder->appendAttempt('call-1', ['statusCode' => 502, 'response' => '']);
		$this->assertSame([], $this->records['call-1']['response']);
	}//end testAResponseGivenAsTextIsTheBody()
}//end class
