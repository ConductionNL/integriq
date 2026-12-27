<?php

/**
 * Unit tests for CatalogController (connector-catalog-ui).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/connector-catalog/spec.md#requirement-catalog-detail-modal-offers-an-authorized-enable-or-instantiate-action-req-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\CatalogController;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\CatalogRegistryService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests the status + instantiate endpoints' auth gating, mechanism
 * dispatch and idempotency guards.
 */
class CatalogControllerTest extends TestCase {
	/**
	 * @var OrObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var IAppConfig|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $appConfig;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->appConfig = $this->createMock(IAppConfig::class);
	}//end setUp()

	/**
	 * Build the controller under test.
	 *
	 * @param bool $isAdmin Whether the session user passes the admin break-glass.
	 * @param bool $authenticated Whether a session user exists at all.
	 *
	 * @return CatalogController
	 */
	private function makeController(bool $isAdmin = true, bool $authenticated = true, string $matrix = '{}', array $groups = []): CatalogController {
		$user = null;
		if ($authenticated === true) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('tester');
		}

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$authConfig = $this->createMock(IAppConfig::class);
		$authConfig->method('getValueString')->willReturn($matrix);

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn($isAdmin);
		$groupManager->method('getUserGroupIds')->willReturn($groups);

		$actionAuth = new ActionAuthService($authConfig, $groupManager);

		$registryService = new CatalogRegistryService(
			new \OCA\OpenRegister\Service\Integration\IntegrationRegistry(new NullLogger()),
			$this->orObjectService,
			$this->appConfig,
			new NullLogger()
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new CatalogController(
			'integriq',
			$this->createMock(IRequest::class),
			$registryService,
			$this->orObjectService,
			$this->appConfig,
			$l10n,
			$userSession,
			$actionAuth
		);
	}//end makeController()

