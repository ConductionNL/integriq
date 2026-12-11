<?php

/**
 * Unit tests for SwaggerOperationConverter: a Swagger 2.0 path item, its
 * operations, parameters, body and form parameters and responses are
 * rewritten into their OpenAPI 3.x shape.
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
 * @spec openspec/changes/archive/2026-11-25-gateway-openapi-import-and-publish/specs/openapi-import-and-publish/spec.md#requirement-an-openapi-document-is-imported-as-a-source-and-endpoints-req-oapi-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenApi;

use OCA\Integriq\Service\OpenApi\SwaggerOperationConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for converting Swagger 2.0 path items.
 */
#[CoversClass(SwaggerOperationConverter::class)]
class SwaggerOperationConverterTest extends TestCase {

	/**
	 * A parameter's type keys move into its schema; collectionFormat and allowEmptyValue are dropped.
	 *
	 * @return void
	 */
	public function testAParameterKeepsItsTypeInASchema(): void {
		$converted = (new SwaggerOperationConverter())->parameterOf(
			parameter: [
				'name' => 'tags',
				'in' => 'query',
				'required' => false,
				'type' => 'array',
				'items' => ['type' => 'string'],
				'collectionFormat' => 'csv',
				'allowEmptyValue' => true,
				'minItems' => 1,
				'uniqueItems' => true,
			]
		);

		$this->assertSame(
			[
				'name' => 'tags',
				'in' => 'query',
				'required' => false,
				'schema' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'uniqueItems' => true],
			],
			$converted
		);
	}//end testAParameterKeepsItsTypeInASchema()

	/**
	 * A reference parameter passes through untouched, and a parameter without type keys gets no schema.
	 *
	 * @return void
	 */
	public function testAReferenceOrUntypedParameterIsKept(): void {
		$converter = new SwaggerOperationConverter();
		$reference = ['$ref' => '#/parameters/Limit', 'type' => 'integer'];

		$this->assertSame($reference, $converter->parameterOf(parameter: $reference));
		$this->assertSame(['name' => 'X-Trace', 'in' => 'header'], $converter->parameterOf(parameter: ['name' => 'X-Trace', 'in' => 'header']));
	}//end testAReferenceOrUntypedParameterIsKept()

	/**
	 * A path item: shared parameters, a body from the shared parameters, responses with content and headers.
	 *
	 * @return void
	 */
	public function testAPathItemWithABodyAndResponses(): void {
		$item = [
			'parameters' => [
				['name' => 'petId', 'in' => 'path', 'required' => true, 'type' => 'string'],
				['name' => 'pet', 'in' => 'body', 'description' => 'The pet', 'required' => true, 'schema' => ['$ref' => '#/components/schemas/Pet']],
				'not-a-parameter',
			],
			'put' => [
				'summary' => 'Replace a pet',
				'schemes' => ['https'],
				'responses' => [
					200 => [
						'description' => 'Replaced',
						'schema' => ['$ref' => '#/components/schemas/Pet'],
						'headers' => ['X-Rate-Limit' => ['type' => 'integer']],
					],
					'404' => ['$ref' => '#/responses/NotFound'],
				],
			],
			// Not an operation: skipped.
			'get' => 'nonsense',
			'x-vendor' => ['ignored' => true],
		];

		$converted = (new SwaggerOperationConverter())->pathItemOf(item: $item, consumes: ['application/json'], produces: ['application/json', 'application/xml']);

		$this->assertSame(['parameters', 'put'], array_keys($converted));
		$this->assertSame([['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], $converted['parameters']);

		$put = $converted['put'];
		$this->assertSame('Replace a pet', $put['summary']);
		$this->assertArrayNotHasKey('schemes', $put);
		$this->assertArrayNotHasKey('parameters', $put);
		$this->assertSame(
			['description' => 'The pet', 'required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']]]],
			$put['requestBody']
		);
		// PHP keeps a numeric status key as an int, whatever the cast.
		$this->assertSame([200, 404], array_keys($put['responses']));
		$this->assertSame(
			[
				'description' => 'Replaced',
				'content' => [
					'application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']],
					'application/xml' => ['schema' => ['$ref' => '#/components/schemas/Pet']],
				],
				'headers' => ['X-Rate-Limit' => ['schema' => ['type' => 'integer']]],
			],
			$put['responses']['200']
		);
		$this->assertSame(['$ref' => '#/responses/NotFound'], $put['responses']['404']);
	}//end testAPathItemWithABodyAndResponses()

	/**
	 * Operation media types win over the document's; a body without description or schema; no responses gives a default.
	 *
	 * @return void
	 */
	public function testOperationMediaTypesAndADefaultResponse(): void {
		$item = [
			'post' => [
				'consumes' => ['application/xml', '', 42],
				'produces' => ['text/plain'],
				'parameters' => [
					['name' => 'limit', 'in' => 'query', 'type' => 'integer'],
					['name' => 'raw', 'in' => 'body'],
				],
			],
			'delete' => [
				'responses' => ['204' => []],
			],
		];

		$converted = (new SwaggerOperationConverter())->pathItemOf(item: $item, consumes: ['application/json'], produces: ['application/json']);

		$this->assertArrayNotHasKey('parameters', $converted);
		$post = $converted['post'];
		$this->assertArrayNotHasKey('consumes', $post);
		$this->assertArrayNotHasKey('produces', $post);
		$this->assertSame([['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']]], $post['parameters']);
		$this->assertSame(['required' => false, 'content' => ['application/xml' => ['schema' => []]]], $post['requestBody']);
		$this->assertSame(['default' => ['description' => 'Response']], $post['responses']);

		$delete = $converted['delete'];
		$this->assertArrayNotHasKey('requestBody', $delete);
		$this->assertSame(['204' => ['description' => '']], $delete['responses']);
	}//end testOperationMediaTypesAndADefaultResponse()

	/**
	 * formData parameters become one object schema, urlencoded by default, multipart when consumed.
	 *
	 * @return void
	 */
	public function testFormParametersBecomeAnObjectRequestBody(): void {
		$item = [
			'post' => [
				'parameters' => [
					['name' => 'name', 'in' => 'formData', 'type' => 'string', 'required' => true],
					['name' => 'age', 'in' => 'formData', 'type' => 'integer', 'format' => 'int32'],
					['name' => 'note', 'in' => 'formData'],
					['name' => 'q', 'in' => 'query', 'type' => 'string'],
				],
				'responses' => ['200' => ['description' => 'OK']],
			],
			'patch' => [
				'consumes' => ['multipart/form-data'],
				'parameters' => [['name' => 'file', 'in' => 'formData', 'type' => 'file']],
				'responses' => ['200' => ['description' => 'OK']],
			],
		];

		$converted = (new SwaggerOperationConverter())->pathItemOf(item: $item, consumes: [], produces: []);

		$this->assertSame([['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]], $converted['post']['parameters']);
		$this->assertSame(
			[
				'content' => [
					'application/x-www-form-urlencoded' => [
						'schema' => [
							'type' => 'object',
							'properties' => [
								'name' => ['type' => 'string'],
								'age' => ['type' => 'integer', 'format' => 'int32'],
								'note' => ['type' => 'string'],
							],
							'required' => ['name'],
						],
					],
				],
			],
			$converted['post']['requestBody']
		);
		$this->assertSame(['200' => ['description' => 'OK']], $converted['post']['responses']);

		$this->assertArrayNotHasKey('parameters', $converted['patch']);
		$this->assertSame(
			['content' => ['multipart/form-data' => ['schema' => ['type' => 'object', 'properties' => ['file' => ['type' => 'file']]]]]],
			$converted['patch']['requestBody']
		);
	}//end testFormParametersBecomeAnObjectRequestBody()
}//end class
