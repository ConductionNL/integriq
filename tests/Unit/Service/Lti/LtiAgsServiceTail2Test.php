<?php

/**
 * Tail coverage tests for LtiAgsService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Lti
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Lti;

use OCA\Integriq\Exception\LtiValidationException;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\CloudEventEmitterInterface;
use OCA\Integriq\Service\Lti\LtiAgsService;
use OCA\Integriq\Service\Lti\LtiKeyService;
use OCA\Integriq\Service\Lti\LtiLaunchService;
use OCA\Integriq\Service\Lti\LtiRegistrationResolverService;
use OCA\Integriq\Tests\Helpers\ArrayCache;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

/**
 * Covers the no-deployment token refusal, an undecodable cached token, a
 * score for an unknown deployment and a successful outbound pull.
 */
#[CoversClass(\OCA\Integriq\Service\Lti\LtiAgsService::class)]
final class LtiAgsServiceTail2Test extends TestCase {

	private LtiRegistrationResolverService&MockObject $resolver;

	private LtiKeyService&MockObject $keyService;

	private AuthenticationService&MockObject $authentication;

	private CallService&MockObject $callService;

	private ArrayCache $cache;

	private LtiAgsService $service;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->resolver = $this->createMock(LtiRegistrationResolverService::class);
		$this->keyService = $this->createMock(LtiKeyService::class);
		$this->authentication = $this->createMock(AuthenticationService::class);
		$this->callService = $this->createMock(CallService::class);
		$this->cache = new ArrayCache();
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->cache);

		$this->service = new LtiAgsService(
			$this->resolver,
			$this->createMock(LtiLaunchService::class),
			$this->keyService,
			$this->authentication,
			$this->callService,
			$this->createMock(CloudEventEmitterInterface::class),
			$cacheFactory,
			new NullLogger(),
		);
	}//end setUp()

	/**
	 * Build an entity with a uuid and data.
	 *
	 * @param string $uuid The uuid.
	 * @param array $data The object data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);
		return $entity;
	}//end entity()

	/**
	 * A tool without any deployment cannot be issued an unnamed-deployment token.
	 *
	 * @return void
	 */
	public function testToolWithoutDeploymentIsRefused(): void {
		$this->resolver->method('findDeploymentsForTool')->with(toolUuid: 'tool-1')->willReturn([]);

		try {
			(new ReflectionMethod(LtiAgsService::class, 'tokenDeployment'))->invoke($this->service, 'tool-1', null);
			$this->fail('Expected an LtiValidationException.');
		} catch (LtiValidationException $e) {
			$this->assertSame('The asserting tool has no deployment', $e->getMessage());
			$this->assertSame(400, $e->getHttpStatus());
		}
	}//end testToolWithoutDeploymentIsRefused()

	/**
	 * A cached token entry that is not a JSON object resolves to null.
	 *
	 * @return void
	 */
	public function testUndecodableCachedTokenResolvesToNull(): void {
		$this->cache->set('token:abc', 'not-json');
		$this->assertNull($this->service->resolveAccessToken('abc'));

		$this->cache->set('token:def', '{"deploymentUuid":"dep-1"}');
		$this->assertSame(['deploymentUuid' => 'dep-1'], $this->service->resolveAccessToken('def'));
	}//end testUndecodableCachedTokenResolvesToNull()

	/**
	 * A correctly scoped score for a deployment that no longer exists is refused.
	 *
	 * @return void
	 */
	public function testScoreForUnknownDeploymentIsRefused(): void {
		$this->cache->set('token:tok', json_encode(['deploymentUuid' => 'dep-gone', 'toolUuid' => 'tool-1', 'scopes' => [LtiAgsService::SCOPE_SCORE]]));
		$this->resolver->method('findDeploymentByUuid')->willReturn(null);

		try {
			$this->service->receiveScore('tok', 'dep-gone', 'line-1', ['scoreGiven' => 1]);
			$this->fail('Expected an LtiValidationException.');
		} catch (LtiValidationException $e) {
			$this->assertSame('Unknown lti_deployment', $e->getMessage());
			$this->assertSame(400, $e->getHttpStatus());
		}
	}//end testScoreForUnknownDeploymentIsRefused()

	/**
	 * A successful pull dispatches a GET with the platform's token and answers status and body.
	 *
	 * @return void
	 */
	public function testReadResultDispatchesAuthorisedGet(): void {
		$this->resolver->method('findDeploymentByUuid')->willReturn($this->entity('dep-1', ['ltiPlatformId' => 'plat-1']));
		$this->resolver->method('findRegistrationByUuid')->willReturn(
			$this->entity('plat-1', ['clientId' => 'client-1', 'authTokenUrl' => 'https://lms.example.org/token'])
		);
		$this->keyService->method('getActiveKeyEntry')->willReturn(['privateKeySecret' => 'cGVt']);
		$this->authentication->expects($this->once())->method('fetchOAuthTokens')
			->with($this->callback(static fn (array $config): bool => $config['scope'] === LtiAgsService::SCOPE_RESULT && $config['client_id'] === 'client-1'))
			->willReturn('platform-token');
		$this->callService->expects($this->once())->method('call')
			->with($this->anything(), $this->anything(), 'GET')
			->willReturn($this->entity('log-1', ['response' => ['statusCode' => 200, 'body' => '[]']]));

		$result = $this->service->readResult('dep-1', 'https://lms.example.org/lineitems/1');

		$this->assertSame(['statusCode' => 200, 'body' => '[]'], $result);
	}//end testReadResultDispatchesAuthorisedGet()
}//end class