	/**
	 * status() reflects the LIVE flag value for a flag-gated item.
	 *
	 * @return void
	 */
	public function testStatusReflectsLiveFlagValue(): void {
		$item = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'adapter:pdok',
				'mechanism' => 'flag-gated',
				'flagKey' => 'pdok.feature_flag',
			],
			'item-uuid'
		);
		$this->orObjectService->method('find')->willReturn($item);
		$this->appConfig->method('getValueString')->willReturn('1');

		$response = $this->makeController()->status('item-uuid');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('available', $data['status']);
		$this->assertSame('flag-gated', $data['mechanism']);
		$this->assertSame('pdok.feature_flag', $data['flagKey']);
	}//end testStatusReflectsLiveFlagValue()

	/**
	 * status() returns 404 for an unknown catalog item.
	 *
	 * @return void
	 */
	public function testStatusUnknownItemReturns404(): void {
		$this->orObjectService->method('find')
			->willThrowException(new DoesNotExistException('nope'));

		$response = $this->makeController()->status('missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testStatusUnknownItemReturns404()

	/**
	 * REQ-002 scenario: a non-admin whose groups are not mapped to
	 * catalog.instantiate is rejected with 403 BEFORE any write.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-a-user-without-the-catalog-instantiate-action-permission-cannot-enable-or-instantiate
	 */
	public function testInstantiateDeniedForUnmappedNonAdmin(): void {
		$this->orObjectService->expects($this->never())->method('saveObject');
		$this->appConfig->expects($this->never())->method('setValueString');

		$response = $this->makeController(isAdmin: false)->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testInstantiateDeniedForUnmappedNonAdmin()

	/**
	 * An operator whose group the action matrix maps to catalog.instantiate
	 * passes integriq's check, but the Source is still written under their own
	 * rights: OpenRegister's admin-only `source` schema refuses it, and the
	 * refusal is answered, not a created Source.
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-instantiate-action-still-respects-the-source-schemas-data-layer-admin-only-lock
	 *
	 * @return void
	 */
	public function testAMappedNonAdminIsStillRefusedByTheSourceSchemasAdminLock(): void {
		$item = ObjectServiceMockBuilder::objectEntity(
			$this,
			['slug' => 'source-template:brp-haalcentraal', 'mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 'brp-haalcentraal'],
			'item-uuid'
		);
		$this->orObjectService->method('find')->willReturn($item);
		$this->orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$this->orObjectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(
				function ($object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true): never {
					$this->assertSame('source', $options->target->schema);
					$this->assertTrue($_rbac, 'the Source is written under the caller\'s rights, not as the engine');
					throw new \Exception('You are not allowed to create objects of schema source');
				}
			);

		$response = $this->makeController(
			isAdmin: false,
			matrix: '{"catalog.instantiate":["koppelbeheer"]}',
			groups: ['koppelbeheer']
		)->instantiate('item-uuid');

		$this->assertNotSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertStringContainsString('not allowed to create objects of schema source', $response->getData()['error']);
	}//end testAMappedNonAdminIsStillRefusedByTheSourceSchemasAdminLock()

	/**
	 * REQ-002 scenario: enabling a flag-gated item writes '1' to its flag.
	 *
	 * @return void
	 */
	public function testInstantiateFlagGatedFlipsFlag(): void {
		$item = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'adapter:pdok',
				'mechanism' => 'flag-gated',
				'flagKey' => 'pdok.feature_flag',
			],
			'item-uuid'
		);
		$this->orObjectService->method('find')->willReturn($item);
		$this->appConfig->method('getValueString')->willReturn('0');
		$this->appConfig->expects($this->once())
			->method('setValueString')
			->with('integriq', 'pdok.feature_flag', '1');

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('flag', $data['type']);
		$this->assertSame('enabled', $data['action']);
	}//end testInstantiateFlagGatedFlipsFlag()

	/**
	 * Idempotency guard: an already-enabled flag returns 409, no write.
	 *
	 * @return void
	 */
	public function testInstantiateFlagAlreadyEnabledReturns409(): void {
		$item = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'adapter:pdok',
				'mechanism' => 'flag-gated',
				'flagKey' => 'pdok.feature_flag',
			],
			'item-uuid'
		);
		$this->orObjectService->method('find')->willReturn($item);
		$this->appConfig->method('getValueString')->willReturn('1');
		$this->appConfig->expects($this->never())->method('setValueString');

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}//end testInstantiateFlagAlreadyEnabledReturns409()

	/**
	 * REQ-002 scenario: instantiating a mock-seeded item whose Source exists
	 * but is disabled enables it in place (no duplicate creation).
	 *
	 * @return void
	 */
	public function testInstantiateMockSeededEnablesExistingSource(): void {
		$item = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'source-template:xwiki',
				'mechanism' => 'mock-seeded',
				'sourceTemplateSlug' => 'xwiki',
			],
			'item-uuid'
		);
		$existingSource = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'xwiki',
				'isEnabled' => false,
			],
			'source-uuid'
		);
		$savedSource = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'xwiki',
				'isEnabled' => true,
			],
			'source-uuid'
		);

		// The Source is found by its own slug, which OpenRegister resolves as the id (#1187).
		$existingSource->setSlug('xwiki');
		$this->orObjectService->method('find')->willReturnCallback(
			static fn (string $id) => $id === 'xwiki' ? $existingSource : $item
		);
		$this->orObjectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(
				function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use ($savedSource) {
					$register = $options->target->register;
					$schema = $options->target->schema;
					$uuid = $options->uuid;
					$this->assertTrue($object['isEnabled']);
					$this->assertSame('source', $schema);
					$this->assertSame('source-uuid', $uuid);
					return $savedSource;
				}
			);

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('source', $data['type']);
		$this->assertSame('source-uuid', $data['id']);
		$this->assertFalse($data['created']);
	}//end testInstantiateMockSeededEnablesExistingSource()

	/**
	 * Instantiating a mock-seeded item with NO live Source creates one from
	 * the real register.d seed payload.
	 *
	 * @return void
	 */
	public function testInstantiateMockSeededCreatesFromSeedTemplate(): void {
		$item = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'source-template:brp-haalcentraal',
				'mechanism' => 'mock-seeded',
				'sourceTemplateSlug' => 'brp-haalcentraal',
			],
			'item-uuid'
		);
		$createdSource = ObjectServiceMockBuilder::objectEntity(
			$this,
			['slug' => 'brp-haalcentraal', 'isEnabled' => true],
			'new-source-uuid'
		);

		$this->orObjectService->method('find')->willReturn($item);
		$this->orObjectService->method('findAll')
			->willReturn(['results' => [], 'total' => 0]);
		$this->orObjectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(
				function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use ($createdSource) {
					$register = $options->target->register;
					$schema = $options->target->schema;
					$uuid = $options->uuid;
					// The payload is the REAL seed fragment body.
					$this->assertSame('brp-haalcentraal', $object['slug']);
					$this->assertSame('BRP HaalCentraal Personen', $object['name']);
					$this->assertTrue($object['isEnabled']);
					$this->assertSame('source', $schema);
					$this->assertNull($uuid);
					return $createdSource;
				}
			);

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['created']);
		$this->assertSame('new-source-uuid', $data['id']);
	}//end testInstantiateMockSeededCreatesFromSeedTemplate()

	/**
	 * OpenRegister answers the Source lookup by slug with an exception when no
	 * Source carries that slug yet: that counts as "no Source", so one is
	 * created from the seed template instead of the error surfacing.
	 *
	 * @return void
	 */
	public function testInstantiateCreatesFromSeedWhenTheSourceLookupThrows(): void {
		$item = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'source-template:brp-haalcentraal',
				'mechanism' => 'mock-seeded',
				'sourceTemplateSlug' => 'brp-haalcentraal',
			],
			'item-uuid'
		);
		$createdSource = ObjectServiceMockBuilder::objectEntity(
			$this,
			['slug' => 'brp-haalcentraal', 'isEnabled' => true],
			'new-source-uuid'
		);

		$lookups = [];
		$this->orObjectService->method('find')->willReturnCallback(
			static function (string $id) use ($item, &$lookups) {
				$lookups[] = $id;
				if ($id === 'brp-haalcentraal') {
					throw new DoesNotExistException('no source with this slug');
				}

				return $item;
			}
		);
		$this->orObjectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(
				function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use ($createdSource) {
					$this->assertSame('brp-haalcentraal', $object['slug']);
					$this->assertTrue($object['isEnabled']);
					$this->assertSame('source', $options->target->schema);
					$this->assertNull($options->uuid);
					return $createdSource;
				}
			);

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(['item-uuid', 'brp-haalcentraal'], $lookups);
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(
			['created' => true, 'type' => 'source', 'id' => 'new-source-uuid', 'action' => 'enabled'],
			$response->getData()
		);
	}//end testInstantiateCreatesFromSeedWhenTheSourceLookupThrows()

	/**
	 * instantiate() answers 404 for an unknown catalog item and writes nothing.
	 *
	 * @return void
	 */
	public function testInstantiateUnknownItemReturns404(): void {
		$this->orObjectService->method('find')->willThrowException(new DoesNotExistException('nope'));
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->makeController()->instantiate('missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'Not Found'], $response->getData());
	}//end testInstantiateUnknownItemReturns404()

	/**
	 * A flag-gated item without a flagKey is a 409 and no flag is written.
	 *
	 * @return void
	 */
	public function testInstantiateFlagGatedWithoutFlagKeyReturns409(): void {
		$item = ObjectServiceMockBuilder::objectEntity($this, ['mechanism' => 'flag-gated'], 'item-uuid');
		$this->orObjectService->method('find')->willReturn($item);
		$this->appConfig->expects($this->never())->method('setValueString');

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['error' => 'This catalog item has no flag to enable'], $response->getData());
	}//end testInstantiateFlagGatedWithoutFlagKeyReturns409()

	/**
	 * A flag stored as "TRUE" counts as already enabled.
	 *
	 * @return void
	 */
	public function testInstantiateFlagStoredAsTrueWordIsAlreadyEnabled(): void {
		$item = ObjectServiceMockBuilder::objectEntity($this, ['mechanism' => 'flag-gated', 'flagKey' => 'x.flag'], 'item-uuid');
		$this->orObjectService->method('find')->willReturn($item);
		$this->appConfig->method('getValueString')->willReturn('TRUE');
		$this->appConfig->expects($this->never())->method('setValueString');

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['error' => 'Already enabled'], $response->getData());
	}//end testInstantiateFlagStoredAsTrueWordIsAlreadyEnabled()

	/**
	 * A source-backed item without a sourceTemplateSlug is a 409 (the default mechanism applies).
	 *
	 * @return void
	 */
	public function testInstantiateItemWithoutTemplateSlugReturns409(): void {
		$item = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'x'], 'item-uuid');
		$this->orObjectService->method('find')->willReturn($item);
		$this->orObjectService->expects($this->never())->method('findAll');
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['error' => 'This catalog item has nothing to instantiate'], $response->getData());
	}//end testInstantiateItemWithoutTemplateSlugReturns409()

	/**
	 * An existing, already-enabled source, found by its own slug, is a 409.
	 *
	 * @return void
	 */
	public function testInstantiateAlreadyEnabledSourceReturns409(): void {
		$item = ObjectServiceMockBuilder::objectEntity($this, ['mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 'xwiki'], 'item-uuid');
		$enabled = ObjectServiceMockBuilder::objectEntity($this, ['isEnabled' => true], 'source-uuid');
		$enabled->setSlug('xwiki');
		$this->orObjectService->method('find')->willReturnCallback(
			static fn (string $id) => $id === 'xwiki' ? $enabled : $item
		);
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['error' => 'Already instantiated and enabled'], $response->getData());
	}//end testInstantiateAlreadyEnabledSourceReturns409()

	/**
	 * No live source and no seed template is a 404.
	 *
	 * @return void
	 */
	public function testInstantiateWithoutSeedTemplateReturns404(): void {
		$item = ObjectServiceMockBuilder::objectEntity($this, ['mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 'no-such-template-anywhere'], 'item-uuid');
		$this->orObjectService->method('find')->willReturn($item);
		$this->orObjectService->method('findAll')->willReturn(['results' => []]);
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'No seed template found for this catalog item'], $response->getData());
	}//end testInstantiateWithoutSeedTemplateReturns404()

	/**
	 * A failing write is answered with 500 and the reason.
	 *
	 * @return void
	 */
	public function testInstantiateWriteFailureReturns500(): void {
		$item = ObjectServiceMockBuilder::objectEntity($this, ['mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 'xwiki'], 'item-uuid');
		$existing = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'xwiki', 'isEnabled' => false], 'source-uuid');
		$this->orObjectService->method('find')->willReturn($item);
		$this->orObjectService->method('findAll')->willReturn(['results' => [$existing]]);
		$this->orObjectService->method('saveObject')->willThrowException(new DoesNotExistException('source vanished'));

		$response = $this->makeController()->instantiate('item-uuid');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'Failed to instantiate catalog item: source vanished'], $response->getData());
	}//end testInstantiateWriteFailureReturns500()

	/**
	 * Unauthenticated requests get 401 on both endpoints.
	 *
	 * @return void
	 */
	public function testUnauthenticatedReturns401(): void {
		$controller = $this->makeController(authenticated: false);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->status('x')->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->instantiate('x')->getStatus());
	}//end testUnauthenticatedReturns401()
}//end class
