<?php

/**
 * Unit tests for LtiAgsService.
 *
 * Covers REQ-LTI-007 (service-token issuance, deployment-scoped tokens,
 * cross-deployment 403, score-received CloudEvent published — never a
 * direct gradeSink write) and REQ-LTI-008 (Tool-role outbound score
 * publish/result read reusing fetchOAuthTokens() unmodified, token-endpoint
 * failure never silently dropped).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Lti
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-13-lti-13-platform/specs/lti-platform/spec.md#requirement-ags-service-token-issuance-and-inbound-scoreline-item-endpoints-platform-role-fanned-out-as-a-cloudevent-req-lti-007
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Lti;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use OCA\Integriq\Exception\LtiValidationException;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Tests\Helpers\OpenRegisterCredentials;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\Lti\LtiAgsService;
use OCA\Integriq\Service\Lti\LtiJwksResolverService;
use OCA\Integriq\Service\Lti\LtiKeyService;
use OCA\Integriq\Service\Lti\LtiLaunchService;
use OCA\Integriq\Service\Lti\LtiRegistrationResolverService;
use OCA\Integriq\Tests\Helpers\ArrayCache;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\ICacheFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for AGS service-token issuance, inbound score handling, and Tool-role outbound calls.
 */
class LtiAgsServiceTest extends TestCase {

	private const TOOL_UUID = 'tool-uuid-1';
	private const TOOL_CLIENT_ID = 'tool-client-1';
	private const DEPLOYMENT_A = 'dep-a';
	private const DEPLOYMENT_B = 'dep-b';

	/**
	 * The golden token and score outcomes, taken before the route methods were split.
	 *
	 * @var string
	 */
	private const GOLDEN_ACCESS = '{"outcomes":{"named deployment":{"type":"Bearer","expires":3600,"scope":"https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score","tokenLength":64,"grant":{"deploymentUuid":"dep-a","toolUuid":"tool-uuid-1","scopes":["https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score"]}},"only deployment":{"type":"Bearer","expires":3600,"scope":"https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/lineitem.readonly https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score","tokenLength":64,"grant":{"deploymentUuid":"dep-a","toolUuid":"tool-uuid-1","scopes":["https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/lineitem.readonly","https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score"]}},"empty deployment":{"type":"Bearer","expires":3600,"scope":"https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score","tokenLength":64,"grant":{"deploymentUuid":"dep-a","toolUuid":"tool-uuid-1","scopes":["https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score"]}},"spaced scopes":{"type":"Bearer","expires":3600,"scope":"https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/lineitem.readonly","tokenLength":64,"grant":{"deploymentUuid":"dep-a","toolUuid":"tool-uuid-1","scopes":["https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score","https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/lineitem.readonly"]}},"iss differs from sub":{"refused":"client_assertion iss\\/sub mismatch","status":400,"details":[]},"no iss":{"refused":"id_token missing iss claim","status":400,"details":[]},"expired":{"refused":"The token has expired","status":401,"details":{"iat":"a time","exp":"a time","time checked":"a time"}},"unknown deployment":{"refused":"Unknown lti_deployment","status":400,"details":[]},"deployment of another tool":{"refused":"Deployment is not registered under the asserting tool","status":403,"details":[]},"no scope":{"refused":"No scope requested","status":400,"details":[]},"scope not allowed":{"refused":"Requested scope not permitted","status":400,"details":{"scope":"https:\\/\\/example.test\\/scope\\/admin"}},"one scope not allowed":{"refused":"Requested scope not permitted","status":400,"details":{"scope":"https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score https:\\/\\/example.test\\/scope\\/admin"}},"score scored":{"messagesCreated":2},"score read-only token":{"refused":"Access token lacks the required scope","status":403,"details":{"requiredScope":"https:\\/\\/purl.imsglobal.org\\/spec\\/lti-ags\\/scope\\/score"}},"score other deployment":{"refused":"Access token is not scoped to this deployment","status":403,"details":[]},"score unknown token":{"refused":"Invalid or expired access token","status":401,"details":[]}},"events":[["nl.conduction.lti.ags.score.received","lti_deployment\\/dep-a","line-1",{"deploymentUuid":"dep-a","deploymentId":"deploy-a","lineItemId":"line-1","gradeSink":{"targetType":"register\\/schema","targetId":"20\\/111"},"score":{"userId":"u-1","scoreGiven":7}},null]]}';

