<?php

/**
 * Unit tests for the rewriting of public object urls in the query parameters of EndpointService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Tests\Helpers\MockableWith;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A query parameter that holds a public object url of this instance is paired
 * with the internal id the url points at, and every other value is left alone.
 */
#[CoversClass(EndpointService::class)]
class EndpointServiceRewriteReferencesTest extends TestCase {

	private const ID = '6f1c1a52-2f4f-4a53-9d0e-7a3a1b1e0c11';

	private const HOST = 'cloud.example.test';

	/**
	 * The endpoint lookups the service made, as the filters it asked for.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $lookups = [];

	/**
	 * The service over an instance with one trusted host and one GET endpoint, `zaken/{{id}}`.
	 *
	 * @param bool $endpointExists Whether the lookup finds the endpoint of the url.
	 *
	 * @return EndpointService
	 */
	private function service(bool $endpointExists=true): EndpointService {
		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['endpointArray' => ['zaken', '{{id}}']], 'ep-1');
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->method('findAll')->willReturnCallback(
			function (array $config) use ($endpoint, $endpointExists) {
				$this->lookups[] = $config['filters'];
				return ['results' => ($endpointExists === true ? [$endpoint] : [])];
			}
		);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default=null): mixed => ($key === 'trusted_domains' ? [self::HOST] : $default)
		);

		$schema = new class {
			/**
			 * @return array
			 */
			public function getProperties(): array {
				return ['zaak' => [], 'status' => []];
			}
		};
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$args = [];
		foreach ((new ReflectionMethod(EndpointService::class, '__construct'))->getParameters() as $param) {
			$args[$param->getName()] = match ($param->getName()) {
				'orObjectService' => $orObjectService,
				'config' => $config,
				'schemaMapper' => $schemaMapper,
				default => $param->isOptional() === true ? $param->getDefaultValue() : $this->createMock((string)$param->getType()),
			};
		}

		return new EndpointService(...$args);
	}//end service()

	/**
	 * Run the private rewrite on the parameters of a request.
	 *
	 * @param EndpointService $service    The service.
	 * @param array           $parameters The query parameters.
	 *
	 * @return array The rewritten parameters.
	 */
	private function rewrite(EndpointService $service, array $parameters): array {
		$method = new ReflectionMethod(EndpointService::class, 'rewriteExternalReferences');

		$mapper = $this->getMockBuilder(MockableWith::type(ORObjectService::class, ['getSchema']))
			->disableOriginalConstructor()
			->onlyMethods(['getSchema'])
			->getMock();
		$mapper->method('getSchema')->willReturn(42);

		return $method->invoke($service, $parameters, $mapper);
	}//end rewrite()

	/**
	 * The public url of a served zaak on the trusted host.
	 *
	 * @return string
	 */
	private static function publicUrl(): string {
		return 'https://'.self::HOST.'/index.php/apps/openregister/api/zaken/'.self::ID;
	}//end publicUrl()

	/**
	 * A url of this instance becomes the pair of the url and the id it ends in, after one lookup of its endpoint.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-public-urls-are-rewritten-to-internal-uuids-on-input
	 *
	 * @return void
	 */
	public function testAPublicUrlOfThisInstanceIsPairedWithItsInternalId(): void {
		$result = $this->rewrite($this->service(), ['zaak' => self::publicUrl(), 'status' => 'open', 'other' => 'x']);

		$this->assertSame([self::publicUrl(), self::ID], $result['zaak']);
		$this->assertSame('open', $result['status']);
		$this->assertSame('x', $result['other']);
		$this->assertCount(1, $this->lookups);
		$this->assertSame('zaken/'.self::ID, $this->lookups[0]['endpointRegex']);
		$this->assertSame('GET', $this->lookups[0]['method']);
	}//end testAPublicUrlOfThisInstanceIsPairedWithItsInternalId()

	/**
	 * A url of another host, a plain value, a list and a property outside the schema are not rewritten or looked up.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-public-urls-are-rewritten-to-internal-uuids-on-input
	 *
	 * @return void
	 */
	public function testOtherValuesAreLeftAsTheyAre(): void {
		$parameters = [
			'zaak' => 'https://elsewhere.example.test/index.php/apps/openregister/api/zaken/'.self::ID,
			'status' => 'open',
			'other' => self::publicUrl(),
		];

		$this->assertSame($parameters, $this->rewrite($this->service(), $parameters));
		$this->assertSame([], $this->lookups);

		$list = ['zaak' => [self::publicUrl()]];
		$this->assertSame($list, $this->rewrite($this->service(), $list));
		$this->assertSame([], $this->lookups);
	}//end testOtherValuesAreLeftAsTheyAre()

	/**
	 * A url of this instance whose endpoint does not exist stays as it was.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-public-urls-are-rewritten-to-internal-uuids-on-input
	 *
	 * @return void
	 */
	public function testAUrlWithoutAnEndpointStaysAUrl(): void {
		$parameters = ['zaak' => self::publicUrl()];

		$this->assertSame($parameters, $this->rewrite($this->service(endpointExists: false), $parameters));
		$this->assertCount(1, $this->lookups);
	}//end testAUrlWithoutAnEndpointStaysAUrl()
}//end class
