<?php

/**
 * Unit tests for the OpenAPI document controller.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 * @author   Conduction Development Team <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/integriq
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\OpenApiController;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Pins what GET /api/openapi.json serves.
 */
#[CoversClass(\OCA\Integriq\Controller\OpenApiController::class)]
class OpenApiControllerTest extends TestCase {

	/**
	 * Build the controller over an app directory.
	 *
	 * @param string $appPath The app directory.
	 *
	 * @return OpenApiController The controller.
	 */
	private function controller(string $appPath): OpenApiController {
		$appManager = $this->createMock(originalClassName: IAppManager::class);
		$appManager->method('getAppPath')->willReturn($appPath);
		$appManager->method('getAppVersion')->willReturn('9.8.7');

		return new OpenApiController(
			request: $this->createMock(originalClassName: IRequest::class),
			appManager: $appManager
		);
	}//end controller()

	/**
	 * The shipped document is served with the installed version, readable from any origin.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#scenario-anyone-can-read-the-api-description
	 */
	public function testServesTheShippedDocument(): void {
		$response = $this->controller(appPath: dirname(__DIR__, 3))->show();
		$document = json_decode((string) json_encode($response->getData()), true);

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: '*', actual: $this->headersOf(response: $response)['Access-Control-Allow-Origin']);
		$this->assertSame(expected: '9.8.7', actual: $document['info']['version']);
		$this->assertArrayHasKey(key: '/openapi.json', array: $document['paths']);
	}//end testServesTheShippedDocument()

	/**
	 * A client that is not signed in may read the document: show() is a
	 * public page without CSRF, so Nextcloud lets an anonymous GET through.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-contract/spec.md#scenario-anyone-can-read-the-api-description
	 */
	public function testTheDocumentIsOpenToAnAnonymousClient(): void {
		$method = new \ReflectionMethod(OpenApiController::class, 'show');

		$this->assertCount(1, $method->getAttributes(\OCP\AppFramework\Http\Attribute\PublicPage::class));
		$this->assertCount(1, $method->getAttributes(\OCP\AppFramework\Http\Attribute\NoCSRFRequired::class));
	}//end testTheDocumentIsOpenToAnAnonymousClient()

	/**
	 * Empty JSON objects in the document stay objects when served.
	 *
	 * @return void
	 */
	public function testEmptyObjectsStayObjects(): void {
		$dir = sys_get_temp_dir().'/openapi-'.uniqid();
		mkdir($dir);
		file_put_contents($dir.'/openapi.json', '{"openapi":"3.0.3","info":{"version":"0"},"paths":{"/x":{"get":{"security":[{}]}}}}');

		$response = $this->controller(appPath: $dir)->show();
		unlink($dir.'/openapi.json');
		rmdir($dir);

		$this->assertStringContainsString(needle: '"security":[{}]', haystack: (string) json_encode($response->getData()));
	}//end testEmptyObjectsStayObjects()

	/**
	 * Without a document the endpoint answers 404 rather than an empty document.
	 *
	 * @return void
	 */
	public function testMissingDocumentIsNotFound(): void {
		$response = $this->controller(appPath: sys_get_temp_dir().'/no-such-app-'.uniqid())->show();

		$this->assertSame(expected: 404, actual: $response->getStatus());
		$this->assertSame(expected: '*', actual: $this->headersOf(response: $response)['Access-Control-Allow-Origin']);
	}//end testMissingDocumentIsNotFound()

	/**
	 * A readable file that is JSON but not a document (no info object) is answered as missing.
	 *
	 * @return void
	 */
	public function testAFileWithoutInfoIsNotFound(): void {
		$dir = sys_get_temp_dir().'/openapi-'.uniqid();
		mkdir($dir);
		file_put_contents($dir.'/openapi.json', '{"openapi":"3.0.3","paths":{}}');

		$response = $this->controller(appPath: $dir)->show();
		unlink($dir.'/openapi.json');
		rmdir($dir);

		$this->assertSame(expected: 404, actual: $response->getStatus());
	}//end testAFileWithoutInfoIsNotFound()

	/**
	 * The headers a response set, read without the server container that
	 * Response::getHeaders() needs.
	 *
	 * @param Response $response The response.
	 *
	 * @return array<string,string> The headers by name.
	 */
	private function headersOf(Response $response): array {
		$property = new ReflectionProperty(Response::class, 'headers');

		return $property->getValue($response);
	}//end headersOf()
}//end class