	private JWK $toolKey;

	protected function setUp(): void {
		parent::setUp();
		$this->toolKey = (new JWKFactory())->rsa(2048, ['kid' => 'tool-kid-1', 'alg' => 'RS256', 'use' => 'sig']);

	}//end setUp()

	/**
	 * Build a real AuthorizationService (iat/exp/nbf reuse).
	 *
	 * @return OpenRegisterCredentialBridge
	 */
	private function makeAuthorizationService(): OpenRegisterCredentialBridge {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn(new ArrayCache());

		return OpenRegisterCredentials::bridge(
			$this->createMock(IUserManager::class),
			$this->createMock(IUserSession::class),
			$this->createMock(\OCA\OpenRegister\Service\ObjectService::class),
			$this->createMock(IGroupManager::class),
			$cacheFactory,
			$this->createMock(IRequest::class)
		);

	}//end makeAuthorizationService()

	/**
	 * Build the fixture set: one lti_tool + two lti_deployments (A owned by the tool, B owned by a different tool).
	 *
	 * @return array{resolver: LtiRegistrationResolverService, deploymentA: ObjectEntity, deploymentB: ObjectEntity, tool: ObjectEntity}
	 */
	private function makeFixtures(): array {
		$tool = new ObjectEntity();
		$tool->setUuid(self::TOOL_UUID);
		$tool->setObject(['clientId' => self::TOOL_CLIENT_ID, 'jwksUri' => 'https://tool.example/jwks.json']);

		$deploymentA = new ObjectEntity();
		$deploymentA->setUuid(self::DEPLOYMENT_A);
		$deploymentA->setObject(['deploymentId' => 'deploy-a', 'ltiToolId' => self::TOOL_UUID, 'gradeSink' => ['targetType' => 'register/schema', 'targetId' => '20/111']]);

		$deploymentB = new ObjectEntity();
		$deploymentB->setUuid(self::DEPLOYMENT_B);
		$deploymentB->setObject(['deploymentId' => 'deploy-b', 'ltiToolId' => 'some-other-tool-uuid']);

		$resolver = $this->createMock(LtiRegistrationResolverService::class);
		$resolver->method('findToolByClientId')->willReturnCallback(
			fn ($clientId) => ($clientId === self::TOOL_CLIENT_ID) ? $tool : null
		);
		$resolver->method('findDeploymentByUuid')->willReturnCallback(
			function ($uuid) use ($deploymentA, $deploymentB) {
				return match ($uuid) {
					self::DEPLOYMENT_A => $deploymentA,
					self::DEPLOYMENT_B => $deploymentB,
					default => null,
				};
			}
		);
		$resolver->method('findDeploymentsForTool')->willReturnCallback(
			fn ($toolUuid) => ($toolUuid === self::TOOL_UUID) ? [$deploymentA] : []
		);
		$resolver->method('findRegistrationByUuid')->willReturnCallback(
			fn ($type, $uuid) => ($type === 'lti_platform') ? null : null
		);

		return ['resolver' => $resolver, 'deploymentA' => $deploymentA, 'deploymentB' => $deploymentB, 'tool' => $tool];
	}//end makeFixtures()

	/**
	 * Build the LtiLaunchService dependency (real, so the assertion
	 * verification path is genuinely exercised) resolving the tool's JWKS to
	 * this test's own key.
	 *
	 * @param LtiRegistrationResolverService $resolver Resolver double.
	 *
	 * @return LtiLaunchService
	 */
	private function makeLaunchService($resolver): LtiLaunchService {
		$jwksResolver = $this->createMock(LtiJwksResolverService::class);
		$jwksResolver->method('resolveKey')->willReturn($this->toolKey->toPublic());

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturnCallback(fn () => new ArrayCache());

		$keyService = new LtiKeyService($this->createMock(\OCA\OpenRegister\Service\ObjectService::class), new NullLogger(), new \OCA\Integriq\Tests\Unit\Service\Lti\Support\AesTestCrypto());

		return new LtiLaunchService($resolver, $this->makeAuthorizationService(), $jwksResolver, $keyService, $cacheFactory, new NullLogger());
	}//end makeLaunchService()

