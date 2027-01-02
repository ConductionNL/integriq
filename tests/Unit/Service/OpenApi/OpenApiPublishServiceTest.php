<?php

/**
 * Unit tests for OpenApiPublishService: the product and gateway documents are
 * valid OpenAPI 3.1, describe the gateway paths with the OpenRegister schema
 * and the stored vendor schemas, carry the authentication rule's scheme, mark
 * a deprecated product, and never contain a source location.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenApi
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-openapi-import-and-publish/specs/openapi-import-and-publish/spec.md#requirement-integriq-publishes-an-openapi-description-of-its-endpoints-req-oapi-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenApi;

use OCA\Integriq\Service\EndpointTargetResolver;
use OCA\Integriq\Service\OpenApi\OpenApiDocumentNormaliser;
use OCA\Integriq\Service\OpenApi\OpenApiPublishService;
use OCA\Integriq\Service\OpenApi\VendorOperationCopy;
use OCA\Integriq\Service\OpenApi\SwaggerOperationConverter;
use OCA\Integriq\Service\Endpoint\UpstreamPathTemplate;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use OCA\Integriq\Service\EndpointService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the published OpenAPI documents.
 */
#[CoversClass(OpenApiPublishService::class)]
#[UsesClass(OpenApiDocumentNormaliser::class)]
#[UsesClass(EndpointTargetResolver::class)]
#[UsesClass(EndpointService::class)]
#[UsesClass(VendorOperationCopy::class)]
#[UsesClass(SwaggerOperationConverter::class)]
#[UsesClass(UpstreamPathTemplate::class)]
class OpenApiPublishServiceTest extends TestCase {

	private const LOCATION = 'https://petstore.example.com/v1';

	private const SERVER = 'https://gemeente.example/index.php/apps/integriq/api/endpoint';

	/**
	 * The rows OpenRegister holds, by schema.
	 *
	 * @var array<string,array<int,array<string,mixed>>>
	 */
	private array $rows = [];

	/**
	 * The reads that fail, as `findAll:<schema>` or `find:<schema>`.
	 *
	 * @var array<int,string>
	 */
	private array $failing = [];

	/**
	 * The messages logged, as `<level>: <message>`.
	 *
	 * @var array<int,string>
	 */
	private array $logged = [];

	/**
	 * Build the default rows: a petstore source, an imported and a register endpoint, an API key rule, two products.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$vendor = json_decode((string) file_get_contents(__DIR__.'/../../../fixtures/openapi/petstore-swagger-2.0.json'), true, flags: JSON_THROW_ON_ERROR);
		// A vendor description that names its upstream address must not publish it.
		$vendor['paths']['/pets/{petId}']['get']['description'] = 'Proxied from '.self::LOCATION.'/pets.';
		$this->rows = [
			'source' => [['uuid' => 'src-1', 'name' => 'Petstore', 'location' => self::LOCATION, 'type' => 'api', 'openApiDocument' => $vendor]],
			'endpoint' => [
				[
					'uuid' => 'ep-pet',
					'slug' => 'vendor-show-pet',
					'name' => 'showPetById',
					// As the import writes it: the gateway route in `endpoint`,
					// the vendor path in `upstreamPath`.
					'endpoint' => 'vendor/pets/{{petId}}',
					'upstreamPath' => 'pets/{{petId}}',
					'endpointArray' => ['vendor', 'pets', '{{petId}}'],
					'method' => 'GET',
					'targetType' => 'api',
					'targetId' => 'src-1',
					'rules' => ['rule-key'],
				],
				[
					'uuid' => 'ep-zaak',
					'name' => 'Zaken',
					'endpoint' => 'zaken',
					'endpointArray' => ['zaken'],
					'method' => 'GET',
					'targetType' => 'register/schema',
					'targetId' => 'zaken-register/zaak',
					'rules' => [],
				],
				['uuid' => 'ep-hidden', 'name' => 'Not in a product', 'endpoint' => 'internal', 'endpointArray' => ['internal'], 'method' => 'GET', 'targetType' => 'api', 'targetId' => 'src-1'],
			],
			'rule' => [
				['uuid' => 'rule-key', 'type' => 'authentication', 'configuration' => ['authentication' => ['type' => 'apikey', 'header' => 'X-Api-Key', 'keys' => ['never-published']]]],
			],
			'api_product' => [
				['uuid' => 'prod-1', 'name' => 'Zaken API', 'version' => '1.0.0', 'visibility' => 'public', 'status' => 'active', 'endpoints' => ['ep-zaak', 'vendor-show-pet']],
				['uuid' => 'prod-old', 'name' => 'Old', 'version' => '0.9.0', 'visibility' => 'public', 'status' => 'deprecated', 'sunsetDate' => '2027-01-01T00:00:00+00:00', 'endpoints' => ['ep-hidden']],
				['uuid' => 'prod-private', 'name' => 'Private', 'version' => '1.0.0', 'visibility' => 'private', 'status' => 'active', 'endpoints' => ['ep-hidden']],
			],
		];
	}//end setUp()

	/**
	 * An entity holding a row.
	 *
	 * @param array<string,mixed> $row The row.
	 *
	 * @return ObjectEntity The entity.
	 */
	private static function entity(array $row): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid((string) $row['uuid']);
		$entity->setObject($row);

