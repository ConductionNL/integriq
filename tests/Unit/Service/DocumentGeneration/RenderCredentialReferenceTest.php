<?php

/**
 * A render names its credential by reference: no key is in a call argument or a log line.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\DocumentGeneration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\DocumentGeneration;

use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\DocumentGeneration\SmartDocumentsProvider;
use OCA\Integriq\Service\DocumentGeneration\XentialProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Renders through both vendor bindings, once answered and once unreachable.
 *
 * @spec openspec/specs/document-generation-vendor-adapter/spec.md#scenario-a-render-with-a-credential-reference
 */
final class RenderCredentialReferenceTest extends TestCase {

	/**
	 * Every argument the broker was given and every log line, as one string.
	 *
	 * @var array<int, mixed>
	 */
	private array $seen = [];

	/**
	 * A live source whose only authentication is a credential reference.
	 *
	 * @return array<string, mixed> The source configuration.
	 */
	private static function source(): array {
		return [
			'baseUrl' => 'https://vendor.example/v1',
			'mockMode' => false,
			'authentication' => ['credentialRef' => 'cred-1'],
		];
	}//end source()

	/**
	 * A broker that records what it is given and answers, or fails, as asked.
	 *
	 * @param boolean $reachable Whether the vendor answers.
	 *
	 * @return BrokeredCallService The double.
	 */
	private function broker(bool $reachable): BrokeredCallService {
		$broker = $this->getMockBuilder(BrokeredCallService::class)
			->disableOriginalConstructor()
			->onlyMethods(['hasCredentialRef', 'prepare', 'dispatch'])
			->getMock();
		$broker->method('hasCredentialRef')->willReturn(true);
		$broker->method('prepare')->willReturnCallback(
			function (array $config, array $sourceData, bool $asynchronous): array {
				$this->seen[] = ['prepare', $config, $sourceData, $asynchronous];
				return ['credentialId' => 'cred-1', 'actingUserId' => null];
			}
		);
		$broker->method('dispatch')->willReturnCallback(
			function (string $credentialId, ?string $actingUserId, string $method, string $url, array $config) use ($reachable): Response {
				$this->seen[] = ['dispatch', $credentialId, $actingUserId, $method, $url, $config];
				if ($reachable === false) {
					throw new RuntimeException('connection refused');
				}

				return new Response(200, [], '{"jobId":"job-1","status":"queued"}');
			}
		);

		return $broker;
	}//end broker()

	/**
	 * A logger that keeps every line.
	 *
	 * @return LoggerInterface The double.
	 */
	private function logger(): LoggerInterface {
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
			$logger->method($level)->willReturnCallback(
				function (string|\Stringable $message, array $context = []): void {
					$this->seen[] = ['log', (string)$message, $context];
				}
			);
		}

		return $logger;
	}//end logger()

	/**
	 * A render names the credential by id: the call carries the reference and the render body, and no key, header or token field,
	 * on a render the vendor answers and on one it cannot be reached for.
	 *
	 * @return void
	 */
	public function testARenderCarriesTheReferenceAndNoKeyInCallOrLog(): void {
		foreach ([true, false] as $reachable) {
			foreach (['xential', 'smartdocuments'] as $binding) {
				$this->seen = [];
				$broker     = $this->broker(reachable: $reachable);
				$provider   = ($binding === 'xential')
					? new XentialProvider(brokeredCallService: $broker, logger: $this->logger())
					: new SmartDocumentsProvider(brokeredCallService: $broker, logger: $this->logger());

				$provider->render(sourceConfiguration: self::source(), templateId: 'tpl-1', data: ['naam' => 'Jansen']);

				$dispatches = array_values(array_filter($this->seen, static fn (array $entry): bool => $entry[0] === 'dispatch'));
				$this->assertCount(1, $dispatches, $binding . ' made one brokered call.');
				[, $credentialId, , $method, , $config] = $dispatches[0];
				$this->assertSame(['cred-1', 'POST'], [$credentialId, $method]);
				$this->assertSame(['credentialRef' => 'cred-1'], $config['authentication'], 'The call names the credential and holds no key.');
				$this->assertSame(['Content-Type' => ['application/json']], $config['headers'], 'No Authorization header is set by the adapter.');

				$everything = (string)json_encode($this->seen);
				$this->assertDoesNotMatchRegularExpression('/authorization|bearer|api[_-]?key|secret|password|token/i', $everything, $binding . ' leaked credential material into a call argument or a log line.');
			}
		}
	}//end testARenderCarriesTheReferenceAndNoKeyInCallOrLog()
}//end class
