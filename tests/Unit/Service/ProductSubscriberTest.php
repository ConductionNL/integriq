<?php

/**
 * Unit tests for ProductSubscriber: the refusals before a subscription is looked up.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-a-consumer-reaches-a-channel-under-the-products-policies-req-aapi-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridgeInterface;
use OCA\Integriq\Service\ProductPolicyServiceInterface;
use OCA\Integriq\Service\ProductSubscriber;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A bearer JWT, then a consumer, then an active subscription.
 */
#[CoversClass(ProductSubscriber::class)]
final class ProductSubscriberTest extends TestCase {

	/**
	 * A well-formed bearer JWT.
	 *
	 * @var string
	 */
	private const JWT = 'Bearer aaa.bbb.ccc';

	/**
	 * The credential bridge double.
	 *
	 * @var OpenRegisterCredentialBridgeInterface&MockObject
	 */
	private OpenRegisterCredentialBridgeInterface $credentials;

	/**
	 * The policy double.
	 *
	 * @var ProductPolicyServiceInterface&MockObject
	 */
	private ProductPolicyServiceInterface $policy;

	/**
	 * The product version.
	 *
	 * @var ObjectEntity
	 */
	private ObjectEntity $product;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->credentials = $this->createMock(OpenRegisterCredentialBridgeInterface::class);
		$this->policy      = $this->createMock(ProductPolicyServiceInterface::class);
		$this->product     = $this->entity(uuid: 'product-1');
	}//end setUp()

	/**
	 * An Authorization header that is not a bearer JWT is a subscription refusal without authentication.
	 *
	 * @return void
	 */
	public function testANonJwtHeaderIsRefusedWithoutAuthentication(): void {
		$this->credentials->expects($this->never())->method('authorizeJwt');

		foreach (['', 'Basic dXNlcjpwYXNz', 'Bearer opaque-token'] as $header) {
			$this->assertSubscriptionRequired(response: $this->subscriber()->resolve(authorization: $header, product: $this->product));
		}
	}//end testANonJwtHeaderIsRefusedWithoutAuthentication()

	/**
	 * A JWT that does not authenticate is a 401 naming why.
	 *
	 * @return void
	 */
	public function testAnUnauthenticatedJwtIsUnauthorized(): void {
		$this->credentials->expects($this->once())->method('authorizeJwt')->with(self::JWT)
			->willThrowException(new AuthenticationException(message: 'The token has expired', details: []));
		$this->credentials->expects($this->never())->method('getResolvedConsumer');

		$response = $this->subscriber()->resolve(authorization: self::JWT, product: $this->product);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(401, $response->getStatus());
		$this->assertSame(['error' => 'unauthorized', 'message' => 'The token has expired'], $response->getData());
	}//end testAnUnauthenticatedJwtIsUnauthorized()

	/**
	 * A JWT that resolves no consumer is a subscription refusal and no subscription is looked up.
	 *
	 * @return void
	 */
	public function testAJwtWithoutAConsumerIsRefused(): void {
		$this->credentials->method('getResolvedConsumer')->willReturn(null);
		$this->policy->expects($this->never())->method('resolveActiveSubscription');

		$this->assertSubscriptionRequired(response: $this->subscriber()->resolve(authorization: self::JWT, product: $this->product));
	}//end testAJwtWithoutAConsumerIsRefused()

	/**
	 * A consumer without an active subscription is refused; with one, both are answered.
	 *
	 * @return void
	 */
	public function testTheActiveSubscriptionIsAnswered(): void {
		$consumer     = $this->entity(uuid: 'consumer-1');
		$subscription = $this->entity(uuid: 'subscription-1');
		$this->credentials->method('getResolvedConsumer')->willReturn($consumer);
		$this->policy->expects($this->exactly(2))->method('resolveActiveSubscription')
			->with('consumer-1', 'product-1')
			->willReturnOnConsecutiveCalls(null, $subscription);

		$this->assertSubscriptionRequired(response: $this->subscriber()->resolve(authorization: self::JWT, product: $this->product));
		$this->assertSame(
			['consumer' => $consumer, 'subscription' => $subscription],
			$this->subscriber()->resolve(authorization: self::JWT, product: $this->product)
		);
	}//end testTheActiveSubscriptionIsAnswered()

	/**
	 * Assert the 403 subscription_required answer.
	 *
	 * @param mixed $response The answer.
	 *
	 * @return void
	 */
	private function assertSubscriptionRequired(mixed $response): void {
		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(403, $response->getStatus());
		$this->assertSame('subscription_required', $response->getData()['error']);
	}//end assertSubscriptionRequired()

	/**
	 * An entity with a uuid.
	 *
	 * @param string $uuid The uuid.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);

		return $entity;
	}//end entity()

	/**
	 * The subscriber over the doubles.
	 *
	 * @return ProductSubscriber
	 */
	private function subscriber(): ProductSubscriber {
		return new ProductSubscriber(credentials: $this->credentials, policy: $this->policy);
	}//end subscriber()
}//end class
