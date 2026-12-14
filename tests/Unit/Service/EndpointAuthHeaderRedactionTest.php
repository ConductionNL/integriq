<?php

/**
 * Unit tests for integriq#2728: credential headers stay out of approval
 * snapshots and execution traces, and authentication denials are traced and
 * logged.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 * @spec openspec/specs/approval-workflow/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\EndpointRuleDispatch;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * The headers bag is keyed lower-case with `-` folded to `_` (getHeaders()).
 */
final class EndpointAuthHeaderRedactionTest extends TestCase {

	/**
	 * The credential checks.
	 *
	 * @var OpenRegisterCredentialBridge&MockObject
	 */
	private OpenRegisterCredentialBridge&MockObject $authorizationService;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The service under test, built without its constructor.
	 *
	 * @var EndpointService
	 */
	private EndpointService $service;

	/**
	 * Build the service with a bridge and logger double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if (class_exists('OC\AppFramework\Http') === false) {
			$this->markTestSkipped(
				message: 'Requires OC\AppFramework\Http (stubbed by tests/bootstrap.php when Nextcloud is absent).'
			);
		}

		$this->authorizationService = $this->createMock(originalClassName: OpenRegisterCredentialBridge::class);
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);

		$reflection = new ReflectionClass(EndpointService::class);
		$this->service = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('authorizationService')->setValue($this->service, $this->authorizationService);
		$reflection->getProperty('logger')->setValue($this->service, $this->logger);

	}//end setUp()

	/**
	 * Run one authentication rule through the traced pipeline step.
	 *
	 * @param EndpointRuleDispatch $context The run.
	 * @param array                $data    The pipeline data.
	 *
	 * @return mixed The rule's result.
	 */
	private function runAuthRule(EndpointRuleDispatch $context, array $data): mixed {
		$rule = new ObjectEntity();
		$rule->setObject(
			[
				'name' => 'gemeente-key',
				'type' => 'authentication',
				'configuration' => [
					'authentication' => ['type' => 'apikey', 'header' => 'X-Gemeente-Code', 'keys' => ['k-123' => 'gemeente']],
				],
			]
		);
		$context->rule = $rule;
		$context->endpointData = ['name' => 'zaken', 'endpoint' => 'zaken'];

		$method = (new ReflectionClass(EndpointService::class))->getMethod('runEndpointRule');

		return $method->invoke($this->service, $context, $data);

	}//end runAuthRule()

	/**
	 * A traced run with an empty step list.
	 *
	 * @return EndpointRuleDispatch
	 */
	private function tracedRun(): EndpointRuleDispatch {
		$context = new EndpointRuleDispatch();
		$context->trace = new ExecutionTraceContext(entryPoint: 'endpoint');

		return $context;

	}//end tracedRun()

	/**
	 * The configured custom header, which no credential name pattern matches,
	 * is redacted in the traced step (it used to land verbatim).
	 *
	 * @return void
	 */
	public function testTheConfiguredAuthHeaderIsRedactedInTheTrace(): void {
		$context = $this->tracedRun();

		$result = $this->runAuthRule(context: $context, data: ['headers' => ['x_gemeente_code' => 'k-123', 'accept' => 'application/json']]);

		$this->assertIsArray(actual: $result);
		$step = $context->trace->getSteps()[0];
		$this->assertSame(expected: 'success', actual: $step['status']);
		$this->assertNotSame(expected: 'k-123', actual: $step['input']['headers']['x_gemeente_code']);
		$this->assertSame(expected: 'application/json', actual: $step['input']['headers']['accept']);
		$this->assertSame(expected: ['x_gemeente_code'], actual: $context->authHeaders);

	}//end testTheConfiguredAuthHeaderIsRedactedInTheTrace()

	/**
	 * A refused call is traced as an `error` step with its status code, and logged.
	 *
	 * @return void
	 */
	public function testADenialIsTracedAsAnErrorAndLogged(): void {
		$context = $this->tracedRun();
		$this->logger->expects($this->once())->method('info')->with($this->stringContains(string: 'refused'));

		$result = $this->runAuthRule(context: $context, data: ['headers' => ['accept' => 'application/json']]);

		$this->assertInstanceOf(expected: JSONResponse::class, actual: $result);
		$this->assertSame(expected: 403, actual: $result->getStatus());
		$step = $context->trace->getSteps()[0];
		$this->assertSame(expected: 'error', actual: $step['status']);
		$this->assertSame(expected: 403, actual: $step['output']['statusCode']);

	}//end testADenialIsTracedAsAnErrorAndLogged()

	/**
	 * `anyOf` methods contribute their headers too, folded and once each.
	 *
	 * @return void
	 */
	public function testAnyOfHeadersAreNoted(): void {
		$context = new EndpointRuleDispatch();
		$context->noteAuthHeaders(
			ruleData: [
				'configuration' => [
					'authentication' => [
						'anyOf' => [
							['type' => 'apikey', 'header' => 'X-Gemeente-Code'],
							['type' => 'apikey', 'header' => 'x_gemeente_code'],
							['type' => 'jwt'],
						],
					],
				],
			]
		);

		$this->assertSame(expected: ['x_gemeente_code'], actual: $context->authHeaders);
		$this->assertSame(expected: ['x_gemeente_code', 'x-gemeente-code'], actual: $context->authHeaderSpellings());

	}//end testAnyOfHeadersAreNoted()

	/**
	 * Approval snapshots redact underscored credential headers (the hyphenated
	 * list never matched them) and the endpoint's configured auth header.
	 *
	 * @return void
	 */
	public function testApprovalSnapshotRedactsFoldedAndConfiguredHeaders(): void {
		$service = (new ReflectionClass(ApprovalService::class))->newInstanceWithoutConstructor();
		$strip = (new ReflectionClass(ApprovalService::class))->getMethod('stripSensitiveHeaders');

		$snapshot = [
			'requestOriginal' => [
				'headers' => [
					'x_api_key' => 'k',
					'proxy_authorization' => 'p',
					'X-Api-Key' => 'k2',
					'x_gemeente_code' => 'g',
					'accept' => 'application/json',
				],
			],
		];

		$result = $strip->invoke($service, $snapshot, ['x_gemeente_code']);
		$headers = $result['requestOriginal']['headers'];

		$this->assertSame(expected: '***redacted***', actual: $headers['x_api_key']);
		$this->assertSame(expected: '***redacted***', actual: $headers['proxy_authorization']);
		$this->assertSame(expected: '***redacted***', actual: $headers['X-Api-Key']);
		$this->assertSame(expected: '***redacted***', actual: $headers['x_gemeente_code']);
		$this->assertSame(expected: 'application/json', actual: $headers['accept']);

	}//end testApprovalSnapshotRedactsFoldedAndConfiguredHeaders()
}//end class
