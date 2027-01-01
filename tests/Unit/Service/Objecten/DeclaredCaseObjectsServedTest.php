<?php

/**
 * Unit tests proving an app's declared case objects are served from its declaration alone.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/objecten-api-facade/spec.md#scenario-dossiq-publishes-its-case-objects-without-a-controller
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\ObjecttypeDeclarationReader;
use OCA\Integriq\Service\Objecten\ObjecttypeEndpointHandler;
use OCA\Integriq\Service\Objecten\ObjecttypeRegistry;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An app that only ships `lib/Settings/objecttypes.json` has its objecttypes served.
 *
 * @spec openspec/specs/objecten-api-facade/spec.md#scenario-dossiq-publishes-its-case-objects-without-a-controller
 */
#[CoversClass(ObjecttypeDeclarationReader::class)]
#[CoversClass(ObjecttypeRegistry::class)]
#[CoversClass(ObjecttypeEndpointHandler::class)]
class DeclaredCaseObjectsServedTest extends TestCase {

	/**
	 * The temporary app directory.
	 *
	 * @var string
	 */
	private string $appDirectory = '';

	/**
	 * Create an app directory that holds only a declaration file.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->appDirectory = sys_get_temp_dir() . '/integriq-objecten-' . bin2hex(random_bytes(6));
		mkdir($this->appDirectory . '/lib/Settings', 0777, true);
		file_put_contents(
			$this->appDirectory . '/' . ObjecttypeDeclarationReader::DECLARATION_FILE,
			json_encode([
				'objecttypes' => [
					['uuid' => 'case-object-1', 'name' => 'zaakobject', 'register' => 'dossiq', 'schema' => 'caseObject'],
					['uuid' => 'case-object-2', 'name' => 'besluitobject', 'register' => 'dossiq', 'schema' => 'decisionObject'],
				],
			])
		);
	}//end setUp()

	/**
	 * Remove the temporary app directory.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		@unlink($this->appDirectory . '/' . ObjecttypeDeclarationReader::DECLARATION_FILE);
		@rmdir($this->appDirectory . '/lib/Settings');
		@rmdir($this->appDirectory . '/lib');
		@rmdir($this->appDirectory);
	}//end tearDown()

	/**
	 * The declared objecttypes are read, attributed to the app and served, with no code from the app.
	 *
	 * @return void
	 */
	public function testTheDeclaredCaseObjectsAreServedFromTheDeclarationAlone(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')->willReturn(['dossiq']);
		$appManager->method('getAppPath')->with('dossiq')->willReturn($this->appDirectory);

		$declarations = (new ObjecttypeDeclarationReader($appManager, $this->createMock(LoggerInterface::class)))->read();
		$this->assertCount(2, $declarations);
		$this->assertSame('dossiq', $declarations[0]['declaredBy']);

		$registry = new ObjecttypeRegistry();
		$registry->load($declarations);
		$this->assertSame([], $registry->refused());
		$this->assertSame(['case-object-1', 'case-object-2'], array_column($registry->all(), 'uuid'));

		$answer = (new ObjecttypeEndpointHandler(objecttypes: $registry))->show(uuid: 'case-object-1', baseUrl: 'https://x.nl/api/v2');
		$this->assertSame(200, $answer['status']);
		$this->assertSame('zaakobject', $answer['body']['name']);

	}//end testTheDeclaredCaseObjectsAreServedFromTheDeclarationAlone()

	/**
	 * An app that is enabled but declares nothing contributes no objecttype.
	 *
	 * @return void
	 */
	public function testAnAppWithoutADeclarationServesNothing(): void {
		unlink($this->appDirectory . '/' . ObjecttypeDeclarationReader::DECLARATION_FILE);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')->willReturn(['dossiq']);
		$appManager->method('getAppPath')->willReturn($this->appDirectory);

		$this->assertSame([], (new ObjecttypeDeclarationReader($appManager, $this->createMock(LoggerInterface::class)))->read());

	}//end testAnAppWithoutADeclarationServesNothing()

}//end class
