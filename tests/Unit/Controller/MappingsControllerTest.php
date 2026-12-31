<?php

/**
 * Unit tests for MappingsController's OpenRegister-dependent branches:
 * schema-validation errors on the test endpoint, saveObject() refusals and
 * the getObjects() register listing.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\MappingsController;
use OCA\Integriq\Controller\MappingTestRequest;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\Format\MappingOutput;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\SourceMappingService;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * MappingsController branches the other suites leave open.
 */
#[CoversClass(MappingsController::class)]
#[UsesClass(MappingTestRequest::class)]
#[UsesClass(MappingOutput::class)]
class MappingsControllerTest extends TestCase {

	/**
	 * Warnings the controller logged.
	 *
	 * @var array<int, string>
	 */
	private array $warnings = [];

	/**
	 * Build the controller.
	 *
	 * @param array<string, mixed> $params        The request parameters.
	 * @param ObjectService|null   $openRegisters What getOpenRegisters() returns.
	 * @param ContainerInterface   $container     The DI container.
	 * @param MappingService|null  $mapping       The mapping service.
	 *
	 * @return MappingsController The controller.
	 */
	private function controller(
		array $params,
		?ObjectService $openRegisters,
		?ContainerInterface $container = null,
		?MappingService $mapping = null
	): MappingsController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);

		$sourceMapping = $this->createMock(SourceMappingService::class);
		$sourceMapping->method('getOpenRegisters')->willReturn($openRegisters);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(IUser::class));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string|\Stringable $message): void {
				$this->warnings[] = (string)$message;
			}
		);

		return new MappingsController(
			'integriq',
			$request,
			($mapping ?? $this->createMock(MappingService::class)),
			$sourceMapping,
			$l,
			$session,
			$this->createMock(ActionAuthService::class),
			$logger,
			($container ?? $this->createMock(ContainerInterface::class))
		);
	}//end controller()

	/**
	 * A result that fails the schema reports the formatted Opis errors.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-test-endpoint-validates-against-a-schema-when-requested
	 */
	public function testAnInvalidResultReportsTheSchemaErrors(): void {
		$result = (new Validator())->validate((object)['fullName' => 'Ada'], '{"type":"object","required":["birthDate"]}');
		$handler = new class($result) {
			/**
			 * @param object $result The validation result to hand back.
			 */
			public function __construct(private object $result) {
			}

			/**
			 * @param array  $object The object.
			 * @param object $schema The schema.
			 *
			 * @return object
			 */
			public function validateObject(array $object, object $schema): object {
				return $this->result;
			}
		};

		$openRegisters = $this->getMockBuilder(\OCA\Integriq\Tests\Helpers\MockableWith::type(ObjectService::class, ['getCurrentSchemaEntity', 'getValidateHandler']))
			->disableOriginalConstructor()
			->onlyMethods(['setSchema', 'getCurrentSchemaEntity', 'getValidateHandler'])
			->getMock();
		$openRegisters->method('setSchema')->willReturnSelf();
		$openRegisters->method('getCurrentSchemaEntity')->willReturn(new \stdClass());
		$openRegisters->method('getValidateHandler')->willReturn($handler);

		$mapping = $this->createMock(MappingService::class);
		$mapping->method('executeMapping')->willReturn(['fullName' => 'Ada']);

		$sourceMapping = $this->createMock(SourceMappingService::class);
		$sourceMapping->method('getOpenRegisters')->willReturn($openRegisters);

		$params = ['inputObject' => ['name' => 'Ada'], 'mapping' => ['mapping' => ['fullName' => '{{ name }}']], 'schema' => 'person', 'validation' => true];
		$response = $this->controller($params, $openRegisters, null, $mapping)->test($sourceMapping);

		$data = $response->getData();
		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['fullName' => 'Ada'], $data['resultObject']);
		$this->assertFalse($data['isValid']);
		$this->assertSame(['/' => ['The required properties (birthDate) are missing']], $data['validationErrors']);
	}//end testAnInvalidResultReportsTheSchemaErrors()

	/**
	 * An inputObject that is not an object is a 400 naming the field, and the
	 * mapping engine is never called with it (it only maps arrays).
	 *
	 * @return void
	 */
	public function testANonObjectInputIs400(): void {
		foreach (['{"a":1}', 5, true] as $input) {
			$mapping = $this->createMock(MappingService::class);
			$mapping->expects($this->never())->method('executeMapping');

			$sourceMapping = $this->createMock(SourceMappingService::class);
			$params = ['inputObject' => $input, 'mapping' => ['mapping' => ['b' => 'a']]];
			$response = $this->controller($params, null, null, $mapping)->test($sourceMapping);

			$this->assertSame(400, $response->getStatus());
			$this->assertSame('`inputObject` must be a JSON object', $response->getData()['message']);
		}
	}//end testANonObjectInputIs400()

	/**
	 * A test without `inputObject` or without `mapping` is a 400 naming both
	 * fields, and the mapping engine is never called.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-test-endpoint-rejects-missing-required-fields
	 */
	public function testAMissingInputOrMappingIs400(): void {
		$cases = [
			['mapping' => ['mapping' => ['b' => 'a']]],
			['inputObject' => ['a' => 1]],
			[],
		];
		foreach ($cases as $params) {
			$mapping = $this->createMock(MappingService::class);
			$mapping->expects($this->never())->method('executeMapping');

			$sourceMapping = $this->createMock(SourceMappingService::class);
			$response = $this->controller($params, null, null, $mapping)->test($sourceMapping);

			$this->assertSame(400, $response->getStatus());
			$this->assertSame('Both `inputObject` and `mapping` are required', $response->getData()['message']);
		}
	}//end testAMissingInputOrMappingIs400()

	/**
	 * Without OpenRegister nothing can be saved: 412.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-persist-requires-openregister-and-an-object-field
	 */
	public function testSaveObjectWithoutOpenRegisterIs412(): void {
		$response = $this->controller(['object' => ['title' => 'x']], null)->saveObject();

		$this->assertSame(412, $response->getStatus());
		$this->assertSame(['error' => 'OpenRegister is not installed'], $response->getData());
	}//end testSaveObjectWithoutOpenRegisterIs412()

	/**
	 * A request without an object is a 400 and saves nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-persist-requires-openregister-and-an-object-field
	 */
	public function testSaveObjectWithoutAnObjectIs400(): void {
		$openRegisters = $this->createMock(ObjectService::class);
		$openRegisters->expects($this->never())->method('saveObject');

		$response = $this->controller(['register' => 'zaken'], $openRegisters)->saveObject();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['error' => 'Missing required `object` field'], $response->getData());
	}//end testSaveObjectWithoutAnObjectIs400()

	/**
	 * Without OpenRegister getObjects reports it and lists no registers.
	 *
	 * @return void
	 */
	public function testGetObjectsWithoutOpenRegister(): void {
		$response = $this->controller([], null)->getObjects();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['openRegisters' => false], $response->getData());
	}//end testGetObjectsWithoutOpenRegister()

	/**
	 * With OpenRegister the registers come from the RegisterMapper.
	 *
	 * @return void
	 */
	public function testGetObjectsListsTheRegisters(): void {
		$registers = [(object)['slug' => 'integriq'], (object)['slug' => 'zaken']];
		$mapper = $this->createMock(RegisterMapper::class);
		$mapper->expects($this->once())->method('findAll')->willReturn($registers);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(RegisterMapper::class)->willReturn($mapper);

		$response = $this->controller([], $this->createMock(ObjectService::class), $container)->getObjects();

		$this->assertSame(['openRegisters' => true, 'availableRegisters' => $registers], $response->getData());
		$this->assertSame([], $this->warnings);
	}//end testGetObjectsListsTheRegisters()

	/**
	 * A RegisterMapper that cannot be resolved yields an empty list and a warning.
	 *
	 * @return void
	 */
	public function testGetObjectsSurvivesAnUnresolvableMapper(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no mapper'));

		$response = $this->controller([], $this->createMock(ObjectService::class), $container)->getObjects();

		$this->assertSame(['openRegisters' => true, 'availableRegisters' => []], $response->getData());
		$this->assertSame(['[MappingsController] could not resolve RegisterMapper, returning empty register list: no mapper'], $this->warnings);
	}//end testGetObjectsSurvivesAnUnresolvableMapper()
}//end class
