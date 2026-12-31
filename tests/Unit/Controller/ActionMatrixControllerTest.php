<?php

/**
 * Integriq — action matrix controller tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\ActionMatrixController;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\ObjectRightsServiceInterface;
use OCP\AppFramework\Http;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use OCA\Integriq\Tests\Support\FunctionShadow;

/**
 * The matrix read merges the seeded action keys and lists the groups; the write stores what it is given.
 */
#[CoversClass(\OCA\Integriq\Controller\ActionMatrixController::class)]
class ActionMatrixControllerTest extends TestCase {

	/**
	 * The mocked request.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest $request;

	/**
	 * The mocked action authorisation service.
	 *
	 * @var ActionAuthServiceInterface&MockObject
	 */
	private ActionAuthServiceInterface $actionAuth;

	/**
	 * The mocked group manager.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager $groupManager;

	/**
	 * Object rights writer mock.
	 *
	 * @var ObjectRightsServiceInterface&MockObject
	 */
	private ObjectRightsServiceInterface $objectRights;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->request      = $this->createMock(IRequest::class);
		$this->actionAuth   = $this->createMock(ActionAuthServiceInterface::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->objectRights = $this->createMock(ObjectRightsServiceInterface::class);
	}//end setUp()

	/**
	 * Build the controller under test.
	 *
	 * @return ActionMatrixController The controller.
	 */
	private function controller(): ActionMatrixController {
		return new ActionMatrixController(
			request: $this->request,
			actionAuth: $this->actionAuth,
			groupManager: $this->groupManager,
			objectRights: $this->objectRights
		);
	}//end controller()

	/**
	 * The seeded action keys from lib/actions.seed.json.
	 *
	 * @return array<int, string> The keys.
	 */
	private function seedKeys(): array {
		$seed = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/lib/actions.seed.json'), true);
		return array_keys($seed['actions']);
	}//end seedKeys()

	/**
	 * The read returns the stored matrix, every stored and seeded action once, sorted, and every group id.
	 *
	 * @return void
	 */
	public function testGetMatrixMergesSeedKeysAndListsGroups(): void {
		$matrix = ['zz.custom' => ['admin'], 'job.run' => ['ops']];
		$this->actionAuth->method('getMatrix')->willReturn($matrix);

		$admin = $this->createMock(IGroup::class);
		$admin->method('getGID')->willReturn('admin');
		$ops = $this->createMock(IGroup::class);
		$ops->method('getGID')->willReturn('ops');
		$this->groupManager->expects($this->once())->method('search')->with('')->willReturn([$admin, $ops]);

		$response = $this->controller()->getMatrix();
		$data     = $response->getData();

		$expected = array_values(array_unique(array_merge(['zz.custom', 'job.run'], $this->seedKeys())));
		sort($expected);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($matrix, $data['matrix']);
		$this->assertSame($expected, $data['actions']);
		$this->assertContains('zz.custom', $data['actions']);
		$this->assertContains('approval.approve', $data['actions']);
		$this->assertSame(['admin', 'ops'], $data['groups']);
	}//end testGetMatrixMergesSeedKeysAndListsGroups()

	/**
	 * An empty stored matrix still lists every seeded action.
	 *
	 * @return void
	 */
	public function testGetMatrixWithNothingStoredListsTheSeed(): void {
		$this->actionAuth->method('getMatrix')->willReturn([]);
		$this->groupManager->method('search')->willReturn([]);

		$data     = $this->controller()->getMatrix()->getData();
		$expected = $this->seedKeys();
		sort($expected);

		$this->assertSame([], $data['matrix']);
		$this->assertSame($expected, $data['actions']);
		$this->assertSame([], $data['groups']);
	}//end testGetMatrixWithNothingStoredListsTheSeed()

