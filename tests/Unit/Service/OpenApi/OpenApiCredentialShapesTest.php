<?php

/**
 * Unit tests for OpenApiCredentialShapes: every security scheme of an
 * imported document becomes a credential placeholder, and a stored document
 * keeps only the known keys of its security schemes.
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

use OCA\Integriq\Service\OpenApi\OpenApiCredentialShapes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for credential placeholders and secret stripping.
 */
#[CoversClass(OpenApiCredentialShapes::class)]
class OpenApiCredentialShapesTest extends TestCase {

	/**
	 * Each scheme type gives its placeholder; a non-array scheme is skipped.
	 *
	 * @return void
	 */
	public function testEverySchemeTypeGivesItsPlaceholder(): void {
		$document = [
			'components' => [
				'securitySchemes' => [
					'key' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'api_key', 'x-example' => 'secret-value'],
					'keyDefaults' => ['type' => 'apiKey'],
					'bearer' => ['type' => 'http'],
					'basic' => ['type' => 'http', 'scheme' => 'Basic'],
					'client' => [
						'type' => 'oauth2',
						'flows' => ['clientCredentials' => ['tokenUrl' => 'https://auth.example/token', 'scopes' => ['read' => 'Read', 'write' => 'Write']]],
					],
					'code' => ['type' => 'oauth2', 'flows' => ['authorizationCode' => ['tokenUrl' => 'https://auth.example/token']]],
					'oidc' => ['type' => 'openIdConnect', 'openIdConnectUrl' => 'https://auth.example/.well-known'],
					'broken' => 'not-a-scheme',
				],
			],
		];

		$placeholders = (new OpenApiCredentialShapes())->credentialPlaceholders(document: $document);

		$this->assertSame(
			[
				['scheme' => 'key', 'type' => 'apiKey', 'credentialRef' => null, 'supported' => true, 'in' => 'query', 'name' => 'api_key', 'required' => ['apiKey']],
				['scheme' => 'keyDefaults', 'type' => 'apiKey', 'credentialRef' => null, 'supported' => true, 'in' => 'header', 'name' => '', 'required' => ['apiKey']],
				['scheme' => 'bearer', 'type' => 'http', 'credentialRef' => null, 'supported' => true, 'httpScheme' => 'bearer', 'required' => ['token']],
				['scheme' => 'basic', 'type' => 'http', 'credentialRef' => null, 'supported' => true, 'httpScheme' => 'basic', 'required' => ['username', 'password']],
				[
					'scheme' => 'client',
					'type' => 'oauth2',
					'credentialRef' => null,
					'supported' => true,
					'flow' => 'clientCredentials',
					'tokenUrl' => 'https://auth.example/token',
					'scopes' => ['read', 'write'],
					'required' => ['clientId', 'clientSecret'],
				],
				[
					'scheme' => 'code',
					'type' => 'oauth2',
					'credentialRef' => null,
					'supported' => false,
					'flow' => 'clientCredentials',
					'tokenUrl' => '',
					'scopes' => [],
					'required' => ['clientId', 'clientSecret'],
				],
				['scheme' => 'oidc', 'type' => 'openIdConnect', 'credentialRef' => null, 'supported' => false, 'required' => []],
			],
			$placeholders
		);
		$this->assertStringNotContainsString('secret-value', (string) json_encode($placeholders));
	}//end testEverySchemeTypeGivesItsPlaceholder()

	/**
	 * A document without security schemes has no placeholders.
	 *
	 * @return void
	 */
	public function testNoSchemesNoPlaceholders(): void {
		$this->assertSame([], (new OpenApiCredentialShapes())->credentialPlaceholders(document: ['openapi' => '3.0.3']));
	}//end testNoSchemesNoPlaceholders()

	/**
	 * Swagger and OpenAPI 3 security schemes keep only their known keys; the rest of the document is untouched.
	 *
	 * @return void
	 */
	public function testStoredSchemesKeepOnlyTheirShape(): void {
		$document = [
			'swagger' => '2.0',
			'securityDefinitions' => [
				'oauth' => [
					'type' => 'oauth2',
					'flow' => 'application',
					'tokenUrl' => 'https://auth.example/token',
					'scopes' => ['read' => 'Read'],
					'authorizationUrl' => 'https://auth.example/authorize',
					'x-client-secret' => 'leaked',
				],
			],
			'components' => [
				'securitySchemes' => [
					'key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key', 'x-default' => 'leaked', 'example' => 'leaked'],
					// Swagger-only keys are not kept on an OpenAPI 3 scheme.
					'oauth' => ['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => 't']], 'tokenUrl' => 'dropped'],
				],
				'schemas' => ['Pet' => ['x-default' => 'kept']],
			],
		];

		$stored = (new OpenApiCredentialShapes())->withoutSecretShapes(document: $document);

		$this->assertSame(
			[
				'type' => 'oauth2',
				'flow' => 'application',
				'tokenUrl' => 'https://auth.example/token',
				'scopes' => ['read' => 'Read'],
				'authorizationUrl' => 'https://auth.example/authorize',
			],
			$stored['securityDefinitions']['oauth']
		);
		$this->assertSame(['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'], $stored['components']['securitySchemes']['key']);
		$this->assertSame(['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => 't']]], $stored['components']['securitySchemes']['oauth']);
		$this->assertSame(['Pet' => ['x-default' => 'kept']], $stored['components']['schemas']);
		$this->assertSame('2.0', $stored['swagger']);
	}//end testStoredSchemesKeepOnlyTheirShape()

	/**
	 * A document without security schemes, or with non-array ones, is returned as it is.
	 *
	 * @return void
	 */
	public function testADocumentWithoutSchemesIsUnchanged(): void {
		$document = ['openapi' => '3.1.0', 'securityDefinitions' => 'odd', 'components' => ['securitySchemes' => null]];

		$this->assertSame($document, (new OpenApiCredentialShapes())->withoutSecretShapes(document: $document));
	}//end testADocumentWithoutSchemesIsUnchanged()
}//end class
