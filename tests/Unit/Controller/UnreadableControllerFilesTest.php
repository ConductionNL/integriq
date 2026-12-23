<?php

/**
 * Controllers that read a file: an unreadable or non-object seed and an unreadable upload.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Controller\ActionMatrixController;
use OCA\Integriq\Controller\ConfigurationController;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\Configuration\ConfigurationUpload;
use OCA\Integriq\Service\ConfigurationImportPreviewService;
use OCA\Integriq\Service\ConfigurationService;
use OCA\Integriq\Service\ObjectRightsServiceInterface;
use OCA\Integriq\Service\Security\SecretRedactorInterface;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

require_once __DIR__ . '/Fixtures/PhpInputShadow.php';

/**
 * The file reads go through the controller namespace's file_get_contents fixture.
 */
#[CoversClass(ActionMatrixController::class)]
#[CoversClass(ConfigurationController::class)]
#[UsesClass(ActionAuthService::class)]
#[UsesClass(ConfigurationImportPreviewService::class)]
final class UnreadableControllerFilesTest extends TestCase {

	/**
	 * Drop the canned reads.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset($GLOBALS['integriqControllerFileContents']);
	}//end tearDown()

	/**
	 * The action matrix read with the shipped seed answering $seed.
	 *
	 * @param string|false $seed What reading the seed file gives.
	 *
	 * @return array<string, mixed>
	 */
	private function matrixWithSeed(string|false $seed): array {
		$path = (string)(new ReflectionClassConstant(ActionMatrixController::class, 'SEED_PATH'))->getValue();
		$GLOBALS['integriqControllerFileContents'] = [$path => $seed];

		$actionAuth = $this->createMock(ActionAuthServiceInterface::class);
		$actionAuth->method('getMatrix')->willReturn(['job.run' => ['ops']]);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('search')->willReturn([]);

		$controller = new ActionMatrixController(
			request: $this->createMock(IRequest::class),
			actionAuth: $actionAuth,
			groupManager: $groupManager,
			objectRights: $this->createMock(ObjectRightsServiceInterface::class)
		);

		return $controller->getMatrix()->getData();
	}//end matrixWithSeed()

	/**
	 * An unreadable seed leaves only the stored actions, with no labels or areas.
	 *
	 * @return void
	 */
	public function testAnUnreadableSeedLeavesOnlyTheStoredActions(): void {
		$data = $this->matrixWithSeed(false);

		self::assertSame(['job.run'], $data['actions']);
		self::assertSame([], $data['labels']);
		self::assertSame([], $data['areas']);
	}//end testAnUnreadableSeedLeavesOnlyTheStoredActions()

	/**
	 * A seed that decodes to a scalar is no seed.
	 *
	 * @return void
	 */
	public function testASeedThatIsNoObjectIsIgnored(): void {
		$data = $this->matrixWithSeed('42');

		self::assertSame(['job.run'], $data['actions']);
		self::assertSame([], $data['labels']);
	}//end testASeedThatIsNoObjectIsIgnored()

	/**
	 * A seed that is no JSON is ignored the same way.
	 *
	 * @return void
	 */
	public function testASeedThatIsNoJsonIsIgnored(): void {
		$data = $this->matrixWithSeed('{"actions":');

		self::assertSame(['job.run'], $data['actions']);
		self::assertSame([], $data['areas']);
	}//end testASeedThatIsNoJsonIsIgnored()

	/**
	 * A readable seed still gives its actions and labels (the canned read is used, not the shipped file).
	 *
	 * @return void
	 */
	public function testACannedSeedIsRead(): void {
		$data = $this->matrixWithSeed('{"actions":{"case.close":{}},"labels":{"case.close":"Close a case"}}');

		self::assertSame(['case.close', 'job.run'], $data['actions']);
		self::assertSame(['case.close' => 'Close a case'], $data['labels']);
	}//end testACannedSeedIsRead()

	/**
	 * An import preview of an uploaded file.
	 *
	 * @param string|false $contents What reading the upload gives.
	 *
	 * @return array{0: int, 1: mixed}
	 */
	private function previewUpload(string|false $contents): array {
		// The upload is read by ConfigurationUpload: a real temporary file, or a path that does not exist.
		$path = sys_get_temp_dir().'/integriq-missing-upload-'.uniqid();
		if ($contents !== false) {
			$path = (string) tempnam(sys_get_temp_dir(), 'integriq-upload-');
			file_put_contents($path, $contents);
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('tester');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$authConfig = $this->createMock(IAppConfig::class);
		$authConfig->method('getValueString')->willReturn('{}');
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(true);
		$groupManager->method('getUserGroupIds')->willReturn([]);

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturn(null);
		$request->method('getUploadedFile')->with('file')->willReturn(['tmp_name' => $path, 'name' => 'config.json']);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$orObjectService = ObjectServiceMockBuilder::make($this);
		$orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$controller = new ConfigurationController(
			'integriq',
			$request,
			$this->createMock(ConfigurationService::class),
			new ConfigurationImportPreviewService($orObjectService),
			$l10n,
			$userSession,
			new ActionAuthService($authConfig, $groupManager),
			new ConfigurationUpload(new ConfigurationDirectoryCodec($this->createMock(SecretRedactorInterface::class)))
		);

		$response = $controller->previewImport();
		return [$response->getStatus(), $response->getData()];
	}//end previewUpload()

	/**
	 * An upload that cannot be read is no document: the preview answers 400 asking for one.
	 *
	 * @return void
	 */
	public function testAnUnreadableUploadIsNoDocument(): void {
		[$status, $data] = $this->previewUpload(false);

		self::assertSame(Http::STATUS_BAD_REQUEST, $status);
		self::assertSame('Request must carry a JSON configuration document under "document"', $data['error']);
	}//end testAnUnreadableUploadIsNoDocument()

	/**
	 * A readable upload is decoded and previewed.
	 *
	 * @return void
	 */
	public function testAReadableUploadIsPreviewed(): void {
		[$status, $data] = $this->previewUpload('{"no-components":true}');

		self::assertSame(Http::STATUS_BAD_REQUEST, $status);
		self::assertNotSame('Request must carry a JSON configuration document under "document"', $data['error']);
	}//end testAReadableUploadIsPreviewed()

	/**
	 * A zip that is no configuration package answers 400 with the reason, not the "no document" error.
	 *
	 * @return void
	 */
	public function testABrokenZipAnswersWhyItIsNoPackage(): void {
		[$status, $data] = $this->previewUpload("PK\x03\x04 not really a zip");

		self::assertSame(Http::STATUS_BAD_REQUEST, $status);
		self::assertStringStartsWith('The zip could not be read', $data['error']);
	}//end testABrokenZipAnswersWhyItIsNoPackage()
}//end class