	/**
	 * Every seeded action comes with its label and its area for the screen.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-platform-action-rights-coverage/specs/action-authorization/spec.md#requirement-the-screen-groups-actions-by-area-with-labels-req-arc-002
	 */
	public function testGetMatrixGivesEachSeededActionALabelAndAnArea(): void {
		$this->actionAuth->method('getMatrix')->willReturn([]);
		$this->groupManager->method('search')->willReturn([]);

		$data = $this->controller()->getMatrix()->getData();

		$this->assertSame('Push through the StUF-ZKN bridge', $data['labels']['stuf-zkn.push']);
		$this->assertSame('Adapters', $data['areas']['stuf-zkn.push']);
		$this->assertSame('Send a text message', $data['labels']['sms.send']);
		$this->assertSame('Notifications', $data['areas']['sms.send']);
		$this->assertEqualsCanonicalizing($this->seedKeys(), array_keys($data['labels']));
		$this->assertEqualsCanonicalizing($this->seedKeys(), array_keys($data['areas']));
	}//end testGetMatrixGivesEachSeededActionALabelAndAnArea()

	/**
	 * The four Nextcloud-event subscribe actions are seeded admin-only and the
	 * matrix read lists each with its label and the Events area, so the
	 * existing editor shows them without a frontend change.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#scenario-the-seeded-actions-appear-in-the-admin-matrix-ui-without-ui-changes
	 */
	public function testTheFourNextcloudEventActionsAreListedDefaultingToAdmin(): void {
		$this->actionAuth->method('getMatrix')->willReturn([]);
		$this->groupManager->method('search')->willReturn([]);
		$seed = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/lib/actions.seed.json'), true);

		$data = $this->controller()->getMatrix()->getData();

		foreach (['files', 'calendar', 'tables', 'forms'] as $domain) {
			$action = 'event.subscribe-nextcloud-' . $domain;
			$this->assertSame(['admin'], $seed['actions'][$action], $action . ' defaults to admin');
			$this->assertContains($action, $data['actions']);
			$this->assertNotEmpty($data['labels'][$action]);
			$this->assertSame('Events', $data['areas'][$action]);
		}

	}//end testTheFourNextcloudEventActionsAreListedDefaultingToAdmin()

