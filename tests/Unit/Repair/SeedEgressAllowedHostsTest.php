<?php

/**
 * Unit tests: the hosts existing sources call are added to the egress allowlist once (integriq#1004).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\SeedEgressAllowedHosts;
use OCA\Integriq\Service\Security\EgressGuard;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * SeedEgressAllowedHosts.
 */
class SeedEgressAllowedHostsTest extends TestCase {

	/**
	 * App config values written, by key.
	 *
	 * @var array<string,string>
	 */
	private array $config = [];

	/**
	 * The repair step over the given sources, with DNS answered from a fixed table.
	 *
	 * @param array<int,mixed> $sources The sources OpenRegister lists.
	 * @param \Throwable|null $failure What listing the sources throws, if anything.
	 *
	 * @return SeedEgressAllowedHosts
	 */
	private function step(array $sources, ?\Throwable $failure = null): SeedEgressAllowedHosts {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->config[$key] ?? $default)
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		$objectService = $this->createMock(originalClassName: ObjectService::class);
		$objectService->method('findAll')->willReturn(['results' => $sources, 'total' => count($sources)]);
		if ($failure !== null) {
			$objectService = $this->createMock(originalClassName: ObjectService::class);
			$objectService->method('findAll')->willThrowException($failure);
		}

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($objectService);

		$guard = new class ($appConfig) extends EgressGuard {
			/**
			 * Fixed answers instead of DNS.
			 *
			 * @param string $host The host.
			 *
			 * @return array<int,string>
			 */
			protected function addressesOf(string $host): array {
				return match ($host) {
					'xwiki' => ['172.18.0.4'],
					'api.example.invalid' => ['93.184.216.34'],
					default => [$host],
				};
			}//end addressesOf()
		};

		return new SeedEgressAllowedHosts(
			container: $container,
			appConfig: $appConfig,
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			guard: $guard,
		);
	}//end step()

	/**
	 * Internal and plain-http hosts are allowed; public https, in-process and
	 * schemeless sources are left alone; the flag is set.
	 *
	 * @return void
	 */
	public function testOnlyRefusedHostsAreAllowed(): void {
		$this->config[EgressGuard::ALLOWED_HOSTS_KEY] = 'existing.example';

		$this->step(
			sources: [
				['location' => 'http://xwiki:8080/xwiki'],
				['location' => 'https://api.example.invalid/v1'],
				['location' => 'http://api.example.invalid/v1'],
				['location' => 'http://XWIKI:8080/other'],
				['location' => 'https://10.1.2.3', 'type' => 'case-system'],
				['location' => 'sftp.example.nl'],
				['location' => ''],
			]
		)->run($this->createMock(originalClassName: IOutput::class));

		$this->assertSame(
			expected: 'existing.example,xwiki,api.example.invalid',
			actual: $this->config[EgressGuard::ALLOWED_HOSTS_KEY]
		);
		$this->assertSame(expected: '1', actual: $this->config[SeedEgressAllowedHosts::SEEDED_KEY]);
	}//end testOnlyRefusedHostsAreAllowed()

	/**
	 * Once seeded, a later run adds nothing.
	 *
	 * @return void
	 */
	public function testItRunsOnce(): void {
		$this->config[SeedEgressAllowedHosts::SEEDED_KEY] = '1';

		$this->step(sources: [['location' => 'http://xwiki:8080/xwiki']])->run($this->createMock(originalClassName: IOutput::class));

		$this->assertArrayNotHasKey(key: EgressGuard::ALLOWED_HOSTS_KEY, array: $this->config);
	}//end testItRunsOnce()

	/**
	 * A list that already holds every host is left exactly as written.
	 *
	 * @return void
	 */
	public function testAListThatHasEveryHostIsUnchanged(): void {
		$this->assertSame(
			expected: ' xwiki , other',
			actual: SeedEgressAllowedHosts::mergedList(current: ' xwiki , other', hosts: ['xwiki'])
		);
	}//end testAListThatHasEveryHostIsUnchanged()

	/**
	 * The step names itself.
	 *
	 * @return void
	 */
	public function testName(): void {
		$this->assertSame(
			'Allow the hosts existing sources call on the outbound egress allowlist',
			$this->step(sources: [])->getName()
		);
	}//end testName()

	/**
	 * When the sources cannot be listed nothing is written and the step retries later.
	 *
	 * @return void
	 */
	public function testAFailingListDefersTheSeed(): void {
		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('could not be listed'));

		$this->step(sources: [], failure: new \RuntimeException('no OpenRegister'))->run($output);

		$this->assertArrayNotHasKey(key: SeedEgressAllowedHosts::SEEDED_KEY, array: $this->config);
		$this->assertArrayNotHasKey(key: EgressGuard::ALLOWED_HOSTS_KEY, array: $this->config);
	}//end testAFailingListDefersTheSeed()

	/**
	 * A source listed as an ObjectEntity is read through its object.
	 *
	 * @return void
	 */
	public function testAnObjectEntitySourceIsRead(): void {
		$entity = new \OCA\OpenRegister\Db\ObjectEntity();
		$entity->setObject(['location' => 'http://xwiki:8080/xwiki']);

		$this->step(sources: [$entity])->run($this->createMock(originalClassName: IOutput::class));

		$this->assertSame('xwiki', $this->config[EgressGuard::ALLOWED_HOSTS_KEY]);
	}//end testAnObjectEntitySourceIsRead()
}//end class
