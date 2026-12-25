<?php

/**
 * An endpoint whose rule pipeline holds an authentication rule is closed to a caller without a key.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\Endpoint\RuleOutcome;
use OCA\Integriq\Service\EndpointRuleDispatch;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * The before-rules answer the refusal, and the register/schema target is never reached.
 *
 * @spec openspec/specs/endpoint-runtime/spec.md#requirement-endpoints-answer-without-a-nextcloud-session-req-scb-005
 */
final class EndpointAuthenticationClosesTest extends TestCase {

	/**
	 * A caller without a key on an endpoint with an apikey authentication rule
	 * gets the rule's 403 refusal, and no object is read or written for the target.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-an-authentication-rule-closes-it
	 *
	 * @return void
	 */
	public function testACallerWithoutAKeyIsRefusedBeforeTheTarget(): void {
		$rule = new ObjectEntity();
		$rule->setUuid('r-auth');
		$rule->setObject(
			[
				'name' => 'key required',
				'type' => 'authentication',
				'timing' => 'before',
				'order' => 1,
				'configuration' => ['authentication' => ['type' => 'apikey', 'keys' => ['k1']]],
			]
		);

		$objects = $this->createMock(ORObjectService::class);
		$objects->method('find')->willReturnCallback(
			function (...$args) use ($rule): ObjectEntity {
				$id = (string)($args['id'] ?? $args[0]);
				if ($id !== 'r-auth') {
					$this->fail('the target was read: ' . $id);
				}

				return $rule;
			}
		);
		$objects->expects($this->never())->method('saveObject');
		$objects->expects($this->never())->method('findAll');

		$bridge = $this->createMock(OpenRegisterCredentialBridge::class);
		$bridge->expects($this->never())->method('authorizeApiKey');

		$reflection = new ReflectionClass(EndpointService::class);
		$service = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('orObjectService')->setValue($service, $objects);
		$reflection->getProperty('authorizationService')->setValue($service, $bridge);
		$reflection->getProperty('logger')->setValue($service, $this->createMock(LoggerInterface::class));

		$endpoint = new ObjectEntity();
		$endpoint->setUuid('e-1');
		$endpoint->setObject(['name' => 'things', 'targetType' => 'register/schema', 'targetId' => '20/111', 'rules' => ['r-auth']]);

		$request = $this->createMock(IRequest::class);
		$request->method('getId')->willReturn('req-1');
		$flowToken = new FlowToken();

		$rulesRun = EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $request, timing: 'before');
		$rulesRun->flowToken = $flowToken;
		$ruleResult = $reflection->getMethod('processRules')->invoke($service, $rulesRun, ['headers' => [], 'body' => []]);

		$response = $reflection->getMethod('dispatchAfterBeforeRules')->invoke(
			$service,
			$endpoint,
			$request,
			'things',
			$flowToken,
			new RuleOutcome(ruleResult: $ruleResult, enforceRateLimit: false)
		);

		$this->assertInstanceOf(Response::class, $response);
		$this->assertSame(403, $response->getStatus());
		$this->assertSame('forbidden', $response->getData()['error'] ?? null);
	}//end testACallerWithoutAKeyIsRefusedBeforeTheTarget()
}//end class