	/**
	 * The write stores the posted matrix and answers with the stored one.
	 *
	 * @return void
	 */
	public function testSetMatrixStoresThePostedMatrix(): void {
		$posted = ['job.run' => ['ops']];
		$this->request->method('getParam')->with('matrix')->willReturn($posted);
		$this->actionAuth->expects($this->once())->method('setMatrix')->with($posted);
		$this->actionAuth->method('getMatrix')->willReturn(['job.run' => ['ops', 'admin']]);

		$response = $this->controller()->setMatrix();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['matrix' => ['job.run' => ['ops', 'admin']], 'notApplied' => []], $response->getData());
	}//end testSetMatrixStoresThePostedMatrix()

	/**
	 * A matrix that is not an array is stored as an empty matrix.
	 *
	 * @return void
	 */
	public function testSetMatrixReplacesANonArrayWithEmpty(): void {
		$this->request->method('getParam')->with('matrix')->willReturn('not a matrix');
		$this->actionAuth->expects($this->once())->method('setMatrix')->with([]);
		$this->actionAuth->method('getMatrix')->willReturn([]);

		$this->assertSame(['matrix' => [], 'notApplied' => []], $this->controller()->setMatrix()->getData());
	}//end testSetMatrixReplacesANonArrayWithEmpty()

	/**
	 * A matrix that cannot be encoded is refused with 400 and the encoder's message.
	 *
	 * @return void
	 */
	public function testSetMatrixRefusesAnUnencodableMatrix(): void {
		$this->request->method('getParam')->willReturn(['a' => ['b']]);
		$this->actionAuth->method('setMatrix')->willThrowException(new \JsonException('Malformed UTF-8'));
		$this->actionAuth->expects($this->never())->method('getMatrix');
		$this->objectRights->expects($this->never())->method('apply');

		$response = $this->controller()->setMatrix();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'Could not encode the action matrix: Malformed UTF-8'], $response->getData());
	}//end testSetMatrixRefusesAnUnencodableMatrix()

	/**
	 * The save writes the stored object rights onto the schemas.
	 *
	 * @return void
	 */
	public function testSetMatrixAppliesTheStoredObjectRights(): void {
		$stored = ['object.mapping.update' => ['admin', 'integratie-beheer'], 'job.run' => ['admin']];
		$this->request->method('getParam')->willReturn($stored);
		$this->actionAuth->method('getMatrix')->willReturn($stored);
		$this->objectRights->expects($this->once())->method('apply')->with($stored)->willReturn([]);

		$this->assertSame(['matrix' => $stored, 'notApplied' => []], $this->controller()->setMatrix()->getData());
	}//end testSetMatrixAppliesTheStoredObjectRights()

	/**
	 * A schema whose update was refused is named in the answer.
	 *
	 * @return void
	 */
	public function testSetMatrixNamesASchemaThatWasNotApplied(): void {
		$this->request->method('getParam')->willReturn([]);
		$this->actionAuth->method('getMatrix')->willReturn([]);
		$this->objectRights->method('apply')->willReturn(['mapping', 'job']);

		$response = $this->controller()->setMatrix();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['mapping', 'job'], $response->getData()['notApplied']);
		$this->assertSame(
			'The object rights of these schemas were not applied: mapping, job. They are applied again on the next upgrade.',
			$response->getData()['warning']
		);
	}//end testSetMatrixNamesASchemaThatWasNotApplied()

	/**
	 * A seed member that is missing or not a map yields no texts; non-text entries are dropped.
	 *
	 * @return void
	 */
	public function testSeedTextsSkipsMissingMembersAndNonTextEntries(): void {
		$method = new \ReflectionMethod(ActionMatrixController::class, 'seedTexts');

		$this->assertSame([], $method->invoke($this->controller(), ['labels' => 'not a map'], 'labels'));
		$this->assertSame([], $method->invoke($this->controller(), [], 'areas'));
		$this->assertSame(
			['a' => 'Label'],
			$method->invoke($this->controller(), ['labels' => ['a' => 'Label', 'b' => '', 'c' => 3, 0 => 'x']], 'labels')
		);
	}//end testSeedTextsSkipsMissingMembersAndNonTextEntries()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Without the seed file the matrix lists only what is stored, with no labels or areas.
	 *
	 * @return void
	 */
	public function testGetMatrixWithoutASeedFileListsOnlyTheStoredActions(): void {
		FunctionShadow::override(
			'file_exists',
			static fn (array $args, callable $real): bool => str_ends_with((string)$args[0], '/actions.seed.json') ? false : $real(...$args)
		);
		$this->actionAuth->method('getMatrix')->willReturn(['custom.action' => ['admin']]);
		$this->groupManager->method('search')->willReturn([]);

		$data = $this->controller()->getMatrix()->getData();

		$this->assertSame(['custom.action'], $data['actions']);
		$this->assertSame([], $data['labels']);
		$this->assertSame([], $data['areas']);
	}//end testGetMatrixWithoutASeedFileListsOnlyTheStoredActions()
	/**
	 * Both action-matrix routes are guarded by the framework attribute (admin
	 * setting) and are not opened to non-admins, so a non-admin is refused
	 * before the controller body runs.
	 *
	 * @spec openspec/specs/action-authorization/spec.md#scenario-a-non-admin-cannot-read-or-write-the-matrix
	 *
	 * @return void
	 */
	public function testANonAdminCannotReachEitherMatrixRoute(): void {
		$routes = require __DIR__.'/../../../appinfo/routes.php';
		$matrixRoutes = array_filter(
			$routes['routes'],
			static fn (array $route): bool => str_starts_with($route['name'], 'actionMatrix#')
		);
		$names = array_values(array_unique(array_column($matrixRoutes, 'name')));
		sort($names);
		$this->assertSame(['actionMatrix#getMatrix', 'actionMatrix#setMatrix'], $names);

		foreach ($names as $name) {
			$route  = ['name' => $name];
			$method = new \ReflectionMethod(ActionMatrixController::class, explode('#', $name)[1]);
			$guard  = $method->getAttributes(\OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting::class);
			$open   = $method->getAttributes(\OCP\AppFramework\Http\Attribute\NoAdminRequired::class);

			$this->assertCount(1, $guard, $route['name'].' must carry AuthorizedAdminSetting');
			$this->assertCount(0, $open, $route['name'].' must not be opened to non-admins');
		}

	}//end testANonAdminCannotReachEitherMatrixRoute()

}//end class
