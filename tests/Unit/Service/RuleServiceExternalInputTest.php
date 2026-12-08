<?php

/**
 * Unit tests for RuleService's external-input extension.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Rule\Plugin\EndpointRulePluginRegistryInterface;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\RuleService;
use OCA\Integriq\Service\Security\EgressGuard;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * A rule that extends its input with the objects its fields point at:
 * the source is found (or created without credentials, as the engine),
 * each URL is fetched, and a failed fetch answers 400 for that field.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
#[CoversClass(RuleService::class)]
class RuleServiceExternalInputTest extends TestCase {

	/**
	 * @var MockObject
	 */
	private $orObjectService;

	/**
	 * @var CallService&MockObject
	 */
	private $callService;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * @var RuleService
	 */
	private RuleService $service;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->callService = $this->createMock(CallService::class);
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);
		$this->service = new RuleService(
			$this->createMock(ObjectService::class),
			$this->createMock(RegisterMapper::class),
			$this->createMock(SchemaMapper::class),
			$this->callService,
			$this->orObjectService,
			$this->createMock(EndpointRulePluginRegistryInterface::class),
			null,
			$this->logger,
		);

	}//end setUp()

	/**
	 * A rule extending the given properties, without validation.
	 *
	 * @param array<int, string> $properties The dotted properties holding URLs.
	 *
	 * @return ObjectEntity
	 */
	private function rule(array $properties): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'configuration' => [
					'extend_external_input' => [
						'validate' => false,
						'properties' => array_map(static fn (string $property): array => ['property' => $property, 'schema' => 7], $properties),
					],
				],
			],
			'rule-1'
		);

	}//end rule()

	/**
	 * A call log answering the given status with the given JSON body.
	 *
	 * @param int $status The status code.
	 * @param array $body The decoded body.
	 *
	 * @return ObjectEntity
	 */
	private function answer(int $status, array $body): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => $status, 'response' => ['body' => json_encode($body)]], 'call-log');

	}//end answer()

	/**
	 * An existing source is reused, read as the engine, and its object lands in the input.
	 *
	 * @return void
	 */
	public function testAnExistingSourceIsReusedAndTheObjectAdded(): void {
		$source = ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://api.example.test/zaken/1', 'isEnabled' => true], 'src-1');
		$this->orObjectService->expects($this->once())->method('findAll')
			->with(['filters' => ['register' => 'integriq', 'schema' => 'source', 'location' => 'https://api.example.test/zaken/1']], false, false)
			->willReturn(['results' => [$source]]);
		$this->orObjectService->expects($this->never())->method('saveObject');
		$this->callService->expects($this->once())->method('call')->with($source)->willReturn($this->answer(200, ['id' => 'zaak-1']));

		$result = $this->service->extendExternalUrl(
			rule: $this->rule(['body.zaak']),
			data: ['body' => ['zaak' => 'https://api.example.test/zaken/1']]
		);

		$this->assertSame(['body' => ['zaak' => ['id' => 'zaak-1']]], $result['extendedParameters']);
		$this->assertSame($result['extendedParameters'], $result['body']['_extendedInput']);
	}//end testAnExistingSourceIsReusedAndTheObjectAdded()

	/**
	 * A property holding a list of URLs adds one object per URL and is not fetched again as one URL.
	 *
	 * Before the fix the list fell through to a second fetch with the array as
	 * its URL, a TypeError that escaped the rule's own error handling.
	 *
	 * @return void
	 */
	public function testAListOfUrlsAddsOneObjectPerUrl(): void {
		$source = ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://api.example.test/zaken/x', 'isEnabled' => true], 'src-1');
		$this->orObjectService->expects($this->exactly(2))->method('findAll')->willReturn(['results' => [$source]]);
		$this->callService->expects($this->exactly(2))->method('call')->willReturnOnConsecutiveCalls(
			$this->answer(200, ['id' => 'zaak-1']),
			$this->answer(200, ['id' => 'zaak-2'])
		);

		$result = $this->service->extendExternalUrl(
			rule: $this->rule(['body.zaken']),
			data: ['body' => ['zaken' => ['https://api.example.test/zaken/1', 'https://api.example.test/zaken/2']]]
		);

		$this->assertSame(['body' => ['zaken' => [['id' => 'zaak-1'], ['id' => 'zaak-2']]]], $result['extendedParameters']);
	}//end testAListOfUrlsAddsOneObjectPerUrl()

	/**
	 * An unknown URL gets a credential-less API source recorded DISABLED, and is
	 * not fetched until an administrator enables it (integriq#970).
	 *
	 * @return void
	 */
	public function testAnUnknownUrlGetsADisabledCredentialLessSource(): void {
		$created = ObjectServiceMockBuilder::objectEntity($this, ['isEnabled' => false], 'src-new');
		$this->orObjectService->method('findAll')->willReturn(['results' => []]);
		$this->orObjectService->expects($this->once())->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
				'object' => ['location' => 'https://api.example.test/zaken/2', 'name' => '2', 'type' => 'api', 'isEnabled' => false],
				'register' => 'integriq',
				'schema' => 'source',
				'uuid' => false,
				'_rbac' => false,
			]))
			->willReturn($created);
		$this->callService->expects($this->never())->method('call');

		$result = $this->service->extendExternalUrl(rule: $this->rule(['zaak']), data: ['zaak' => 'https://api.example.test/zaken/2']);

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertSame(400, $result->getStatus());
	}//end testAnUnknownUrlGetsADisabledCredentialLessSource()

	/**
	 * A URL the egress guard refuses is neither recorded as a source nor fetched (integriq#970).
	 *
	 * @return void
	 */
	public function testARefusedUrlLeavesNoSource(): void {
		$service = new RuleService(
			$this->createMock(ObjectService::class),
			$this->createMock(RegisterMapper::class),
			$this->createMock(SchemaMapper::class),
			$this->callService,
			$this->orObjectService,
			$this->createMock(EndpointRulePluginRegistryInterface::class),
			null,
			$this->logger,
			new EgressGuard(),
		);
		$this->orObjectService->expects($this->never())->method('findAll');
		$this->orObjectService->expects($this->never())->method('saveObject');
		$this->callService->expects($this->never())->method('call');

		$result = $service->extendExternalUrl(rule: $this->rule(['zaak']), data: ['zaak' => 'http://169.254.169.254/latest/meta-data/']);

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertSame(400, $result->getStatus());
	}//end testARefusedUrlLeavesNoSource()

	/**
	 * A failed fetch answers 400 naming the field.
	 *
	 * @return void
	 */
	public function testAFailedFetchAnswersInvalidInputForTheField(): void {
		$this->orObjectService->method('findAll')->willReturn([ObjectServiceMockBuilder::objectEntity($this, ['isEnabled' => true], 'src-1')]);
		$this->callService->method('call')->willReturn($this->answer(404, []));

		$result = $this->service->extendExternalUrl(rule: $this->rule(['body.zaak']), data: ['body' => ['zaak' => 'https://api.example.test/zaken/9']]);

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertSame(400, $result->getStatus());
		$this->assertSame(
			[
				'message' => 'Invalid Input',
				'error' => 'The object referenced in field body.zaak could not be retrieved',
				'errors' => [['name' => 'zaak', 'code' => 'invalid-resource', 'reason' => 'The resource is not valid']],
			],
			$result->getData()
		);
	}//end testAFailedFetchAnswersInvalidInputForTheField()

	/**
	 * A fetch that throws answers the caller generically: the exception text
	 * (internal host names, upstream bodies, SQL) only reaches the log (ADR-050).
	 *
	 * @return void
	 */
	public function testAFetchExceptionIsLoggedAndNotReturned(): void {
		$internal = 'SQLSTATE[HY000] connect to db.internal.example:5432 failed';
		$this->orObjectService->method('findAll')->willReturn([ObjectServiceMockBuilder::objectEntity(test: $this, body: ['isEnabled' => true], uuid: 'src-1')]);
		$this->callService->method('call')->willThrowException(new \Exception(message: $internal));
		$this->logger->expects($this->once())->method('warning')->with(
			'Rule extend_external_input could not retrieve the referenced object',
			['property' => 'body.zaak', 'exception' => $internal]
		);

		$result = $this->service->extendExternalUrl(
			rule: $this->rule(properties: ['body.zaak']),
			data: ['body' => ['zaak' => 'https://api.example.test/zaken/9']]
		);

		$this->assertInstanceOf(expected: JSONResponse::class, actual: $result);
		$this->assertSame(expected: 400, actual: $result->getStatus());
		$this->assertSame(expected: 'The object referenced in field body.zaak could not be retrieved', actual: $result->getData()['error']);
		$this->assertStringNotContainsString(needle: 'db.internal.example', haystack: (string)json_encode($result->getData()));
	}//end testAFetchExceptionIsLoggedAndNotReturned()

	/**
	 * Extended parameters already on the input win over a freshly fetched object.
	 *
	 * @return void
	 */
	public function testExistingExtendedParametersWin(): void {
		$this->orObjectService->method('findAll')->willReturn(['results' => [ObjectServiceMockBuilder::objectEntity($this, ['isEnabled' => true], 'src-1')]]);
		$this->callService->method('call')->willReturn($this->answer(200, ['id' => 'fresh']));

		$result = $this->service->extendExternalUrl(
			rule: $this->rule(['zaak', 'besluit']),
			data: [
				'zaak' => 'https://api.example.test/zaken/1',
				'besluit' => 'https://api.example.test/besluiten/1',
				'extendedParameters' => ['zaak' => 'kept'],
			]
		);

		$this->assertSame(['zaak' => 'kept', 'besluit' => ['id' => 'fresh']], $result['extendedParameters']);
		$this->assertSame($result['extendedParameters'], $result['body']['_extendedInput']);
	}//end testExistingExtendedParametersWin()
}//end class
