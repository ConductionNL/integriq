<?php

/**
 * Unit tests for ProductSubscriptionsController — subscribe/approve/reject/
 * analytics for the API Products gateway.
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
 * @spec openspec/specs/api-product-gateway/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\ProductSubscriptionsController;
use OCA\Integriq\Exception\ApprovalStateException;
use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the API Products subscription REST surface.
 *
 * @spec openspec/specs/api-product-gateway/spec.md
 */
class ProductSubscriptionsControllerTest extends TestCase {

	/**
	 * @var IRequest|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $request;

	/**
	 * @var ApprovalService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $approvalService;

	/**
	 * @var OrObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var IUserSession|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $userSession;

	/**
	 * @var ProductSubscriptionsController
	 */
	private ProductSubscriptionsController $controller;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->approvalService = $this->createMock(ApprovalService::class);
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->userSession = $this->createMock(IUserSession::class);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $params = []) => vsprintf(str_replace('%s', '%1$s', $text), $params)
		);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);

		$this->controller = new ProductSubscriptionsController(
			'integriq',
			$this->request,
			$this->approvalService,
			$this->orObjectService,
			$this->userSession,
			$l,
			$this->createMock(LoggerInterface::class),
		);

	}//end setUp()

	/**
	 * REQ-APG-003 scenario "subscribing to a tier that requires no approval
	 * activates immediately" — HTTP 201, status active.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#scenario-subscribing-to-a-tier-that-requires-no-approval-activates-immediately
	 */
	public function testSubscribeToNoApprovalTierActivatesImmediately(): void {
		$product = ObjectServiceMockBuilder::objectEntity(
			$this,
			['tiers' => ['free' => ['rateLimit' => ['requestsPerWindow' => 60, 'windowSeconds' => 60]]]],
			'product-1'
		);

		$this->orObjectService->method('find')->willReturn($product);
		$this->request->method('getParam')->willReturnMap(
			[
				['consumerId', '', 'consumer-1'],
				['tier', '', 'free'],
			]
		);

		$saved = [];
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, ($uuid ?? 'sub-1'));
			}
		);

		$response = $this->controller->subscribe(productId: 'product-1');

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame('active', $response->getData()['status']);
	}//end testSubscribeToNoApprovalTierActivatesImmediately()

	/**
	 * REQ-APG-004 scenario "a gold tier requiring approval creates a
	 * pending subscription" — HTTP 202, status pending_approval, an
	 * approvalRequestId is present, and ApprovalService::
	 * suspendForSubscription() is invoked.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#scenario-a-gold-tier-requiring-approval-creates-a-pending-subscription
	 */
	public function testSubscribeToApprovalGatedTierReturns202Pending(): void {
		$product = ObjectServiceMockBuilder::objectEntity(
			$this,
			['tiers' => ['gold' => ['requiresApproval' => true, 'approverGroup' => 'gateway-approvers']]],
			'product-1'
		);

		$this->orObjectService->method('find')->willReturn($product);
		$this->request->method('getParam')->willReturnMap(
			[
				['consumerId', '', 'consumer-1'],
				['tier', '', 'gold'],
			]
		);

		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				return ObjectServiceMockBuilder::objectEntity($this, $object, ($uuid ?? 'sub-1'));
			}
		);

		$approvalRequest = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-1');
		$this->approvalService->expects($this->once())
			->method('suspendForSubscription')
			->with('sub-1', 'gateway-approvers', 'error', ApprovalService::DEFAULT_TTL_SECONDS)
			->willReturn($approvalRequest);

		$response = $this->controller->subscribe(productId: 'product-1');

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertSame('pending_approval', $response->getData()['status']);
		$this->assertSame('approval-1', $response->getData()['approvalRequestId']);
	}//end testSubscribeToApprovalGatedTierReturns202Pending()

	/**
	 * REQ-APG-003 scenario "subscribing to an unknown tier is rejected" —
	 * HTTP 400, no subscription created.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#scenario-subscribing-to-an-unknown-tier-is-rejected
	 */
	public function testSubscribeToUnknownTierReturns400(): void {
		$product = ObjectServiceMockBuilder::objectEntity(
			$this,
			['tiers' => ['free' => [], 'gold' => []]],
			'product-1'
		);

		$this->orObjectService->method('find')->willReturn($product);
		$this->request->method('getParam')->willReturnMap(
			[
				['consumerId', '', 'consumer-1'],
				['tier', '', 'platinum'],
			]
		);

		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->controller->subscribe(productId: 'product-1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testSubscribeToUnknownTierReturns400()

	/**
	 * Subscribing to a non-existent product returns 404.
	 *
	 * @return void
	 */
	public function testSubscribeToUnknownProductReturns404(): void {
		$this->orObjectService->method('find')->willThrowException(new DoesNotExistException('no such product'));

		$response = $this->controller->subscribe(productId: 'missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testSubscribeToUnknownProductReturns404()

	/**
	 * REQ-APG-004 scenario "approving the request activates the
	 * subscription" — the subscription's status becomes active with
	 * activatedAt set, after ApprovalService::completeApproval() runs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#scenario-approving-the-request-activates-the-subscription
	 */
	public function testApproveActivatesSubscription(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'pending_approval', 'approvalRequestId' => 'approval-1', 'tier' => 'gold'],
			'sub-1'
		);
		$approvalRequest = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-1');

		$this->orObjectService->method('find')->willReturn($subscription);
		$this->approvalService->method('find')->willReturn($approvalRequest);
		$this->approvalService->method('isAuthorizedApprover')->willReturn(true);
		$this->approvalService->expects($this->once())->method('assertActionable');
		$this->approvalService->expects($this->once())
			->method('completeApproval')
			->with($approvalRequest, $this->anything(), 'success', null)
			->willReturn($approvalRequest);

		$saved = null;
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, ($uuid ?? 'sub-1'));
			}
		);

		$response = $this->controller->approve(subscriptionId: 'sub-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('active', $saved['status']);
		$this->assertNotEmpty($saved['activatedAt']);
	}//end testApproveActivatesSubscription()

	/**
	 * A subscription with no linked approval_request cannot be approved —
	 * HTTP 400.
	 *
	 * @return void
	 */
	public function testApproveWithoutApprovalRequestReturns400(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending_approval'], 'sub-1');
		$this->orObjectService->method('find')->willReturn($subscription);

		$response = $this->controller->approve(subscriptionId: 'sub-1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testApproveWithoutApprovalRequestReturns400()

	/**
	 * REQ-APG-007 scenario "a product with no recorded traffic reports
	 * zero, not an error" — requestCount 0, errorRate 0, all percentiles 0.
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#scenario-a-product-with-no-recorded-traffic-reports-zero-not-an-error
	 *
	 * @return void
	 */
	public function testAnalyticsForTrafficFreeProductReportsZero(): void {
		$product = ObjectServiceMockBuilder::objectEntity($this, [], 'product-1');

		$this->orObjectService->method('find')->willReturn($product);
		$this->orObjectService->method('findAll')->willReturn(['results' => []]);

		$response = $this->controller->analytics(productId: 'product-1');

		$data = $response->getData();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(0, $data['requestCount']);
		$this->assertSame(0, $data['errorRate']);
		$this->assertSame(0.0, $data['latency']['p50']);
		$this->assertSame(0.0, $data['latency']['p95']);
		$this->assertSame(0.0, $data['latency']['p99']);
	}//end testAnalyticsForTrafficFreeProductReportsZero()

	/**
	 * REQ-APG-007 scenario "analytics reflect recent traffic" —
	 * requestCount and errorRate reflect the recorded call_log rows.
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#scenario-analytics-reflect-recent-traffic
	 *
	 * @return void
	 */
	public function testAnalyticsReflectsRecentTraffic(): void {
		$product = ObjectServiceMockBuilder::objectEntity($this, [], 'product-1');
		$this->orObjectService->method('find')->willReturn($product);

		$rows = [];
		for ($i = 0; $i < 95; $i++) {
			$rows[] = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 200, 'responseTime' => 50], 'row-' . $i);
		}

		for ($i = 0; $i < 5; $i++) {
			$rows[] = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 500, 'responseTime' => 500], 'err-row-' . $i);
		}

		$this->orObjectService->method('findAll')->willReturn(['results' => $rows]);

		$response = $this->controller->analytics(productId: 'product-1');
		$data = $response->getData();

		$this->assertSame(100, $data['requestCount']);
		$this->assertSame(0.05, $data['errorRate']);
	}//end testAnalyticsReflectsRecentTraffic()

	/**
	 * The call_log rows are read with RBAC off: the schema is admin-only, and a
	 * delegated administrator would otherwise see zero traffic. The
	 * organisation filter stays on, so only the caller's organisation's
	 * traffic is counted (REQ-TEN-001).
	 *
	 * @return void
	 */
	public function testAnalyticsReadsTheAdminOnlyCallLogWithoutRbac(): void {
		$this->orObjectService->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, [], 'product-1'));
		$this->orObjectService->expects($this->once())->method('findAll')
			->with($this->anything(), false, true)
			->willReturn(['results' => []]);

		$this->controller->analytics(productId: 'product-1');
	}//end testAnalyticsReadsTheAdminOnlyCallLogWithoutRbac()

	/**
	 * REQ-APGU-001: the analytics split per consumer and per endpoint, busiest
	 * first, each entry named, and the consumer entries add up to the total.
	 * A consumer that can no longer be read keeps its id without a name.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-gateway-usage-per-consumer-and-endpoint/specs/api-product-gateway/spec.md#requirement-product-usage-is-split-per-consumer-and-per-endpoint-req-apgu-001
	 */
	public function testAnalyticsAreSplitPerConsumerAndPerEndpoint(): void {
		$names = ['partner' => 'Partner B.V.', 'ep-orders' => 'Orders', 'ep-items' => 'Items', 'ep-slow' => 'Reports'];
		$lookups = [];
		$this->orObjectService->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null, bool $_rbac = true) use ($names, &$lookups) {
				$id = (string)$id;
				$schema = $options?->schema;
				if ($id === 'product-1') {
					return ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Product'], 'product-1');
				}

				$lookups[] = [$schema, $id, $_rbac];
				if (isset($names[$id]) === false) {
					throw new DoesNotExistException('gone');
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['name' => $names[$id]], $id);
			}
		);

		$rows = [];
		$traffic = [
			['partner', 'ep-orders', 200], ['partner', 'ep-orders', 500], ['partner', 'ep-items', 200],
			['partner', 'ep-slow', 200], ['partner', 'ep-orders', 200], ['removed', 'ep-items', 200],
		];
		foreach ($traffic as $i => [$consumer, $endpoint, $code]) {
			$rows[] = ObjectServiceMockBuilder::objectEntity(
				$this,
				['consumer' => $consumer, 'endpoint' => $endpoint, 'statusCode' => $code, 'responseTime' => 10],
				'row-' . $i
			);
		}

		$this->orObjectService->method('findAll')->willReturn(['results' => $rows]);

		$data = $this->controller->analytics(productId: 'product-1')->getData();

		$this->assertSame(6, $data['requestCount']);
		$this->assertSame(
			[['partner', 'Partner B.V.', 5, 0.2], ['removed', null, 1, 0.0]],
			array_map(static fn (array $e): array => [$e['consumer'], $e['name'], $e['requestCount'], $e['errorRate']], $data['byConsumer'])
		);
		$this->assertSame($data['requestCount'], array_sum(array_column($data['byConsumer'], 'requestCount')));
		$this->assertSame(
			[['ep-orders', 'Orders', 3], ['ep-items', 'Items', 2], ['ep-slow', 'Reports', 1]],
			array_map(static fn (array $e): array => [$e['endpoint'], $e['name'], $e['requestCount']], $data['byEndpoint'])
		);
		$this->assertSame(['p50', 'p95', 'p99'], array_keys($data['byEndpoint'][0]['latency']));
		$this->assertContains(['consumer', 'partner', false], $lookups);
		$this->assertContains(['endpoint', 'ep-slow', false], $lookups);
	}//end testAnalyticsAreSplitPerConsumerAndPerEndpoint()

	/**
	 * A failed activation answers 400, not 500.
	 *
	 * `activateSubscription()` calls OpenRegister's `saveObject()`, which
	 * raises `ValidationException` when the schema cannot be resolved —
	 * deliberately, so a controller can answer with a reason instead of
	 * emitting a raw TypeError. Neither caller caught it, so it reached NC's
	 * dispatcher untranslated and the client got a bare 500 (#1167).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
	 */
	public function testApproveTranslatesAFailedActivation(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'pending_approval', 'approvalRequestId' => 'approval-1', 'tier' => 'gold'],
			'sub-1'
		);
		$approvalRequest = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-1');

		$this->orObjectService->method('find')->willReturn($subscription);
		$this->approvalService->method('find')->willReturn($approvalRequest);
		$this->approvalService->method('isAuthorizedApprover')->willReturn(true);
		$this->approvalService->method('completeApproval')->willReturn($approvalRequest);

		$this->orObjectService->method('saveObject')->willThrowException(
			new \OCA\OpenRegister\Exception\ValidationException(
				message: 'Schema could not be resolved for this object; provide a valid register/schema.'
			)
		);

		$response = $this->controller->approve(subscriptionId: 'sub-1');

		$this->assertSame(
			Http::STATUS_BAD_REQUEST,
			$response->getStatus(),
			'a ValidationException from saveObject must be translated, not propagated as a 500'
		);
		$this->assertStringContainsString('Schema could not be resolved', $response->getData()['error']);
	}//end testApproveTranslatesAFailedActivation()

	/**
	 * The same translation on the no-approval subscribe path.
	 *
	 * `subscribe()` activates inline when the tier needs no approval, through
	 * the same helper — so it had the same untranslated 500.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-consumer-subscribes-to-an-api-product-at-a-tier-req-apg-003
	 */
	public function testSubscribeTranslatesAFailedActivation(): void {
		$product = ObjectServiceMockBuilder::objectEntity(
			$this,
			['tiers' => ['free' => ['rateLimit' => ['requestsPerWindow' => 60, 'windowSeconds' => 60]]]],
			'product-1'
		);

		$this->orObjectService->method('find')->willReturn($product);
		$this->request->method('getParam')->willReturnMap(
			[
				['consumerId', '', 'consumer-1'],
				['tier', '', 'free'],
			]
		);

		// `subscribe()` saves TWICE on this path: once to create the pending
		// subscription, then again inside activateSubscription(). Only the
		// SECOND is inside the try/catch under test, so throwing on the first
		// would escape uncaught and this test would report a 500 as a pass for
		// the wrong reason.
		$calls = 0;
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$calls) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$calls++;
				if ($calls >= 2) {
					throw new \OCA\OpenRegister\Exception\ValidationException(
						message: 'Schema could not be resolved for this object; provide a valid register/schema.'
					);
				}

				return ObjectServiceMockBuilder::objectEntity($this, $object, ($uuid ?? 'sub-1'));
			}
		);

		$response = $this->controller->subscribe(productId: 'product-1');

		$this->assertSame(2, $calls, 'the activation save must have been reached');
		$this->assertSame(
			Http::STATUS_BAD_REQUEST,
			$response->getStatus(),
			'a ValidationException from saveObject must be translated, not propagated as a 500'
		);
	}//end testSubscribeTranslatesAFailedActivation()

	/**
	 * `analytics()` is ADMIN ONLY, and nothing in the code says so positively.
	 *
	 * Nextcloud has no "admin required" attribute for a plain controller
	 * method: admin is what you get when `#[NoAdminRequired]` is ABSENT. So the
	 * posture is carried by a missing line, and a missing line is exactly what
	 * somebody adds without noticing — one `#[NoAdminRequired]` here would
	 * hand every subscriber the product-wide traffic and error figures of
	 * every OTHER subscriber, silently, with no test failing.
	 *
	 * This pins the absence. It is the only form the assertion can take.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-gateway-analytics-per-api-product-req-apg-007
	 */
	public function testAnalyticsIsAdminOnly(): void {
		$method = new \ReflectionMethod(ProductSubscriptionsController::class, 'analytics');
		$attributes = array_map(
			static fn (\ReflectionAttribute $a): string => $a->getName(),
			$method->getAttributes()
		);

		$this->assertNotContains(
			\OCP\AppFramework\Http\Attribute\NoAdminRequired::class,
			$attributes,
			'analytics() returns PRODUCT-WIDE traffic and error figures aggregated across every '
			. 'consumer of the product. #[NoAdminRequired] would expose one subscriber\'s volume '
			. 'and error rate to another. If this endpoint is meant to be reachable by '
			. 'non-admins, it needs a per-consumer scope first, not this attribute.'
		);

		$this->assertNotContains(
			\OCP\AppFramework\Http\Attribute\PublicPage::class,
			$attributes,
			'analytics() must never be a public page — it reads operator telemetry.'
		);
	}//end testAnalyticsIsAdminOnly()

	/**
	 * Build a controller whose session has no user.
	 *
	 * @return ProductSubscriptionsController
	 */
	private function anonymousController(): ProductSubscriptionsController {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		return new ProductSubscriptionsController(
			'integriq',
			$this->request,
			$this->approvalService,
			$this->orObjectService,
			$session,
			$l,
			$this->createMock(LoggerInterface::class),
		);
	}//end anonymousController()

	/**
	 * Arrange a gated subscription whose approval request resolves.
	 *
	 * @return array{0: \OCA\OpenRegister\Db\ObjectEntity, 1: \OCA\OpenRegister\Db\ObjectEntity}
	 */
	private function gatedSubscription(): array {
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'pending_approval', 'approvalRequestId' => 'approval-1', 'tier' => 'gold', 'product' => 'product-1', 'consumer' => 'consumer-1'],
			'sub-1'
		);
		$approvalRequest = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-1');
		$this->orObjectService->method('find')->willReturn($subscription);

		return [$subscription, $approvalRequest];
	}//end gatedSubscription()

	/**
	 * A subscribe without a consumerId is refused before the service is reached.
	 *
	 * @return void
	 */
	public function testSubscribeWithoutConsumerIdReturns400(): void {
		$this->orObjectService->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, [], 'product-1'));
		$this->request->method('getParam')->willReturnMap([['consumerId', '', ''], ['tier', '', 'free']]);
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->controller->subscribe(productId: 'product-1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'consumerId and tier are required'], $response->getData());
	}//end testSubscribeWithoutConsumerIdReturns400()

	/**
	 * Approve and reject both answer 401 without a session user, before any lookup.
	 *
	 * @return void
	 */
	public function testApproveAndRejectRequireAUser(): void {
		$this->orObjectService->expects($this->never())->method('find');
		$controller = $this->anonymousController();

		foreach ([$controller->approve(subscriptionId: 'sub-1'), $controller->reject(subscriptionId: 'sub-1')] as $response) {
			$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
			$this->assertSame(['error' => 'Not authenticated'], $response->getData());
		}
	}//end testApproveAndRejectRequireAUser()

	/**
	 * Rejecting flips the subscription to `rejected`, passes the comment on and
	 * saves under the subscription's own uuid.
	 *
	 * @return void
	 */
	public function testRejectMarksTheSubscriptionRejected(): void {
		[, $approvalRequest] = $this->gatedSubscription();
		$this->approvalService->method('find')->with('approval-1')->willReturn($approvalRequest);
		$this->approvalService->method('isAuthorizedApprover')->willReturn(true);
		$this->request->method('getParam')->willReturnMap([['comment', '', 'not this tier']]);
		$this->approvalService->expects($this->once())->method('reject')
			->with($approvalRequest, $this->isInstanceOf(IUser::class), 'not this tier');

		$saved = null;
		$this->orObjectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use (&$saved) {
				$saved = [$object, $options->uuid, $options->target->schema];
				return ObjectServiceMockBuilder::objectEntity($this, $object, $options->uuid);
			}
		);

		$response = $this->controller->reject(subscriptionId: 'sub-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('rejected', $saved[0]['status']);
		$this->assertSame('sub-1', $saved[1]);
		$this->assertSame('api_product_subscription', $saved[2]);
		$this->assertSame(
			['uuid' => 'sub-1', 'status' => 'rejected', 'tier' => 'gold', 'product' => 'product-1', 'consumer' => 'consumer-1', 'approvalRequestId' => 'approval-1'],
			$response->getData()
		);
	}//end testRejectMarksTheSubscriptionRejected()

	/**
	 * A reject the approval service refuses answers with the exception's own
	 * status and message, and nothing is saved.
	 *
	 * @return void
	 */
	public function testRejectTranslatesAnApprovalStateFailure(): void {
		[, $approvalRequest] = $this->gatedSubscription();
		$this->approvalService->method('find')->willReturn($approvalRequest);
		$this->approvalService->method('isAuthorizedApprover')->willReturn(true);
		$this->approvalService->method('reject')->willThrowException(new ApprovalStateException('Already decided', 409));
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->controller->reject(subscriptionId: 'sub-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['error' => 'Already decided'], $response->getData());
	}//end testRejectTranslatesAnApprovalStateFailure()

	/**
	 * Reject of an unknown subscription answers 404.
	 *
	 * @return void
	 */
	public function testRejectUnknownSubscriptionReturns404(): void {
		$this->orObjectService->method('find')->willThrowException(new DoesNotExistException('gone'));
		$this->approvalService->expects($this->never())->method('reject');

		$response = $this->controller->reject(subscriptionId: 'missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'No such subscription'], $response->getData());
	}//end testRejectUnknownSubscriptionReturns404()

	/**
	 * An approval request that cannot be found answers with its exception status.
	 *
	 * @return void
	 */
	public function testApproveWithUnresolvableApprovalRequest(): void {
		$this->gatedSubscription();
		$this->approvalService->method('find')->willThrowException(new ApprovalStateException('No such approval request', 404));
		$this->approvalService->expects($this->never())->method('completeApproval');

		$response = $this->controller->approve(subscriptionId: 'sub-1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'No such approval request'], $response->getData());
	}//end testApproveWithUnresolvableApprovalRequest()

	/**
	 * A caller outside the approver group gets 403 and nothing is approved.
	 *
	 * @return void
	 */
	public function testApproveByNonApproverReturns403(): void {
		[, $approvalRequest] = $this->gatedSubscription();
		$this->approvalService->method('find')->willReturn($approvalRequest);
		$this->approvalService->method('isAuthorizedApprover')->willReturn(false);
		$this->approvalService->expects($this->never())->method('assertActionable');
		$this->approvalService->expects($this->never())->method('completeApproval');

		$response = $this->controller->approve(subscriptionId: 'sub-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['error' => "You are not a member of this request's approver group"], $response->getData());
	}//end testApproveByNonApproverReturns403()

	/**
	 * A request that is no longer actionable answers with the exception status.
	 *
	 * @return void
	 */
	public function testApproveOfANonActionableRequest(): void {
		[, $approvalRequest] = $this->gatedSubscription();
		$this->approvalService->method('find')->willReturn($approvalRequest);
		$this->approvalService->method('isAuthorizedApprover')->willReturn(true);
		$this->approvalService->method('assertActionable')->willThrowException(new ApprovalStateException('Request expired', 410));
		$this->approvalService->expects($this->never())->method('completeApproval');

		$response = $this->controller->approve(subscriptionId: 'sub-1');

		$this->assertSame(410, $response->getStatus());
		$this->assertSame(['error' => 'Request expired'], $response->getData());
	}//end testApproveOfANonActionableRequest()

	/**
	 * Analytics for an unknown product answers 404 and reads no call_log.
	 *
	 * @return void
	 */
	public function testAnalyticsOfUnknownProductReturns404(): void {
		$this->orObjectService->method('find')->willThrowException(new DoesNotExistException('gone'));
		$this->orObjectService->expects($this->never())->method('findAll');

		$response = $this->controller->analytics(productId: 'missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'No such API product'], $response->getData());
	}//end testAnalyticsOfUnknownProductReturns404()

	/**
	 * A failing call_log read is logged and reported as no traffic.
	 *
	 * @return void
	 */
	public function testAnalyticsReportsZeroWhenTheCallLogReadFails(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('db down'));
		$controller = new ProductSubscriptionsController(
			'integriq',
			$this->request,
			$this->approvalService,
			$this->orObjectService,
			$this->userSession,
			$this->createMock(IL10N::class),
			$logger,
		);
		$this->orObjectService->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, [], 'product-1'));
		$this->orObjectService->method('findAll')->willThrowException(new \RuntimeException('db down'));

		$data = $controller->analytics(productId: 'product-1')->getData();

		$this->assertSame(0, $data['requestCount']);
		$this->assertSame([], $data['byConsumer']);
		$this->assertSame([], $data['byEndpoint']);
	}//end testAnalyticsReportsZeroWhenTheCallLogReadFails()

	/**
	 * A non-array result set and non-entity rows count as no traffic.
	 *
	 * @return void
	 */
	public function testAnalyticsIgnoresMalformedResults(): void {
		$this->orObjectService->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, [], 'product-1'));
		$this->orObjectService->method('findAll')->willReturnOnConsecutiveCalls(['results' => 'nope'], ['results' => [['statusCode' => 200]]]);

		$this->assertSame(0, $this->controller->analytics(productId: 'product-1')->getData()['requestCount']);
		$this->assertSame(0, $this->controller->analytics(productId: 'product-1')->getData()['requestCount']);
	}//end testAnalyticsIgnoresMalformedResults()

	/**
	 * A consumer whose object has no usable name is listed with a null name.
	 *
	 * @return void
	 */
	public function testAnalyticsLeavesANamelessConsumerUnnamed(): void {
		$this->orObjectService->method('find')->willReturnCallback(
			fn ($id) => ObjectServiceMockBuilder::objectEntity($this, ['name' => ($id === 'product-1' ? 'Product' : '')], (string)$id)
		);
		$this->orObjectService->method('findAll')->willReturn(
			['results' => [ObjectServiceMockBuilder::objectEntity($this, ['consumer' => 'c-1', 'endpoint' => 'e-1', 'statusCode' => 200, 'responseTime' => 5], 'r')]]
		);

		$data = $this->controller->analytics(productId: 'product-1')->getData();

		$this->assertSame('c-1', $data['byConsumer'][0]['consumer']);
		$this->assertNull($data['byConsumer'][0]['name']);
		$this->assertNull($data['byEndpoint'][0]['name']);
	}//end testAnalyticsLeavesANamelessConsumerUnnamed()

}//end class
