<?php

/**
 * Unit tests for SourceTestService (connection-registry, umbrella D7).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/connection-registry/spec.md#requirement-the-health-job-probes-linked-sources-every-hour-req-conn-005
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\NextcloudFolderFiles;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\SourceTestService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The shared test call: persistLog false, and three readable outcomes.
 */
class SourceTestServiceTest extends TestCase {

	/**
	 * A source entity.
	 *
	 * @return ObjectEntity
	 */
	private function source(): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('s-1');
		$source->setObject(['location' => 'https://example.nl']);

		return $source;
	}//end source()

	/**
	 * A call log entity.
	 *
	 * @param array<string,mixed> $data The log data.
	 *
	 * @return ObjectEntity
	 */
	private function callLog(array $data): ObjectEntity {
		$log = new ObjectEntity();
		$log->setObject($data);

		return $log;
	}//end callLog()

	/**
	 * A response comes back with its code, and no call log is persisted. The
	 * call carries no ExecutionTraceContext (the null before persistLog), so an
	 * ad-hoc test call records no trace.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-an-ad-hoc-source-test-call-outside-any-entry-point-produces-no-trace
	 */
	public function testResponseOutcome(): void {
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->expects($this->once())->method('call')
			->with($this->anything(), '', 'GET', [], false, true, false, false, false, null, null, false)
			->willReturn($this->callLog(data: ['response' => ['statusCode' => 503, 'statusMessage' => 'Service Unavailable']]));

		$service = new SourceTestService(callService: $callService, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$outcome = $service->run($this->source());

		$this->assertSame(expected: SourceTestService::OUTCOME_RESPONSE, actual: $outcome['outcome']);
		$this->assertSame(expected: 503, actual: $outcome['statusCode']);
		$this->assertSame(expected: 'Service Unavailable', actual: $outcome['statusMessage']);
	}//end testResponseOutcome()

	/**
	 * An early-exit log without a response is its own outcome.
	 *
	 * @return void
	 */
	public function testNoResponseOutcome(): void {
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->method('call')->willReturn($this->callLog(data: ['statusCode' => 409, 'statusMessage' => 'Source is disabled']));

		$service = new SourceTestService(callService: $callService, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$outcome = $service->run($this->source());

		$this->assertSame(expected: SourceTestService::OUTCOME_NO_RESPONSE, actual: $outcome['outcome']);
		$this->assertSame(expected: 409, actual: $outcome['statusCode']);
	}//end testNoResponseOutcome()

	/**
	 * An exception is caught, logged and returned as failed.
	 *
	 * @return void
	 */
	public function testFailedOutcome(): void {
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->method('call')->willThrowException(new \RuntimeException('connection refused'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$outcome = (new SourceTestService(callService: $callService, logger: $logger))->run($this->source());

		$this->assertSame(expected: SourceTestService::OUTCOME_FAILED, actual: $outcome['outcome']);
		$this->assertSame(expected: 'connection refused', actual: $outcome['error']);
		$this->assertNull(actual: $outcome['statusCode']);
	}//end testFailedOutcome()

	/**
	 * A folder in Nextcloud Files is tested through its files, with no HTTP call.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-folder-in-nextcloud-files-is-a-watched-source-req-sftp-003
	 */
	public function testAFolderSourceIsTestedThroughItsFiles(): void {
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->expects($this->never())->method('call');
		$folder = $this->getMockBuilder(className: NextcloudFolderFiles::class)->disableOriginalConstructor()->onlyMethods(['test'])->getMock();
		$folder->method('test')->willReturnOnConsecutiveCalls(
			['ok' => false, 'message' => 'The folder "/Woo/inkomend" does not exist in the Files of the source\'s owner.'],
			['ok' => true, 'message' => 'The folder /Woo/inkomend holds 2 files.']
		);
		$source = new ObjectEntity();
		$source->setUuid('s-2');
		$source->setObject(['type' => 'nextcloud-folder', 'configuration' => ['ownerUid' => 'woo-intake', 'rootPath' => 'Woo/inkomend']]);
		$logger  = $this->createMock(originalClassName: LoggerInterface::class);
		$service = new SourceTestService(callService: $callService, logger: $logger, folderFiles: $folder);

		$failed = $service->run(source: $source);
		$passed = $service->run(source: $source);

		$this->assertSame(expected: [SourceTestService::OUTCOME_FAILED, null], actual: [$failed['outcome'], $failed['statusCode']]);
		$this->assertStringContainsString(needle: '/Woo/inkomend', haystack: $failed['error']);
		$this->assertSame(
			expected: [SourceTestService::OUTCOME_RESPONSE, 200, 'The folder /Woo/inkomend holds 2 files.'],
			actual: [$passed['outcome'], $passed['statusCode'], $passed['statusMessage']]
		);
	}//end testAFolderSourceIsTestedThroughItsFiles()

	/**
	 * A test without an endpoint calls the source's `configuration.probeEndpoint`;
	 * without one, or with a value that is not a path on the source, the root.
	 * An explicit endpoint is called as given.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-integriq-ships-a-passwork-source-template-req-pwk-002
	 */
	public function testNoEndpointCallsTheProbeEndpointAndAnExplicitOneWins(): void {
		$called = [];
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->method('call')->willReturnCallback(
			function (ObjectEntity $source, string $endpoint) use (&$called): ObjectEntity {
				$called[] = $endpoint;
				return $this->callLog(data: ['response' => ['statusCode' => 200, 'statusMessage' => 'OK']]);
			}
		);
		$service = new SourceTestService(callService: $callService, logger: $this->createMock(originalClassName: LoggerInterface::class));

		foreach (['/work-attributes', null, 'https://elsewhere.example/api', '//elsewhere.example/api', ['/api']] as $probeEndpoint) {
			$service->run(source: $this->probedSource(configuration: ['probeEndpoint' => $probeEndpoint]));
		}

		$service->run(source: $this->probedSource(configuration: ['probeEndpoint' => '/work-attributes']), endpoint: '/worklogs');

		$this->assertSame(expected: ['/work-attributes', '', '', '', '', '/worklogs'], actual: $called);
	}//end testNoEndpointCallsTheProbeEndpointAndAnExplicitOneWins()

	/**
	 * A probe that expects a body field reads a 2xx answer without it as refused.
	 *
	 * An expired Jira token answers `/rest/api/3/myself` with 404 and a proxy or login
	 * page can answer 200 with no account; only a body with `accountId` passes. The
	 * expectation belongs to the probe endpoint, so an explicit endpoint skips it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-jira-probe-passes-only-on-a-real-account-req-jts-002
	 */
	public function testProbeExpectsTheNamedBodyField(): void {
		$answers = [];
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->method('call')->willReturnCallback(
			function () use (&$answers): ObjectEntity {
				[$code, $body] = array_shift($answers);
				return $this->callLog(data: ['response' => ['statusCode' => $code, 'statusMessage' => '', 'body' => $body]]);
			}
		);
		$service = new SourceTestService(callService: $callService, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$jira = $this->probedSource(configuration: ['probeEndpoint' => '/rest/api/3/myself', 'probeExpect' => ['bodyHas' => 'accountId']]);

		$answers = [[200, '{"accountId":"a-1"}'], [200, '{}'], [404, ''], [200, '{}']];
		$account = $service->run(source: $jira);
		$empty = $service->run(source: $jira);
		$expired = $service->run(source: $jira);
		$explicit = $service->run(source: $jira, endpoint: '/rest/api/3/search/jql');

		$this->assertSame(expected: [SourceTestService::OUTCOME_RESPONSE, 200], actual: [$account['outcome'], $account['statusCode']]);
		$this->assertSame(
			expected: [SourceTestService::OUTCOME_REFUSED, 200, 'The source answered with HTTP 200 without `accountId`: the credential was not accepted.'],
			actual: [$empty['outcome'], $empty['statusCode'], $empty['error']]
		);
		$this->assertSame(expected: [SourceTestService::OUTCOME_RESPONSE, 404], actual: [$expired['outcome'], $expired['statusCode']]);
		$this->assertSame(expected: SourceTestService::OUTCOME_RESPONSE, actual: $explicit['outcome']);
	}//end testProbeExpectsTheNamedBodyField()

	/**
	 * Probe steps run in order; the test passes only when every step passes, and a failing step is named.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-connection-test-uses-the-sources-probe-req-src-probe
	 */
	public function testProbeStepsMustAllPass(): void {
		$answers = [];
		$called = [];
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->method('call')->willReturnCallback(
			function (ObjectEntity $source, string $endpoint, string $method) use (&$answers, &$called): ObjectEntity {
				$called[] = $method . ' ' . $endpoint;
				[$code, $body] = array_shift($answers);
				return $this->callLog(data: ['response' => ['statusCode' => $code, 'statusMessage' => '', 'body' => $body]]);
			}
		);
		$service = new SourceTestService(callService: $callService, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$source = $this->probedSource(
			configuration: [
				'probeEndpoint' => '/ignored',
				'probeSteps' => [
					['endpoint' => '/app', 'bodyHas' => 'id'],
					['endpoint' => 'https://elsewhere.example/x'],
					['endpoint' => '/installation/repositories', 'method' => 'get', 'expect' => ['bodyHas' => 'total_count']],
				],
			]
		);

		$answers = [[200, '{"id":1}'], [200, '{"total_count":3}']];
		$passed = $service->run(source: $source);
		$this->assertSame(expected: ['GET /app', 'GET /installation/repositories'], actual: $called);
		$this->assertSame(expected: [SourceTestService::OUTCOME_RESPONSE, 200], actual: [$passed['outcome'], $passed['statusCode']]);

		$called = [];
		$answers = [[200, '{"id":1}'], [200, '{"total_count":0}']];
		$refused = $service->run(source: $source);
		$this->assertSame(expected: SourceTestService::OUTCOME_REFUSED, actual: $refused['outcome']);
		$this->assertStringStartsWith(prefix: 'Probe step 2 (GET /installation/repositories) did not pass: ', string: $refused['error']);

		$called = [];
		$answers = [[401, '']];
		$denied = $service->run(source: $source);
		$this->assertSame(expected: ['GET /app'], actual: $called);
		$this->assertSame(expected: 'Probe step 1 (GET /app) did not pass: the source answered with HTTP 401.', actual: $denied['error']);

		$none = $service->run(source: $this->probedSource(configuration: ['probeSteps' => [['endpoint' => 'https://x.example']]]));
		$this->assertSame(expected: SourceTestService::OUTCOME_FAILED, actual: $none['outcome']);
	}//end testProbeStepsMustAllPass()

	/**
	 * A probe step whose endpoint uses an empty source setting is not called: the
	 * test fails and names the setting, instead of reporting the API's 404.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-connection-test-uses-the-sources-probe-req-src-probe
	 */
	public function testAProbeStepWithAnEmptySettingNamesIt(): void {
		$called = [];
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->method('call')->willReturnCallback(
			function (ObjectEntity $source, string $endpoint, string $method) use (&$called): ObjectEntity {
				$called[] = $method . ' ' . $endpoint;
				return $this->callLog(data: ['response' => ['statusCode' => 200, 'statusMessage' => '', 'body' => '{"login":"x"}']]);
			}
		);
		$service = new SourceTestService(callService: $callService, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$steps = [
			['endpoint' => '/user', 'bodyHas' => 'login'],
			['endpoint' => '/orgs/{{ source.configuration.webhook.variables.organisation }}', 'bodyHas' => 'login'],
		];

		$unset = $service->run(source: $this->probedSource(configuration: ['probeSteps' => $steps, 'webhook' => ['variables' => ['organisation' => ' ']]]));
		$this->assertSame(expected: ['GET /user'], actual: $called);
		$this->assertSame(expected: SourceTestService::OUTCOME_FAILED, actual: $unset['outcome']);
		$setting = 'source.configuration.webhook.variables.organisation';
		$this->assertSame(
			expected: 'Probe step 2 (GET /orgs/{{ ' . $setting . ' }}) needs `' . $setting . '`, which is empty: set it on the source first.',
			actual: $unset['error']
		);

		$missing = $service->run(source: $this->probedSource(configuration: ['probeSteps' => $steps]));
		$this->assertSame(expected: SourceTestService::OUTCOME_FAILED, actual: $missing['outcome']);

		$called = [];
		$filled = ['probeSteps' => $steps, 'webhook' => ['variables' => ['organisation' => 'acme']]];
		$set = $service->run(source: $this->probedSource(configuration: $filled));
		$this->assertSame(expected: 2, actual: count($called));
		$this->assertSame(expected: SourceTestService::OUTCOME_RESPONSE, actual: $set['outcome']);
	}//end testAProbeStepWithAnEmptySettingNamesIt()

	/**
	 * A source with probe settings.
	 *
	 * @param array<string,mixed> $configuration The source configuration.
	 *
	 * @return ObjectEntity
	 */
	private function probedSource(array $configuration): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('s-probe');
		$source->setObject(['location' => 'https://example.nl', 'configuration' => $configuration]);

		return $source;
	}//end probedSource()
}//end class