		return $entity;
	}//end entity()

	/**
	 * The service, over mocked OpenRegister boundaries.
	 *
	 * @return OpenApiPublishService The service.
	 */
	private function service(): OpenApiPublishService {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				if (in_array('findAll:'.$config['filters']['schema'], $this->failing, true) === true) {
					throw new RuntimeException('database gone');
				}

				return ['results' => array_map(self::entity(...), ($this->rows[$config['filters']['schema']] ?? []))];
			}
		);
		$objects->method('find')->willReturnCallback(
			function (mixed $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
				$schema = $options?->schema;
				if (in_array('find:'.$schema, $this->failing, true) === true) {
					throw new RuntimeException('row locked');
				}

				foreach (($this->rows[$schema] ?? []) as $row) {
					if ($row['uuid'] === $id) {
						return self::entity(row: $row);
					}
				}

				return null;
			}
		);

		// OpenRegister's Register and Schema entities, as the accessors the resolver and the service read.
		$register = new class {
			/**
			 * The register id.
			 *
			 * @return int The id.
			 */
			public function getId(): int {
				return 3;
			}

			/**
			 * The register's schema ids.
			 *
			 * @return array<int,int> The ids.
			 */
			public function getSchemas(): array {
				return [7];
			}
		};
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);

		$schema = new class extends Schema {
			/**
			 * The schema id.
			 *
			 * @return int The id.
			 */
			public function getId(): int {
				return 7;
			}

			/**
			 * The schema slug.
			 *
			 * @return string The slug.
			 */
			public function getSlug(): string {
				return 'zaak';
			}

			/**
			 * The schema title.
			 *
			 * @return string The title.
			 */
			public function getTitle(): string {
				return 'Zaak';
			}

			/**
			 * The schema properties.
			 *
			 * @return array<string,array<string,string>> The properties.
			 */
			public function getProperties(): array {
				return ['identificatie' => ['type' => 'string'], 'omschrijving' => ['type' => 'string']];
			}

			/**
			 * The required properties.
			 *
			 * @return array<int,string> The names.
			 */
			public function getRequired(): array {
				return ['identificatie'];
			}
		};
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);
		$schemas->method('findBySlugInIds')->willReturn($schema);

		$logger = $this->createMock(LoggerInterface::class);
		foreach (['info', 'warning'] as $level) {
			$logger->method($level)->willReturnCallback(
				function (string $message) use ($level): void {
					$this->logged[] = $level.': '.$message;
				}
			);
		}

		return new OpenApiPublishService(
			objects: $objects,
			targets: new EndpointTargetResolver(registerMapper: $registers, schemaMapper: $schemas),
			schemaMapper: $schemas,
			logger: $logger
		);
	}//end service()

	/**
	 * Assert a document is valid OpenAPI 3.1 against the official 3.1 meta-schema.
	 *
	 * @param array<string,mixed> $document The document.
	 *
	 * @return void
	 */
	private function assertValidOpenApi31(array $document): void {
		// The official OpenAPI 3.1 meta-schema. Its Schema Object is `$dynamicRef: "#meta"`, which opis
		// resolves to the document root instead of the `$defs/schema` anchor; pinned to that anchor here.
		$meta = str_replace('"$dynamicRef": "#meta"', '"$ref": "#/$defs/schema"', (string) file_get_contents(__DIR__.'/../../../fixtures/openapi/oas-3.1-schema.json'));
		$schema = json_decode($meta);
		$validator = new Validator();
		// Validate, never fill: the meta-schema's defaults (style, explode) would otherwise be written into the data.
		$validator->parser()->setOption('allowDefaults', false);
		$result = $validator->validate(json_decode((string) json_encode($document)), $schema);

		$errors = [];
		if ($result->error() !== null) {
			$errors = (new ErrorFormatter())->format($result->error(), true);
		}

		$this->assertSame([], $errors, 'Not a valid OpenAPI 3.1 document.');
	}//end assertValidOpenApi31()

	/**
	 * A public product with a register and an imported endpoint: both paths, their schemas, the API key scheme, no upstream address.
	 *
	 * @return void
	 */
	public function testAProductDocumentDescribesItsEndpointsWithoutTheSourceLocation(): void {
		$document = $this->service()->productDocument(product: self::entity(row: $this->rows['api_product'][0]), serverUrl: self::SERVER);
		$this->assertValidOpenApi31(document: $document);
		$encoded = (string) json_encode($document);

		$this->assertSame('3.1.0', $document['openapi']);
		$this->assertSame('Zaken API', $document['info']['title']);
		$this->assertSame([['url' => self::SERVER]], $document['servers']);
		$this->assertSame(['/vendor/pets/{petId}', '/zaken'], array_keys($document['paths']));

		$this->assertStringNotContainsString('petstore.example.com', $encoded);
		$this->assertStringNotContainsString('never-published', $encoded);

		$zaken = $document['paths']['/zaken']['get'];
		$this->assertSame('#/components/schemas/register.zaak', $zaken['responses']['200']['content']['application/json']['schema']['properties']['results']['items']['$ref']);
		$zaak = $document['components']['schemas']['register.zaak'];
		$this->assertSame(['identificatie'], $zaak['required']);
		$this->assertSame(['identificatie' => ['type' => 'string'], 'omschrijving' => ['type' => 'string']], (array) $zaak['properties']);

		$pet = $document['paths']['/vendor/pets/{petId}']['get'];
		$this->assertSame('vendor-show-pet', $pet['operationId']);
		$this->assertSame('Info for a specific pet', $pet['summary']);
		$this->assertSame([['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], $pet['parameters']);
		$petSchema = $pet['responses']['200']['content']['application/json']['schema']['$ref'];
		$this->assertStringEndsWith('.Pet', $petSchema);
		$this->assertArrayHasKey(substr($petSchema, strlen('#/components/schemas/')), $document['components']['schemas']);
		$this->assertSame([['apiKey.X-Api-Key' => []]], $pet['security']);
		$this->assertSame(['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key'], $document['components']['securitySchemes']['apiKey.X-Api-Key']);
		$this->assertArrayNotHasKey('security', $zaken);
		$this->assertArrayNotHasKey('deprecated', $pet);
	}//end testAProductDocumentDescribesItsEndpointsWithoutTheSourceLocation()

	/**
	 * A deprecated product marks every operation deprecated and carries its sunset date.
	 *
	 * @return void
	 */
	public function testADeprecatedProductCarriesItsSunset(): void {
		$document = $this->service()->productDocument(product: self::entity(row: $this->rows['api_product'][1]), serverUrl: self::SERVER);
		$this->assertValidOpenApi31(document: $document);

		$this->assertSame('2027-01-01T00:00:00+00:00', $document['info']['x-sunset']);
		$this->assertTrue($document['paths']['/internal']['get']['deprecated']);
		$this->assertStringNotContainsString('petstore.example.com', (string) json_encode($document));
	}//end testADeprecatedProductCarriesItsSunset()

	/**
	 * The gateway document holds only the endpoints of public, active products.
	 *
	 * @return void
	 */
	public function testTheGatewayDocumentHoldsOnlyPublicActiveProducts(): void {
		$document = $this->service()->gatewayDocument(serverUrl: self::SERVER, version: '2.4.0');
		$this->assertValidOpenApi31(document: $document);

		$this->assertSame('2.4.0', $document['info']['version']);
		$this->assertSame(['/vendor/pets/{petId}', '/zaken'], array_keys($document['paths']));
		$this->assertStringNotContainsString('petstore.example.com', (string) json_encode($document));
	}//end testTheGatewayDocumentHoldsOnlyPublicActiveProducts()

	/**
	 * An empty gateway is still a valid document, and an endpoint without a schema is an open object.
	 *
	 * @return void
	 */
	public function testAnEmptyGatewayAndAnUndescribedEndpoint(): void {
		$this->rows['api_product'] = [];
		$empty = $this->service()->gatewayDocument(serverUrl: self::SERVER, version: '1.0.0');
		$this->assertValidOpenApi31(document: $empty);
		$this->assertSame('{}', json_encode($empty['paths']));

		$this->rows['source'][0]['openApiDocument'] = null;
		$this->rows['api_product'] = [['uuid' => 'p', 'visibility' => 'public', 'status' => 'active', 'endpoints' => ['ep-pet']]];
		$open = $this->service()->gatewayDocument(serverUrl: self::SERVER, version: '1.0.0');
		$this->assertValidOpenApi31(document: $open);
		$this->assertSame('object', $open['paths']['/vendor/pets/{petId}']['get']['responses']['200']['content']['application/json']['schema']['type']);
	}//end testAnEmptyGatewayAndAnUndescribedEndpoint()

	/**
	 * An endpoint routed with a trailing slash is published with it, written either way.
	 *
	 * The gateway's route regex keeps the slash, so the description must too; otherwise
	 * `/core/no-trailing-slash` never sees the path the gateway serves.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-api-design-rules-check/specs/api-design-rules/spec.md#requirement-the-dutch-api-design-rules-are-built-in-req-adrc-002
	 *
	 * @return void
	 */
	public function testATrailingSlashRouteIsPublishedWithItsSlash(): void {
		$api = ['method' => 'GET', 'targetType' => 'api', 'targetId' => 'src-1'];
		$slash = ['uuid' => 'ep-slash', 'name' => 'Besluiten', 'endpoint' => 'run/besluiten/'];
		$this->rows['endpoint'][] = $slash + ['endpointArray' => ['run', 'besluiten', '']] + $api;
		$this->rows['endpoint'][] = ['uuid' => 'ep-array', 'name' => 'Array only', 'endpointArray' => ['run', 'besluit', '']] + $api;
		$this->rows['endpoint'][] = ['uuid' => 'ep-root', 'name' => 'Root', 'endpoint' => '/', 'endpointArray' => ['', '']] + $api;
		$product = [
			'uuid' => 'p',
			'name' => 'Besluiten API',
			'visibility' => 'public',
			'status' => 'active',
			'endpoints' => ['ep-slash', 'ep-array', 'ep-root', 'ep-zaak'],
		];

		$document = $this->service()->productDocument(product: self::entity(row: $product), serverUrl: self::SERVER);
		$this->assertValidOpenApi31(document: $document);

		$this->assertSame(expected: ['/run/besluit/', '/run/besluiten/', '/zaken'], actual: array_keys($document['paths']));
	}//end testATrailingSlashRouteIsPublishedWithItsSlash()

	/**
	 * A product with one endpoint per row, published.
	 *
	 * @param array<int,string> $endpoints The endpoint uuids or slugs.
	 *
	 * @return array<string,mixed> The document.
	 */
	private function publish(array $endpoints): array {
		$product = ['uuid' => 'p', 'name' => 'Edge API', 'visibility' => 'public', 'status' => 'active', 'endpoints' => $endpoints];

		return $this->service()->productDocument(product: self::entity(row: $product), serverUrl: self::SERVER);
	}//end publish()

	/**
	 * Register writes take a body and answer one object, as does an item GET; rule types publish their schemes.
	 *
	 * @return void
	 */
	public function testRegisterWritesItemsAndRuleSchemes(): void {
		$register = ['targetType' => 'register/schema', 'targetId' => 'zaken-register/zaak'];
		$this->rows['endpoint'][] = [
			'uuid' => 'ep-create',
			'slug' => '',
			'name' => 'Maak zaak',
			'description' => 'Maakt een zaak aan.',
			'endpoint' => 'zaken',
			'method' => 'POST',
			'rules' => ['rule-jwt', 'basic-rule', 'rule-zgw', 'rule-hmac', 'rule-limit', 'rule-missing'],
		] + $register;
		$this->rows['endpoint'][] = ['uuid' => 'ep-item', 'name' => 'Zaak', 'endpoint' => 'zaken/{{id}}', 'endpointArray' => ['zaken', '{{id}}'], 'method' => 'GET'] + $register;
		$this->rows['endpoint'][] = ['uuid' => 'ep-weird', 'name' => 'Not a method', 'endpoint' => 'weird', 'method' => 'FETCH'] + $register;
		$this->rows['rule'] = [
			['uuid' => 'rule-jwt', 'type' => 'authentication', 'configuration' => ['authentication' => ['type' => 'jwt']]],
			['uuid' => 'rule-b', 'slug' => 'basic-rule', 'type' => 'authentication', 'configuration' => ['authentication' => ['type' => 'basic']]],
			['uuid' => 'rule-zgw', 'type' => 'authentication', 'configuration' => ['authentication' => ['type' => 'jwt-zgw']]],
			['uuid' => 'rule-hmac', 'type' => 'authentication', 'configuration' => ['authentication' => ['type' => 'hmac']]],
			// Not an authentication rule: its authentication block is never published.
			['uuid' => 'rule-limit', 'type' => 'rateLimit', 'configuration' => ['authentication' => ['type' => 'oauth']]],
		];

		$document = $this->publish(endpoints: ['ep-create', 'ep-item', 'ep-weird']);
		$this->assertValidOpenApi31(document: $document);

		$this->assertSame(['/zaken', '/zaken/{id}'], array_keys($document['paths']));
		$reference = ['$ref' => '#/components/schemas/register.zaak'];

		$create = $document['paths']['/zaken']['post'];
		$this->assertSame('ep-create', $create['operationId']);
		$this->assertSame('Maak zaak', $create['summary']);
		$this->assertSame('Maakt een zaak aan.', $create['description']);
		$this->assertSame(['required' => true, 'content' => ['application/json' => ['schema' => $reference]]], $create['requestBody']);
		$this->assertSame($reference, $create['responses']['200']['content']['application/json']['schema']);
		$this->assertSame([['bearerJwt' => []], ['basicAuth' => []]], $create['security']);
		$this->assertSame(['bearerJwt', 'basicAuth'], array_keys($document['components']['securitySchemes']));

		$item = $document['paths']['/zaken/{id}']['get'];
		$this->assertArrayNotHasKey('requestBody', $item);
		$this->assertSame($reference, $item['responses']['200']['content']['application/json']['schema']);
		$this->assertSame([['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], $item['parameters']);
	}//end testRegisterWritesItemsAndRuleSchemes()

	/**
	 * A register target that does not resolve is logged and published undescribed.
	 *
	 * @return void
	 */
	public function testAnUnresolvedRegisterTargetIsUndescribed(): void {
		$this->rows['endpoint'][] = ['uuid' => 'ep-bad', 'name' => 'Kapot', 'endpoint' => 'kapot', 'method' => 'GET', 'targetType' => 'register/schema', 'targetId' => 'no-schema'];

		$document = $this->publish(endpoints: ['ep-bad']);

		$schema = $document['paths']['/kapot']['get']['responses']['200']['content']['application/json']['schema'];
		$this->assertSame('Not described: this endpoint carries no schema.', $schema['description']);
		$this->assertArrayNotHasKey('components', $document);
		$this->assertCount(1, $this->logged);
		$this->assertStringStartsWith('info: integriq: no OpenRegister schema for published endpoint Kapot: ', $this->logged[0]);
	}//end testAnUnresolvedRegisterTargetIsUndescribed()

	/**
	 * A vendor document stored as JSON text is read; its path parameters are reconciled with the published path.
	 *
	 * @return void
	 */
	public function testVendorPathParametersFollowThePublishedPath(): void {
		$vendor = [
			'openapi' => '3.0.3',
			'paths' => [
				'/items/{id}' => [
					'get' => [
						'responses' => ['200' => ['description' => 'OK']],
						'parameters' => [
							'not-a-parameter',
							['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
							['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
							['name' => 'gone', 'in' => 'path', 'required' => true],
							['name' => 'q', 'in' => 'query'],
						],
					],
				],
			],
		];
		$this->rows['source'][] = ['uuid' => 'src-json', 'location' => 'https://items.example/api', 'openApiDocument' => json_encode($vendor)];
		$this->rows['endpoint'][] = [
			'uuid' => 'ep-items',
			'name' => 'Item',
			'description' => 'One item.',
			'endpoint' => 'gw/items/{{id}}/{{version}}',
			'upstreamPath' => 'items/{{id}}',
			'method' => 'GET',
			'targetType' => 'api',
			'targetId' => 'src-json',
		];

		$operation = $this->publish(endpoints: ['ep-items'])['paths']['/gw/items/{id}/{version}']['get'];

		$this->assertSame('One item.', $operation['description']);
		$this->assertSame(
			[
				['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
				['name' => 'q', 'in' => 'query'],
				['name' => 'version', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
			],
			$operation['parameters']
		);
	}//end testVendorPathParametersFollowThePublishedPath()

	/**
	 * Unreadable sources, unreadable vendor documents and unreadable rules are logged; the document is still built.
	 *
	 * @return void
	 */
	public function testUnreadableSourcesAndRulesAreLogged(): void {
		$api = ['method' => 'GET', 'targetType' => 'api'];
		$this->rows['source'][] = ['uuid' => 'src-bad', 'location' => 'https://bad.example', 'openApiDocument' => ['not' => 'openapi']];
		$this->rows['endpoint'][] = ['uuid' => 'ep-bad-doc', 'name' => 'Bad doc', 'endpoint' => 'bad', 'targetId' => 'src-bad'] + $api;
		$this->rows['endpoint'][] = ['uuid' => 'ep-no-source', 'name' => 'No source', 'endpoint' => 'none', 'targetId' => ''] + $api;

		$document = $this->publish(endpoints: ['ep-bad-doc', 'ep-no-source']);
		$this->assertSame(['/bad', '/none'], array_keys($document['paths']));
		$this->assertSame(
			['info: integriq: the OpenAPI document of source src-bad cannot be read: The document is not an OpenAPI 3.0, 3.1 or Swagger 2.0 document.'],
			$this->logged
		);

		$this->logged = [];
		$this->failing = ['find:source', 'findAll:rule'];
		$document = $this->publish(endpoints: ['ep-pet']);

		$pet = $document['paths']['/vendor/pets/{petId}']['get'];
		$this->assertSame('Not described: this endpoint carries no schema.', $pet['responses']['200']['content']['application/json']['schema']['description']);
		$this->assertArrayNotHasKey('security', $pet);
		$this->assertSame(
			[
				'warning: integriq: failed to read rule rows for the OpenAPI document: database gone',
				'info: integriq: source src-1 of a published endpoint cannot be read: row locked',
			],
			$this->logged
		);
	}//end testUnreadableSourcesAndRulesAreLogged()
}//end class
