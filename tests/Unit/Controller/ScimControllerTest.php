<?php

/**
 * Unit tests for ScimController — the credential gate that runs before any
 * account is read, and the deprovision that disables rather than deletes.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\ScimController;
use OCA\Integriq\Directory\ScimProvisioningService;
use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Exception\DirectorySyncRefusalException;
use OCA\Integriq\Service\Consumer\ConsumerPrivilegeGate;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the SCIM endpoint.
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
 */
class ScimControllerTest extends TestCase {

	/**
	 * @var IRequest|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $request;

	/**
	 * @var ScimProvisioningService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $provisioningService;

	/**
	 * @var OpenRegisterCredentialBridge|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $authorizationService;

	/**
	 * Build the collaborators every test shares.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->provisioningService = $this->createMock(ScimProvisioningService::class);
		$this->authorizationService = $this->createMock(OpenRegisterCredentialBridge::class);

		// The default is an authenticated call that resolves to a named consumer,
		// which is what every pre-existing test assumed implicitly. REQ-DS-007
		// makes the resolution explicit, so the double has to answer it.
		$consumer = $this->createMock(ObjectEntity::class);
		$consumer->method('getUuid')->willReturn('consumer-1');
		$this->authorizationService->method('getResolvedConsumer')->willReturn($consumer);

	}//end setUp()

	/**
	 * The controller under test.
	 *
	 * @param LoggerInterface|null $logger The logger, a silent double when null.
	 *
	 * @return ScimController The controller.
	 */
	private function controller(?LoggerInterface $logger=null): ScimController {
		return new ScimController(
			appName: 'integriq',
			request: $this->request,
			provisioningService: $this->provisioningService,
			authorizationService: $this->authorizationService,
			logger: ($logger ?? $this->createMock(LoggerInterface::class)),
			privilegeGate: $this->privilegeGate()
		);
	}//end controller()

	/**
	 * Whether the privilege gate admits the consumer in the current test.
	 *
	 * @var boolean
	 */
	private bool $consumerMayUseScim = true;

	/**
	 * A privilege gate that answers $consumerMayUseScim for the `scim` scope.
	 *
	 * @return ConsumerPrivilegeGate
	 */
	private function privilegeGate(): ConsumerPrivilegeGate {
		$gate = $this->createMock(ConsumerPrivilegeGate::class);
		$gate->method('mayUse')->willReturnCallback(
			fn (ObjectEntity $consumer, string $scope): bool => ($scope === ConsumerPrivilegeGate::SCOPE_SCIM && $this->consumerMayUseScim)
		);

		return $gate;
	}//end privilegeGate()

