<?php

/**
 * Unit tests for VendorOperationCopy: the vendor operation an imported
 * endpoint proxies to is found by method and path shape, its components are
 * copied under a per-source prefix and its references follow them.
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

use OCA\Integriq\Service\Endpoint\UpstreamPathTemplate;
use OCA\Integriq\Service\OpenApi\VendorOperationCopy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for copying a vendor operation into a published document.
 */
#[CoversClass(VendorOperationCopy::class)]
#[UsesClass(UpstreamPathTemplate::class)]
class VendorOperationCopyTest extends TestCase {

	private const SOURCE = '1f2e-3d4c-5b6a-7980';

	/**
	 * A vendor document with two paths and components of several kinds.
	 *
	 * @return array<string,mixed> The document.
	 */
	private static function vendor(): array {
		return [
			'openapi' => '3.0.3',
			'paths' => [
				'not-an-item' => 'nonsense',
				'/pets' => [
					'get' => ['summary' => 'List pets'],
				],
				'/Pets/{petId}/' => [
					'parameters' => [['$ref' => '#/components/parameters/PetId'], 'not-a-parameter'],
					'get' => [
						'summary' => 'Show a pet',
						'operationId' => 'showPet',
						'servers' => [['url' => 'https://vendor.example']],
						'security' => [['key' => []]],
						'callbacks' => ['x' => []],
						'parameters' => [['name' => 'expand', 'in' => 'query']],
						'responses' => [
							'200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']]]],
							'404' => ['$ref' => '#/components/responses/NotFound'],
						],
						'x-other' => ['$ref' => 'https://elsewhere.example/schema.json'],
					],
					'delete' => ['summary' => 'Delete a pet'],
				],
			],
			'components' => [
				'schemas' => [
					'Pet' => ['type' => 'object', 'properties' => ['owner' => ['$ref' => '#/components/schemas/Owner']]],
					'Owner' => ['type' => 'object'],
				],
				'parameters' => ['PetId' => ['name' => 'petId', 'in' => 'path', 'required' => true]],
				'responses' => ['NotFound' => ['description' => 'Not found']],
				'securitySchemes' => ['key' => ['type' => 'apiKey']],
			],
		];
	}//end vendor()

	/**
	 * The operation matching upstreamPath and method is copied, prefixed, without servers, security and id.
	 *
	 * @return void
	 */
	public function testTheMatchingOperationIsCopiedWithPrefixedComponents(): void {
		$document = ['components' => ['schemas' => ['register.zaak' => ['type' => 'object']]]];
		$data = ['method' => 'get', 'endpoint' => 'gateway/pets/{{id}}', 'upstreamPath' => 'pets/{{ id }}'];

		$operation = (new VendorOperationCopy())->copy(document: $document, data: $data, vendor: self::vendor(), sourceId: self::SOURCE);

		$prefix = 'source-1f2e3d4c.';
		$this->assertSame(
			[
				'summary' => 'Show a pet',
				'parameters' => [['$ref' => '#/components/parameters/'.$prefix.'PetId'], ['name' => 'expand', 'in' => 'query']],
				'responses' => [
					'200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/'.$prefix.'Pet']]]],
					'404' => ['$ref' => '#/components/responses/'.$prefix.'NotFound'],
				],
				'x-other' => ['$ref' => 'https://elsewhere.example/schema.json'],
			],
			$operation
		);

		$this->assertSame(
			[
				'register.zaak' => ['type' => 'object'],
				$prefix.'Pet' => ['type' => 'object', 'properties' => ['owner' => ['$ref' => '#/components/schemas/'.$prefix.'Owner']]],
				$prefix.'Owner' => ['type' => 'object'],
			],
			$document['components']['schemas']
		);
		$this->assertSame([$prefix.'PetId' => ['name' => 'petId', 'in' => 'path', 'required' => true]], $document['components']['parameters']);
		$this->assertSame([$prefix.'NotFound' => ['description' => 'Not found']], $document['components']['responses']);
		$this->assertArrayNotHasKey('securitySchemes', $document['components']);
	}//end testTheMatchingOperationIsCopiedWithPrefixedComponents()

	/**
	 * Without upstreamPath the endpoint path is matched; an operation without shared parameters keeps its own.
	 *
	 * @return void
	 */
	public function testTheEndpointPathIsMatchedWithoutUpstreamPath(): void {
		$document = [];

		$operation = (new VendorOperationCopy())->copy(document: $document, data: ['method' => 'GET', 'endpoint' => '/pets'], vendor: self::vendor(), sourceId: 'abc');

		$this->assertSame(['summary' => 'List pets'], $operation);
		$this->assertArrayHasKey('source-abc.Pet', $document['components']['schemas']);
	}//end testTheEndpointPathIsMatchedWithoutUpstreamPath()

	/**
	 * No operation for the method or the path: null, and nothing is copied.
	 *
	 * @return void
	 */
	public function testAMissingOperationCopiesNothing(): void {
		$copy = new VendorOperationCopy();
		$document = ['paths' => []];

		$this->assertNull($copy->copy(document: $document, data: ['method' => 'post', 'endpoint' => 'pets'], vendor: self::vendor(), sourceId: self::SOURCE));
		$this->assertNull($copy->copy(document: $document, data: ['method' => 'get', 'endpoint' => 'owners'], vendor: self::vendor(), sourceId: self::SOURCE));
		$this->assertNull($copy->copy(document: $document, data: [], vendor: [], sourceId: self::SOURCE));
		$this->assertSame(['paths' => []], $document);
	}//end testAMissingOperationCopiesNothing()
}//end class