	/**
	 * Sign a client_assertion as the tool.
	 *
	 * @param array $overrides Claim overrides.
	 *
	 * @return string
	 */
	private function signClientAssertion(array $overrides = []): string {
		$now = time();
		$claims = array_merge(
			[
				'iss' => self::TOOL_CLIENT_ID,
				'sub' => self::TOOL_CLIENT_ID,
				'aud' => 'https://our-instance.example/api/lti/token',
				'iat' => $now,
				'exp' => ($now + 300),
				'jti' => bin2hex(random_bytes(8)),
			],
			$overrides
		);

		$algorithmManager = new AlgorithmManager([new RS256()]);
		$jwsBuilder = new JWSBuilder($algorithmManager);
		$serializer = new CompactSerializer();
		$jws = $jwsBuilder
			->withPayload(json_encode($claims))
			->addSignature($this->toolKey, ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'tool-kid-1'])
			->build();

		return $serializer->serialize($jws, 0);
	}//end signClientAssertion()

	/**
	 * Build the LtiAgsService under test.
	 *
	 * @param array $fixtures From makeFixtures().
	 * @param AuthenticationService|null $authenticationService Override (defaults to a never-called mock).
	 * @param CallService|null $callService Override.
	 * @param EventService|null $eventService Override.
	 *
	 * @return LtiAgsService
	 */
	private function makeService(array $fixtures, $authenticationService = null, $callService = null, $eventService = null): LtiAgsService {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturnCallback(fn () => new ArrayCache());

		return new LtiAgsService(
			$fixtures['resolver'],
			$this->makeLaunchService($fixtures['resolver']),
			new LtiKeyService($this->createMock(\OCA\OpenRegister\Service\ObjectService::class), new NullLogger(), new \OCA\Integriq\Tests\Unit\Service\Lti\Support\AesTestCrypto()),
			($authenticationService ?? $this->createMock(AuthenticationService::class)),
			($callService ?? $this->createMock(CallService::class)),
			($eventService ?? $this->createMock(EventService::class)),
			$cacheFactory,
			new NullLogger()
		);

	}//end makeService()

	// =========================================================================
	// REQ-LTI-007 — token issuance
	// =========================================================================

	/**
	 * A valid client assertion is exchanged for a deployment-scoped access token.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/lti-platform/spec.md#scenario-a-valid-client-assertion-is-exchanged-for-a-deployment-scoped-access-token
	 */
	public function testValidAssertionIssuesDeploymentScopedToken(): void {
		$fixtures = $this->makeFixtures();
		$service = $this->makeService($fixtures);

		$token = $service->issueAccessToken(
			$this->signClientAssertion(),
			'https://purl.imsglobal.org/spec/lti-ags/scope/score',
			self::DEPLOYMENT_A
		);

		$this->assertSame('Bearer', $token['token_type']);
		$this->assertNotEmpty($token['access_token']);
		$this->assertSame('https://purl.imsglobal.org/spec/lti-ags/scope/score', $token['scope']);

		$resolved = $service->resolveAccessToken($token['access_token']);
		$this->assertSame(self::DEPLOYMENT_A, $resolved['deploymentUuid']);

	}//end testValidAssertionIssuesDeploymentScopedToken()

	/**
	 * A conformant token request names no deployment: the token is scoped to
	 * the asserting tool's only deployment, so a score posts to its line item,
	 * and another deployment stays refused (design.md D8).
	 *
	 * @return void
	 */
	public function testConformantTokenRequestIsScopedToTheToolsOnlyDeployment(): void {
		$fixtures = $this->makeFixtures();
		$eventService = $this->createMock(EventService::class);
		$eventService->expects($this->once())->method('emitCloudEvent')->willReturn([]);
		$service = $this->makeService($fixtures, null, null, $eventService);

		$token = $service->issueAccessToken(
			$this->signClientAssertion(),
			LtiAgsService::SCOPE_LINEITEM_READONLY . ' ' . LtiAgsService::SCOPE_SCORE
		);

		$this->assertSame(LtiAgsService::SCOPE_LINEITEM_READONLY . ' ' . LtiAgsService::SCOPE_SCORE, $token['scope']);
		$this->assertSame(self::DEPLOYMENT_A, $service->resolveAccessToken($token['access_token'])['deploymentUuid']);

		$service->receiveScore($token['access_token'], self::DEPLOYMENT_A, 'placement-7', ['userId' => 'learner-1', 'scoreGiven' => 8]);

		try {
			$service->assertScopedToDeployment($token['access_token'], self::DEPLOYMENT_B, LtiAgsService::SCOPE_SCORE);
			$this->fail('a token for one deployment must not reach another');
		} catch (LtiValidationException $exception) {
			$this->assertSame(403, $exception->getHttpStatus());
		}

	}//end testConformantTokenRequestIsScopedToTheToolsOnlyDeployment()

	/**
	 * A tool with several deployments that names none gets a 400 naming the
	 * ambiguity, never a token spanning its deployments (REQ-LTI-007).
	 *
	 * @return void
	 */
	public function testAToolWithSeveralDeploymentsMustNameOne(): void {
		$fixtures = $this->makeFixtures();
		$second = new ObjectEntity();
		$second->setUuid('dep-a2');
		$second->setObject(['deploymentId' => 'deploy-a2', 'ltiToolId' => self::TOOL_UUID]);

		$resolver = $this->createMock(LtiRegistrationResolverService::class);
		$resolver->method('findToolByClientId')->willReturn($fixtures['tool']);
		$resolver->method('findDeploymentsForTool')->willReturn([$fixtures['deploymentA'], $second]);
		$fixtures['resolver'] = $resolver;
		$service = $this->makeService($fixtures);

		try {
			$service->issueAccessToken($this->signClientAssertion(), LtiAgsService::SCOPE_SCORE);
			$this->fail('an unnamed deployment on a tool with two must be refused');
		} catch (LtiValidationException $exception) {
			$this->assertSame(400, $exception->getHttpStatus());
			$this->assertStringContainsString('deployment_id', $exception->getMessage());
		}

	}//end testAToolWithSeveralDeploymentsMustNameOne()

	/**
	 * An assertion whose iss/sub mismatch is rejected.
	 *
	 * @return void
	 */
	public function testMismatchedIssSubRejected(): void {
		$fixtures = $this->makeFixtures();
		$service = $this->makeService($fixtures);

		$this->expectException(LtiValidationException::class);
		$service->issueAccessToken(
			$this->signClientAssertion(['sub' => 'someone-else']),
			'https://purl.imsglobal.org/spec/lti-ags/scope/score',
			self::DEPLOYMENT_A
		);

	}//end testMismatchedIssSubRejected()

	/**
	 * A deployment not owned by the asserting tool is rejected 403.
	 *
	 * @return void
	 */
	public function testDeploymentNotOwnedByAssertingToolRejected(): void {
		$fixtures = $this->makeFixtures();
		$service = $this->makeService($fixtures);

		$this->expectException(LtiValidationException::class);
		try {
			$service->issueAccessToken(
				$this->signClientAssertion(),
				'https://purl.imsglobal.org/spec/lti-ags/scope/score',
				self::DEPLOYMENT_B
			);
		} catch (LtiValidationException $exception) {
			$this->assertSame(403, $exception->getHttpStatus());
			throw $exception;
		}

	}//end testDeploymentNotOwnedByAssertingToolRejected()

	/**
	 * A disallowed scope is rejected.
	 *
	 * @return void
	 */
	public function testDisallowedScopeRejected(): void {
		$fixtures = $this->makeFixtures();
		$service = $this->makeService($fixtures);

		$this->expectException(LtiValidationException::class);
		$service->issueAccessToken($this->signClientAssertion(), 'https://example.com/not-a-real-scope', self::DEPLOYMENT_A);

	}//end testDisallowedScopeRejected()

	/**
	 * A token issued for deployment A is rejected when presented against deployment B (cross-deployment 403).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/lti-platform/spec.md#scenario-an-access-token-scoped-to-one-deployment-cannot-read-another-deployments-line-items
	 *
	 * @spec openspec/specs/lti-platform/spec.md#scenario-an-access-token-scoped-to-one-deployment-cannot-read-another-deployment-s-line-items
	 */
	public function testCrossDeploymentAccessRejected(): void {
		$fixtures = $this->makeFixtures();
		$service = $this->makeService($fixtures);

		$token = $service->issueAccessToken(
			$this->signClientAssertion(),
			'https://purl.imsglobal.org/spec/lti-ags/scope/lineitem',
			self::DEPLOYMENT_A
		);

		$this->expectException(LtiValidationException::class);
		try {
			$service->assertScopedToDeployment($token['access_token'], self::DEPLOYMENT_B, 'https://purl.imsglobal.org/spec/lti-ags/scope/lineitem');
		} catch (LtiValidationException $exception) {
			$this->assertSame(403, $exception->getHttpStatus());
			throw $exception;
		}

	}//end testCrossDeploymentAccessRejected()

	// =========================================================================
	// REQ-LTI-007 — score received → CloudEvent, not a direct write
	// =========================================================================

	/**
	 * A received score is published as a CloudEvent with the correct type
	 * and payload — never a direct write to gradeSink.
	 *
	 * @spec openspec/specs/lti-platform/spec.md#scenario-a-quiz-tools-score-reaches-the-placements-event
	 * @spec openspec/specs/lti-platform/spec.md#scenario-a-received-score-is-published-as-a-cloudevent-not-written-directly
	 *
	 * @return void
	 *
	 * @spec openspec/specs/lti-platform/spec.md#scenario-a-quiz-tool-s-score-reaches-the-placement-s-event
	 */
	public function testReceivedScorePublishedAsCloudEvent(): void {
		$fixtures = $this->makeFixtures();

		$eventService = $this->createMock(EventService::class);
		$capturedArgs = [];
		$eventService->expects($this->once())->method('emitCloudEvent')->willReturnCallback(
			function ($type, $source, $subject, $data, $userId = null) use (&$capturedArgs) {
				$capturedArgs = ['type' => $type, 'source' => $source, 'subject' => $subject, 'data' => $data];
				return [new ObjectEntity()];
			}
		);

		$service = $this->makeService($fixtures, null, null, $eventService);
		$token = $service->issueAccessToken(
			$this->signClientAssertion(),
			'https://purl.imsglobal.org/spec/lti-ags/scope/score',
			self::DEPLOYMENT_A
		);

		$result = $service->receiveScore($token['access_token'], self::DEPLOYMENT_A, 'lineitem-1', ['userId' => 'learner-1', 'scoreGiven' => 8.5, 'scoreMaximum' => 10]);

		$this->assertSame(1, $result['messagesCreated']);
		$this->assertSame('nl.conduction.lti.ags.score.received', $capturedArgs['type']);
		// The placement is the line item, and the learner is the score's user.
		$this->assertSame('lineitem-1', $capturedArgs['subject']);
		$this->assertSame('lineitem-1', $capturedArgs['data']['lineItemId']);
		$this->assertSame(self::DEPLOYMENT_A, $capturedArgs['data']['deploymentUuid']);
		$this->assertSame(['userId' => 'learner-1', 'scoreGiven' => 8.5, 'scoreMaximum' => 10], $capturedArgs['data']['score']);
		// The event data references gradeSink for the consuming app's OWN
		// subscription to act on — but this service performs no write to it.
		$this->assertSame(['targetType' => 'register/schema', 'targetId' => '20/111'], $capturedArgs['data']['gradeSink']);

	}//end testReceivedScorePublishedAsCloudEvent()

	/**
	 * REQ-LTI-010: a deployment with no matching `event_subscription` still
	 * succeeds — the CloudEvent is created (existing `events-cloudevents`
	 * zero-subscriber-fan-out-is-not-an-error behaviour, reused unmodified),
	 * it is simply undelivered until the consuming app subscribes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/lti-platform/spec.md#scenario-an-lti-deployment-without-a-matching-event-subscription-still-records-the-score-undelivered
	 */
	public function testScoreReceivedSucceedsWithZeroSubscribers(): void {
		$fixtures = $this->makeFixtures();

		// Simulates events-cloudevents' existing "zero matching subscriptions" behaviour.
		$eventService = $this->createMock(EventService::class);
		$eventService->method('emitCloudEvent')->willReturn([]);

		$service = $this->makeService($fixtures, null, null, $eventService);
		$token = $service->issueAccessToken(
			$this->signClientAssertion(),
			'https://purl.imsglobal.org/spec/lti-ags/scope/score',
			self::DEPLOYMENT_A
		);

		$result = $service->receiveScore($token['access_token'], self::DEPLOYMENT_A, 'lineitem-1', ['scoreGiven' => 5]);

		$this->assertSame(0, $result['messagesCreated'], 'zero subscribers is not an error — the score is simply undelivered until the app subscribes');

	}//end testScoreReceivedSucceedsWithZeroSubscribers()

	/**
	 * A score-POST without the `score` scope is rejected 403.
	 *
	 * @return void
	 */
	public function testScoreWithoutRequiredScopeRejected(): void {
		$fixtures = $this->makeFixtures();
		$service = $this->makeService($fixtures);

		$token = $service->issueAccessToken(
			$this->signClientAssertion(),
			'https://purl.imsglobal.org/spec/lti-ags/scope/lineitem',
			self::DEPLOYMENT_A
		);

		$this->expectException(LtiValidationException::class);
		try {
			$service->receiveScore($token['access_token'], self::DEPLOYMENT_A, 'lineitem-1', ['scoreGiven' => 1]);
		} catch (LtiValidationException $exception) {
			$this->assertSame(403, $exception->getHttpStatus());
			throw $exception;
		}

	}//end testScoreWithoutRequiredScopeRejected()

	// =========================================================================
	// REQ-LTI-008 — Tool-role outbound score publish / result read
	// =========================================================================

	/**
	 * publishScore() reuses fetchOAuthTokens() with the jwt-bearer client-assertion type.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/lti-platform/spec.md#scenario-a-score-publish-reuses-the-existing-jwt-bearer-client-credentials-grant
	 */
	public function testPublishScoreReusesJwtBearerGrant(): void {
		$platform = new ObjectEntity();
		$platform->setUuid('plat-1');
		$platform->setObject(['clientId' => 'our-client-id', 'authTokenUrl' => 'https://platform.example/token']);

		$deployment = new ObjectEntity();
		$deployment->setUuid('dep-out-1');
		$deployment->setObject(['ltiPlatformId' => 'plat-1']);

		$resolver = $this->createMock(LtiRegistrationResolverService::class);
		$resolver->method('findDeploymentByUuid')->willReturnCallback(fn ($uuid) => ($uuid === 'dep-out-1') ? $deployment : null);
		$resolver->method('findRegistrationByUuid')->willReturnCallback(fn ($type, $uuid) => ($type === 'lti_platform' && $uuid === 'plat-1') ? $platform : null);

		// Real LtiKeyService with an in-memory store so the platform has a genuine active key.
		$registrations = ['plat-1' => ['signingKeys' => []]];
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			function ($id) use (&$registrations) {
				$entity = new ObjectEntity();
				$entity->setUuid($id);
				$entity->setObject($registrations[$id]);
				return $entity;
			}
		);
		$objectService->method('saveObject')->willReturnCallback(
			function ($object = [], ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$registrations) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$registrations[$uuid] = $object;
				$entity = new ObjectEntity();
				$entity->setUuid($uuid);
				$entity->setObject($object);
				return $entity;
			}
		);
		$keyService = new LtiKeyService($objectService, new NullLogger(), new \OCA\Integriq\Tests\Unit\Service\Lti\Support\AesTestCrypto());
		$keyService->generateKey('lti_platform', 'plat-1');

		$capturedConfig = null;
		$authenticationService = $this->createMock(AuthenticationService::class);
		$authenticationService->expects($this->once())->method('fetchOAuthTokens')->willReturnCallback(
			function ($configuration) use (&$capturedConfig) {
				$capturedConfig = $configuration;
				return 'access-token-value';
			}
		);

		$callLog = new ObjectEntity();
		$callLog->setUuid('log-1');
		$callLog->setObject(['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => '{}']]);
		$callService = $this->createMock(CallService::class);
		$callService->expects($this->once())->method('call')->willReturn($callLog);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturnCallback(fn () => new ArrayCache());

		$service = new LtiAgsService(
			$resolver,
			$this->makeLaunchService($resolver),
			$keyService,
			$authenticationService,
			$callService,
			$this->createMock(EventService::class),
			$cacheFactory,
			new NullLogger()
		);

		$result = $service->publishScore('dep-out-1', 'https://platform.example/lineitems/1', ['scoreGiven' => 9]);

		$this->assertSame(200, $result['statusCode']);
		$this->assertSame('urn:ietf:params:oauth:client-assertion-type:jwt-bearer', $capturedConfig['client_assertion_type']);
		$this->assertSame('client_credentials', $capturedConfig['grant_type']);
		$this->assertNotEmpty($capturedConfig['private_key'], 'must reuse the platform\'s own signing key material, unmodified fetchOAuthTokens() shape');

	}//end testPublishScoreReusesJwtBearerGrant()

	/**
	 * A token-endpoint failure during score publish is never silently
	 * dropped — it propagates as an exception (never a swallowed write).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/lti-platform/spec.md#scenario-a-token-endpoint-failure-surfaces-as-an-error-not-a-silent-drop
	 */
	public function testTokenEndpointFailureDuringPublishNotSilentlyDropped(): void {
		$platform = new ObjectEntity();
		$platform->setUuid('plat-1');
		$platform->setObject(['clientId' => 'our-client-id', 'authTokenUrl' => 'https://platform.example/token']);

		$deployment = new ObjectEntity();
		$deployment->setUuid('dep-out-1');
		$deployment->setObject(['ltiPlatformId' => 'plat-1']);

		$resolver = $this->createMock(LtiRegistrationResolverService::class);
		$resolver->method('findDeploymentByUuid')->willReturnCallback(fn ($uuid) => ($uuid === 'dep-out-1') ? $deployment : null);
		$resolver->method('findRegistrationByUuid')->willReturnCallback(fn ($type, $uuid) => $platform);

		$registrations = ['plat-1' => ['signingKeys' => []]];
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			function ($id) use (&$registrations) {
				$entity = new ObjectEntity();
				$entity->setUuid($id);
				$entity->setObject($registrations[$id]);
				return $entity;
			}
		);
		$objectService->method('saveObject')->willReturnCallback(
			function ($object = [], ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$registrations) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$registrations[$uuid] = $object;
				$entity = new ObjectEntity();
				$entity->setUuid($uuid);
				$entity->setObject($object);
				return $entity;
			}
		);
		$keyService = new LtiKeyService($objectService, new NullLogger(), new \OCA\Integriq\Tests\Unit\Service\Lti\Support\AesTestCrypto());
		$keyService->generateKey('lti_platform', 'plat-1');

		$authenticationService = $this->createMock(AuthenticationService::class);
		$authenticationService->method('fetchOAuthTokens')->willThrowException(new \RuntimeException('token endpoint unreachable'));

		// The AGS REST call must NEVER be dispatched when the token exchange failed.
		$callService = $this->createMock(CallService::class);
		$callService->expects($this->never())->method('call');

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturnCallback(fn () => new ArrayCache());

		$service = new LtiAgsService(
			$resolver,
			$this->makeLaunchService($resolver),
			$keyService,
			$authenticationService,
			$callService,
			$this->createMock(EventService::class),
			$cacheFactory,
			new NullLogger()
		);

		$this->expectException(LtiValidationException::class);
		try {
			$service->publishScore('dep-out-1', 'https://platform.example/lineitems/1', ['scoreGiven' => 9]);
		} catch (LtiValidationException $exception) {
			$this->assertSame(502, $exception->getHttpStatus());
			throw $exception;
		}

	}//end testTokenEndpointFailureDuringPublishNotSilentlyDropped()

	/**
	 * GOLDEN: every allowed and refused token request, and every score
	 * receipt, pinned as the answer (the random token only as the grant it
	 * resolves to) or the refusal's class, message, status and details, with
	 * every CloudEvent emitted. Pinned before the route methods were split.
	 *
	 * @return void
	 */
	public function testGoldenTokenIssuanceAndScoreReceipt(): void {
		$events = [];
		$eventService = $this->createMock(EventService::class);
		$eventService->method('emitCloudEvent')->willReturnCallback(
			function (...$args) use (&$events): array {
				$events[] = $args;
				return [new ObjectEntity(), new ObjectEntity()];
			}
		);
		$fixtures = $this->makeFixtures();
		$service = $this->makeService($fixtures, null, null, $eventService);

		$score = LtiAgsService::SCOPE_SCORE;
		$read = LtiAgsService::SCOPE_LINEITEM_READONLY;
		$requests = [
			'named deployment' => [[], $score, self::DEPLOYMENT_A],
			'only deployment' => [[], $read . ' ' . $score, null],
			'empty deployment' => [[], $score, ''],
			'spaced scopes' => [[], '  ' . $score . '   ' . $read . ' ', self::DEPLOYMENT_A],
			'iss differs from sub' => [['sub' => 'someone-else'], $score, self::DEPLOYMENT_A],
			'no iss' => [['iss' => ''], $score, self::DEPLOYMENT_A],
			'expired' => [['exp' => (time() - 3600), 'iat' => (time() - 7200)], $score, self::DEPLOYMENT_A],
			'unknown deployment' => [[], $score, 'dep-none'],
			'deployment of another tool' => [[], $score, self::DEPLOYMENT_B],
			'no scope' => [[], '   ', self::DEPLOYMENT_A],
			'scope not allowed' => [[], 'https://example.test/scope/admin', self::DEPLOYMENT_A],
			'one scope not allowed' => [[], $score . ' https://example.test/scope/admin', self::DEPLOYMENT_A],
		];
		$outcomes = [];
		$tokens = [];
		foreach ($requests as $name => [$claims, $scope, $deployment]) {
			try {
				$token = $service->issueAccessToken($this->signClientAssertion($claims), $scope, $deployment);
				$tokens[$name] = $token['access_token'];
				$outcomes[$name] = [
					'type' => $token['token_type'],
					'expires' => $token['expires_in'],
					'scope' => $token['scope'],
					'tokenLength' => strlen($token['access_token']),
					'grant' => $service->resolveAccessToken($token['access_token']),
				];
			} catch (LtiValidationException $exception) {
				$outcomes[$name] = ['refused' => $exception->getMessage(), 'status' => $exception->getHttpStatus(), 'details' => $this->untimed(details: $exception->getDetails())];
			}
		}

		$receipts = [
			'scored' => [$tokens['named deployment'], self::DEPLOYMENT_A],
			'read-only token' => [$service->issueAccessToken($this->signClientAssertion(), $read, self::DEPLOYMENT_A)['access_token'], self::DEPLOYMENT_A],
			'other deployment' => [$tokens['named deployment'], self::DEPLOYMENT_B],
			'unknown token' => ['not-a-token', self::DEPLOYMENT_A],
		];
		foreach ($receipts as $name => [$accessToken, $deployment]) {
			try {
				$outcomes['score ' . $name] = $service->receiveScore($accessToken, $deployment, 'line-1', ['userId' => 'u-1', 'scoreGiven' => 7]);
			} catch (LtiValidationException $exception) {
				$outcomes['score ' . $name] = ['refused' => $exception->getMessage(), 'status' => $exception->getHttpStatus(), 'details' => $this->untimed(details: $exception->getDetails())];
			}
		}

		$this->assertSame(self::GOLDEN_ACCESS, json_encode(['outcomes' => $outcomes, 'events' => $events]));

	}//end testGoldenTokenIssuanceAndScoreReceipt()

	/**
	 * Refusal details with clock readings shown only as present.
	 *
	 * @param array<string, mixed> $details The details.
	 *
	 * @return array<string, mixed>
	 */
	private function untimed(array $details): array {
		return array_map(static fn ($value) => (is_int($value) === true) ? 'a time' : $value, $details);

	}//end untimed()

}//end class