	/**
	 * A valid key of a consumer without the `scim` scope reads and writes nothing.
	 *
	 * @return void
	 */
	public function testAConsumerWithoutTheScimScopeIsForbidden(): void {
		$this->consumerMayUseScim = false;
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->provisioningService->expects($this->never())->method('listUsers');
		$this->provisioningService->expects($this->never())->method('upsertUser');

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->listUsers()->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->createUser()->getStatus());
	}//end testAConsumerWithoutTheScimScopeIsForbidden()

	/**
	 * A call with no credential is rejected before any account is read.
	 *
	 * The assertion that matters is the second one: the provisioning service is
	 * never touched, so "rejected" means rejected before the read, not after it.
	 *
	 * The rejection is logged, so an operator can see the attempt.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harden-scim-consumer-authorization/specs/directory-sync/spec.md#scenario-an-unauthenticated-scim-call-reads-nothing
	 * @spec openspec/specs/directory-sync/spec.md#scenario-an-unauthenticated-scim-call-reads-nothing
	 */
	public function testAnUnauthenticatedCallReadsNothing(): void {
		$this->request->method('getHeader')->willReturn('');
		$this->provisioningService->expects($this->never())->method('listUsers');
		$this->authorizationService->expects($this->never())->method('authorizeApiKey');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[Scim] rejected a call with no credential');

		$response = $this->controller(logger: $logger)->listUsers();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame('Unauthorized', $response->getData()['detail']);

	}//end testAnUnauthenticatedCallReadsNothing()

	/**
	 * A call with an invalid credential is rejected before any account is read,
	 * logged, and answered with the very body a missing credential gets.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-an-unresolvable-credential-is-refused-without-hinting-why
	 */
	public function testAnInvalidCredentialReadsNothing(): void {
		$this->request->method('getHeader')->willReturn('Bearer wrong-key');
		$this->authorizationService->method('authorizeApiKey')->willThrowException(
			new AuthenticationException(message: 'Invalid API key', details: [])
		);
		$this->provisioningService->expects($this->never())->method('listUsers');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[Scim] rejected a call with an invalid credential');

		$response = $this->controller(logger: $logger)->listUsers();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

		// The body must not hint why: it is byte-for-byte the missing-credential body.
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturn('');
		$missing = $this->controller()->listUsers();
		$this->assertSame($missing->getData(), $response->getData());
		$this->assertSame($missing->getStatus(), $response->getStatus());

	}//end testAnInvalidCredentialReadsNothing()

	/**
	 * Every SCIM route rejects an unauthenticated call before it reads.
	 *
	 * One test per route rather than one for the surface: a route that quietly
	 * lost its gate would otherwise be covered by a test that never called it.
	 *
	 * @return void
	 */
	public function testEverySCIMRouteRejectsAnUnauthenticatedCall(): void {
		$this->request->method('getHeader')->willReturn('');
		$this->request->method('getParams')->willReturn([]);
		$this->provisioningService->expects($this->never())->method('listUsers');
		$this->provisioningService->expects($this->never())->method('getUser');
		$this->provisioningService->expects($this->never())->method('upsertUser');
		$this->provisioningService->expects($this->never())->method('deactivateUser');
		$this->provisioningService->expects($this->never())->method('listGroups');
		$this->provisioningService->expects($this->never())->method('setGroupMembers');

		$controller = $this->controller();

		$responses = [
			'listUsers' => $controller->listUsers(),
			'getUser' => $controller->getUser(id: 'admin'),
			'createUser' => $controller->createUser(),
			'updateUser' => $controller->updateUser(id: 'admin'),
			'deleteUser' => $controller->deleteUser(id: 'admin'),
			'listGroups' => $controller->listGroups(),
			'updateGroup' => $controller->updateGroup(id: 'behandelaars'),
			'serviceProviderConfig' => $controller->serviceProviderConfig(),
			'resourceTypes' => $controller->resourceTypes(),
			'schemas' => $controller->schemas(),
		];

		foreach ($responses as $route => $response) {
			$this->assertSame(
				Http::STATUS_UNAUTHORIZED,
				$response->getStatus(),
				$route . ' must reject an unauthenticated call'
			);
			$this->assertArrayNotHasKey('Resources', $response->getData());
		}

	}//end testEverySCIMRouteRejectsAnUnauthenticatedCall()

	/**
	 * A blank `count` takes the default and a malformed one answers 400; neither becomes 0.
	 *
	 * `(int)$request->getParam('count', 100)` looked safe and was not: NC's
	 * `getParam()` defaults only when the key is ABSENT, so `?count=` yields `''`,
	 * and PHP maps `''`, `'abc'`, `'undefined'` and `'null'` all to `0`. Harmless
	 * until the page-size clamp moved above the exact-filter branch — after which
	 * a `0` short-circuited the lookup an identity system runs before deciding to
	 * create an account, so a client sending a blank `count` was told the account
	 * does not exist and would create a duplicate, silently (integriq#2104 review
	 * 5276350047).
	 *
	 * Both list routes are driven, so a revert of either one alone goes red.
	 *
	 * @param string $raw   The raw `count` the caller sent.
	 * @param string $route The list route, `listUsers` or `listGroups`.
	 *
	 * @return void
	 *
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-scim-client-pages-past-the-first-page-2116
	 */
	#[DataProvider('unreadableCountProvider')]
	public function testAnUnreadableCountTakesTheDefault(string $raw, string $route): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParams')->willReturn(['count' => $raw]);
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) use ($raw) {
				return ($key === 'count') ? $raw : $default;
			}
		);

		if (trim($raw) === '') {
			$this->provisioningService->expects($this->once())
				->method($route)
				->with($this->anything(), 100)
				->willReturn([]);
			$this->controller()->$route();
			return;
		}

		// #2116: a count that is there and is no number is refused, never
		// coerced to 0 and never silently replaced by the default.
		$this->provisioningService->expects($this->never())->method($route);
		$response = $this->controller()->$route();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('invalidValue', $response->getData()['scimType']);

	}//end testAnUnreadableCountTakesTheDefault()

	/**
	 * Values PHP would silently coerce to 0.
	 *
	 * Each value on both list routes.
	 *
	 * @return array<string, array{string, string}> The cases.
	 */
	public static function unreadableCountProvider(): array {
		$values = [
			'empty string' => '',
			'alphabetic' => 'abc',
			'javascript undefined' => 'undefined',
			'javascript null' => 'null',
		];
		$cases  = [];
		foreach (['listUsers', 'listGroups'] as $route) {
			foreach ($values as $name => $raw) {
				$cases[$route.' '.$name] = [$raw, $route];
			}
		}

		return $cases;

	}//end unreadableCountProvider()

	/**
	 * A numeric `count` is passed through untouched, including 0 and negatives.
	 *
	 * Those two are deliberate caller choices RFC 7644 §3.4.2.4 defines — a
	 * negative SHALL be read as 0, and 0 returns no resources — so the controller
	 * must not second-guess them. The clamp belongs in the service.
	 *
	 * Both list routes are driven, so a revert of either one alone goes red.
	 *
	 * @param string  $raw      The raw `count` the caller sent.
	 * @param integer $expected What the service must receive.
	 * @param string  $route    The list route, `listUsers` or `listGroups`.
	 *
	 * @return void
	 *
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-scim-client-pages-past-the-first-page-2116
	 */
	#[DataProvider('numericCountProvider')]
	public function testANumericCountIsPassedThrough(string $raw, int $expected, string $route): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParams')->willReturn(['count' => $raw]);
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) use ($raw) {
				return ($key === 'count') ? $raw : $default;
			}
		);

		$this->provisioningService->expects($this->once())
			->method($route)
			->with($this->anything(), $expected)
			->willReturn([]);

		$this->controller()->$route();

	}//end testANumericCountIsPassedThrough()

	/**
	 * Numeric values the controller must not alter.
	 *
	 * Each value on both list routes.
	 *
	 * @return array<string, array{string, int, string}> The cases.
	 */
	public static function numericCountProvider(): array {
		$values = [
			'zero is a deliberate probe' => ['0', 0],
			'negative is read as 0 by the service' => ['-1', -1],
			'an ordinary page size' => ['25', 25],
		];
		$cases  = [];
		foreach (['listUsers', 'listGroups'] as $route) {
			foreach ($values as $name => [$raw, $expected]) {
				$cases[$route.' '.$name] = [$raw, $expected, $route];
			}
		}

		return $cases;

	}//end numericCountProvider()

	/**
	 * A valid credential reads the users and answers a SCIM ListResponse.
	 *
	 * @return void
	 */
	public function testAValidCredentialListsUsers(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParam')->willReturn('');
		$this->provisioningService->method('listUsers')->willReturn(
			[['id' => 'anja', 'userName' => 'anja', 'active' => true]]
		);

		$response = $this->controller()->listUsers();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['totalResults']);
		$this->assertSame('anja', $response->getData()['Resources'][0]['userName']);

	}//end testAValidCredentialListsUsers()

	/**
	 * #2116: `startIndex` reaches the service as an offset, and `totalResults`
	 * is every match, so a client can page past the first page and `count=0`
	 * answers how many match.
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-scim-client-pages-past-the-first-page-2116
	 *
	 * @return void
	 */
	public function testAListPagesWithStartIndexAndCountsEveryMatch(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$params = ['startIndex' => '201', 'count' => '200'];
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) use (&$params) {
				return ($params[$key] ?? $default);
			}
		);
		$limits = [];
		$this->provisioningService->expects($this->exactly(3))->method('listGroups')
			->willReturnCallback(
				static function (string $filter, int $limit, int $offset) use (&$limits): array {
					$limits[] = $limit;
					return ($limit === 0 ? [] : [['id' => 'g-'.$offset]]);
				}
			);
		$this->provisioningService->method('countGroups')->willReturn(242);

		$page = $this->controller()->listGroups()->getData();
		$this->assertSame(242, $page['totalResults']);
		$this->assertSame(201, $page['startIndex']);
		$this->assertSame(1, $page['itemsPerPage']);
		$this->assertSame('g-200', $page['Resources'][0]['id']);

		$params = ['startIndex' => 'abc', 'count' => '0'];
		$probe = $this->controller()->listGroups()->getData();
		$this->assertSame(242, $probe['totalResults']);
		$this->assertSame(1, $probe['startIndex']);
		$this->assertSame([], $probe['Resources']);

		$params = ['startIndex' => '0', 'count' => ''];
		$this->assertSame(1, $this->controller()->listGroups()->getData()['startIndex']);
		$this->assertSame([200, 0, 100], $limits, 'a blank count takes the default page size');

		$params = ['count' => 'many'];
		$refused = $this->controller()->listGroups();
		$this->assertSame(400, $refused->getStatus());
		$this->assertSame('invalidValue', $refused->getData()['scimType']);

	}//end testAListPagesWithStartIndexAndCountsEveryMatch()

	/**
	 * #2116: `attributes` keeps the named attributes, `excludedAttributes`
	 * drops them; `id` and `schemas` always stay.
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-scim-client-leaves-out-an-expensive-attribute-2116
	 *
	 * @return void
	 */
	public function testAttributesAndExcludedAttributesSelectWhatIsReturned(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$params = ['excludedAttributes' => 'members'];
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) use (&$params) {
				return ($params[$key] ?? $default);
			}
		);
		$group = ['schemas' => ['urn:ietf:params:scim:schemas:core:2.0:Group'], 'id' => 'zaken', 'displayName' => 'Zaken', 'members' => [['value' => 'anja']]];
		$this->provisioningService->method('listGroups')->willReturn([$group]);
		$this->provisioningService->method('countGroups')->willReturn(1);

		$this->assertSame(
			['schemas' => $group['schemas'], 'id' => 'zaken', 'displayName' => 'Zaken'],
			$this->controller()->listGroups()->getData()['Resources'][0]
		);

		$params = ['attributes' => 'urn:ietf:params:scim:schemas:core:2.0:Group:DisplayName', 'excludedAttributes' => 'displayName'];
		$this->assertSame(
			['schemas' => $group['schemas'], 'id' => 'zaken', 'displayName' => 'Zaken'],
			$this->controller()->listGroups()->getData()['Resources'][0]
		);

		$params = ['attributes' => 'members.value'];
		$this->assertSame(
			['schemas' => $group['schemas'], 'id' => 'zaken', 'members' => [['value' => 'anja']]],
			$this->controller()->listGroups()->getData()['Resources'][0]
		);

		$params = ['attributes' => ' '];
		$this->assertSame($group, $this->controller()->listGroups()->getData()['Resources'][0]);

	}//end testAttributesAndExcludedAttributesSelectWhatIsReturned()

	/**
	 * #2116: the discovery endpoints answer an authorized consumer and say
	 * what the server supports.
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-scim-client-discovers-what-the-server-supports-2116
	 *
	 * @return void
	 */
	public function testTheDiscoveryEndpointsDescribeTheServer(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParam')->willReturn(null);
		$controller = $this->controller();

		$config = $controller->serviceProviderConfig()->getData();
		$this->assertTrue($config['patch']['supported']);
		$this->assertTrue($config['filter']['supported']);
		foreach (['bulk', 'sort', 'etag', 'changePassword'] as $unsupported) {
			$this->assertFalse($config[$unsupported]['supported'], $unsupported);
		}

		$this->assertSame(200, $config['filter']['maxResults']);

		$types = $controller->resourceTypes()->getData();
		$this->assertSame(['/Users', '/Groups'], array_column($types['Resources'], 'endpoint'));

		$schemas = $controller->schemas()->getData();
		$this->assertSame(2, $schemas['totalResults']);
		$this->assertContains('members', array_column($schemas['Resources'][1]['attributes'], 'name'));
		$this->assertNotEmpty($schemas['Resources'][0]['attributes']);

	}//end testTheDiscoveryEndpointsDescribeTheServer()

	/**
	 * #2116: without a credential every discovery endpoint answers 401.
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-scim-client-discovers-what-the-server-supports-2116
	 *
	 * @return void
	 */
	public function testTheDiscoveryEndpointsNeedACredential(): void {
		$this->request->method('getHeader')->willReturn('');
		$controller = $this->controller();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->serviceProviderConfig()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->resourceTypes()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->schemas()->getStatus());

	}//end testTheDiscoveryEndpointsNeedACredential()

	/**
	 * A deprovision disables the account and never deletes it.
	 *
	 * @return void
	 */
	public function testADeprovisionDisablesAndDoesNotDelete(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->provisioningService->expects($this->once())
			->method('deactivateUser')
			->with('dana')
			->willReturn(['dossiq' => 4]);

		$response = $this->controller()->deleteUser(id: 'dana');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertFalse($response->getData()['active']);
		$this->assertSame(['dossiq' => 4], $response->getData()['openWork']);

	}//end testADeprovisionDisablesAndDoesNotDelete()

	/**
	 * A SCIM patch setting `active` false reaches the provisioning service as a
	 * deactivation on the named account.
	 *
	 * @return void
	 */
	public function testAPatchDeactivationFlattensOntoTheAccount(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParams')->willReturn(
			[
				'schemas' => ['urn:ietf:params:scim:api:messages:2.0:PatchOp'],
				'Operations' => [['op' => 'replace', 'value' => ['active' => false]]],
			]
		);

		$captured = null;
		$this->provisioningService->method('upsertUser')->willReturnCallback(
			static function (array $resource) use (&$captured): array {
				$captured = $resource;

				return ['id' => 'dana', 'active' => false];
			}
		);

		$this->controller()->updateUser(id: 'dana');

		$this->assertSame('dana', $captured['userName']);
		$this->assertFalse($captured['active']);

	}//end testAPatchDeactivationFlattensOntoTheAccount()
	/**
	 * A credential that authenticates but names no consumer is refused, because
	 * a SCIM write nobody can be held to is a write nobody can investigate.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-a-scim-call-is-answered-as-a-named-consumer-req-ds-007
	 */
	public function testACallThatNamesNoConsumerIsRefused(): void {
		$unattributable = $this->createMock(OpenRegisterCredentialBridge::class);
		$unattributable->method('getResolvedConsumer')->willReturn(null);
		$this->authorizationService = $unattributable;

		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->provisioningService->expects($this->never())->method('listUsers');

		$response = $this->controller()->listUsers();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testACallThatNamesNoConsumerIsRefused()

	/**
	 * An accepted call is made as the consumer its credential resolved to: the
	 * route hands that consumer to the service that writes, which logs it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-a-scim-call-is-answered-as-a-named-consumer-req-ds-007
	 */
	public function testAnAcceptedCallNamesItsConsumerToTheService(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParams')->willReturn(['userName' => 'jan']);
		$this->provisioningService->expects($this->once())
			->method('upsertUser')
			->with(['userName' => 'jan'], 'consumer-1')
			->willReturn(['userName' => 'jan']);

		$response = $this->controller()->createUser();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());

	}//end testAnAcceptedCallNamesItsConsumerToTheService()

	/**
	 * The log line of a refused user write names the consumer that made the call,
	 * and the response body does not.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-a-scim-call-is-answered-as-a-named-consumer-req-ds-007
	 */
	public function testARefusedUserWriteLogNamesTheConsumerButTheBodyDoesNot(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParams')->willReturn([]);
		$this->provisioningService->method('upsertUser')->willThrowException(
			new DirectorySyncRefusalException(message: 'the account is privileged', context: ['detail' => 'This account cannot be managed over SCIM.'])
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('for consumer consumer-1'));

		$response = $this->controller($logger)->createUser();

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertStringNotContainsString('consumer-1', (string)json_encode($response->getData()));

	}//end testARefusedUserWriteLogNamesTheConsumerButTheBodyDoesNot()

	/**
	 * A refused group write answers 403, distinct from the 404 that means the
	 * group does not exist.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-must-not-write-the-administrator-group-req-ds-008
	 */
	public function testARefusedGroupWriteAnswersForbidden(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParam')->willReturn([]);
		$this->provisioningService->method('setGroupMembers')->willThrowException(
			new DirectorySyncRefusalException(
				message: 'the group is privileged and is never writable over SCIM',
				context: [
					'group' => 'admin',
					'consumer' => 'consumer-1',
					'detail' => 'This group cannot be managed over SCIM.',
				]
			)
		);

		$response = $this->controller()->updateGroup(id: 'admin');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		// The body must not disclose why the group is special.
		$this->assertSame('This group cannot be managed over SCIM.', $response->getData()['detail']);
		$this->assertStringNotContainsString('privileged', (string)json_encode($response->getData()));

	}//end testARefusedGroupWriteAnswersForbidden()

	/**
	 * A valid credential does not by itself permit a membership write: the
	 * refused write answers 403, and its log line is a refusal, never one of
	 * the authentication-failure lines.
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-valid-credential-is-not-by-itself-permission-to-write-a-group
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-valid-credential-is-not-by-itself-permission-to-write-a-group
	 */
	public function testAValidCredentialIsNotByItselfPermissionToWriteAGroup(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParam')->willReturn([]);
		$this->authorizationService->expects($this->once())->method('authorizeApiKey');
		$this->provisioningService->method('setGroupMembers')->willThrowException(
			new DirectorySyncRefusalException(
				message: 'the group is privileged and is never writable over SCIM',
				context: ['group' => 'admin', 'consumer' => 'consumer-1', 'detail' => 'This group cannot be managed over SCIM.']
			)
		);

		$lines  = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string|\Stringable $message) use (&$lines): void {
				$lines[] = (string)$message;
			}
		);

		$response = $this->controller(logger: $logger)->updateGroup(id: 'admin');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertCount(1, $lines);
		$this->assertStringContainsString('refused a group write for consumer consumer-1', $lines[0]);
		$this->assertStringNotContainsString('credential', $lines[0]);

	}//end testAValidCredentialIsNotByItselfPermissionToWriteAGroup()

	/**
	 * A known user is answered as its SCIM resource.
	 *
	 * @return void
	 */
	public function testGetUserAnswersTheResource(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->provisioningService->expects($this->once())->method('getUser')->with('anja')
			->willReturn(['id' => 'anja', 'userName' => 'anja', 'active' => true]);

		$response = $this->controller()->getUser(id: 'anja');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['id' => 'anja', 'userName' => 'anja', 'active' => true], $response->getData());

	}//end testGetUserAnswersTheResource()

	/**
	 * An unknown user is a SCIM 404 error body.
	 *
	 * @return void
	 */
	public function testGetUserOfAnUnknownAccountIs404(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->provisioningService->method('getUser')->willReturn(null);

		$response = $this->controller()->getUser(id: 'ghost');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(
			['schemas' => ['urn:ietf:params:scim:api:messages:2.0:Error'], 'status' => '404', 'detail' => 'Resource not found'],
			$response->getData()
		);

	}//end testGetUserOfAnUnknownAccountIs404()

	/**
	 * A group membership write answers the group as re-read, attributed to the consumer.
	 *
	 * @return void
	 */
	public function testUpdateGroupAnswersTheRereadGroup(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ($key === 'members' ? [['value' => 'anja']] : $default)
		);
		$this->provisioningService->expects($this->once())->method('setGroupMembers')
			->with('sales', [['value' => 'anja']], 'consumer-1')
			->willReturn(true);
		$this->provisioningService->expects($this->once())->method('listGroups')->with('sales')
			->willReturn([['id' => 'sales', 'members' => [['value' => 'anja']]]]);

		$response = $this->controller()->updateGroup(id: 'sales');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['id' => 'sales', 'members' => [['value' => 'anja']]], $response->getData());

	}//end testUpdateGroupAnswersTheRereadGroup()

	/**
	 * A membership write to a group that does not exist is 404 and re-reads nothing.
	 *
	 * @return void
	 */
	public function testUpdateGroupOfAnUnknownGroupIs404(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParam')->willReturn([]);
		$this->provisioningService->method('setGroupMembers')->willReturn(false);
		$this->provisioningService->expects($this->never())->method('listGroups');

		$response = $this->controller()->updateGroup(id: 'ghost');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('Resource not found', $response->getData()['detail']);

	}//end testUpdateGroupOfAnUnknownGroupIs404()

	/**
	 * A SCIM `eq` filter is narrowed to its value; any other filter shape filters nothing.
	 *
	 * @return void
	 */
	public function testAnEqFilterIsPassedAsItsValue(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$filters = ['userName eq "anja"', 'userName co "an"'];
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) use (&$filters) {
				return ($key === 'filter' ? array_shift($filters) : $default);
			}
		);
		$seen = [];
		$this->provisioningService->method('listUsers')->willReturnCallback(
			static function (string $filterUserName) use (&$seen): array {
				$seen[] = $filterUserName;
				return [];
			}
		);

		$this->controller()->listUsers();
		$this->controller()->listUsers();

		$this->assertSame(['anja', ''], $seen);

	}//end testAnEqFilterIsPassedAsItsValue()

	/**
	 * A group list with a displayName filter is narrowed the same way.
	 *
	 * @return void
	 */
	public function testListGroupsFiltersOnDisplayName(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ($key === 'filter' ? 'DISPLAYNAME EQ "sales"' : $default)
		);
		$this->provisioningService->expects($this->once())->method('listGroups')->with('sales', 100)->willReturn([['id' => 'sales']]);

		$response = $this->controller()->listGroups();

		$this->assertSame(1, $response->getData()['totalResults']);
		$this->assertSame([['id' => 'sales']], $response->getData()['Resources']);

	}//end testListGroupsFiltersOnDisplayName()

	/**
	 * Path operations set their attribute; malformed operations are skipped.
	 *
	 * @return void
	 */
	public function testAPatchWithPathsSetsEachAttribute(): void {
		$this->request->method('getHeader')->willReturn('Bearer right-key');
		$this->request->method('getParams')->willReturn(
			[
				'Operations' => [
					'not an operation',
					['op' => 'replace', 'path' => 'displayName', 'value' => 'Anja B.'],
					['op' => 'replace', 'value' => 'no path, no array'],
				],
			]
		);
		$captured = null;
		$this->provisioningService->method('upsertUser')->willReturnCallback(
			static function (array $resource) use (&$captured): array {
				$captured = $resource;
				return ['id' => 'anja'];
			}
		);

		$response = $this->controller()->updateUser(id: 'anja');

		$this->assertSame(['displayName' => 'Anja B.', 'userName' => 'anja'], $captured);
		$this->assertSame(['id' => 'anja'], $response->getData());

	}//end testAPatchWithPathsSetsEachAttribute()
}//end class
