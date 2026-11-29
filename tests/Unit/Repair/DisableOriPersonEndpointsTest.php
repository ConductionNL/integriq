<?php

/**
 * Unit tests for DisableOriPersonEndpoints: the seeded ORI person endpoints are switched off once.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoint-can-be-switched-off-without-being-deleted-req-ep-015
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\DisableOriPersonEndpoints;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * DisableOriPersonEndpoints over a fake endpoint store.
 */
final class DisableOriPersonEndpointsTest extends TestCase {

	/**
	 * Stored endpoints by uuid.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $stored = [];

	/**
	 * The app config values.
	 *
	 * @var array<string, bool>
	 */
	private array $config = [];

	/**
	 * Whether every save throws.
	 *
	 * @var bool
	 */
	private bool $saveFails = false;

	/**
	 * The saves made.
	 *
	 * @var int
	 */
	private int $saves = 0;

	/**
	 * Three seeded endpoints: the two person endpoints and one other.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->stored = [
			'u-persons' => ['slug' => 'ori-parity-persons', 'endpoint' => 'ori-parity/v1/persons/{{id}}'],
			'u-memberships' => ['slug' => 'ori-parity-memberships', 'endpoint' => 'ori-parity/v1/memberships/{{id}}'],
			'u-motions' => ['slug' => 'ori-parity-motions', 'endpoint' => 'ori-parity/v1/motions/{{id}}'],
		];
	}

	/**
	 * The two seeded person endpoints are switched off; the others are untouched.
	 *
	 * @return void
	 */
	public function testTheSeededPersonAndMembershipEndpointsAreSwitchedOff(): void {
		$this->repair()->run($this->createMock(IOutput::class));

		$this->assertFalse($this->stored['u-persons']['enabled']);
		$this->assertFalse($this->stored['u-memberships']['enabled']);
		$this->assertArrayNotHasKey('enabled', $this->stored['u-motions'], 'Only the two person endpoints are touched.');
		$this->assertSame('ori-parity/v1/persons/{{id}}', $this->stored['u-persons']['endpoint'], 'The rest of the endpoint is kept.');
		$this->assertTrue($this->config[DisableOriPersonEndpoints::MARKER_KEY]);
	}

	/**
	 * Once run, the step leaves an endpoint an administrator switched back on.
	 *
	 * @return void
	 */
	public function testALaterUpgradeLeavesAnAdministratorsChoiceAlone(): void {
		$this->repair()->run($this->createMock(IOutput::class));
		$this->stored['u-persons']['enabled'] = true;
		$saves = $this->saves;

		$this->repair()->run($this->createMock(IOutput::class));

		$this->assertTrue($this->stored['u-persons']['enabled']);
		$this->assertSame($saves, $this->saves);
	}

	/**
	 * An endpoint that is already off is not saved again.
	 *
	 * @return void
	 */
	public function testAnEndpointAlreadyOffIsNotSavedAgain(): void {
		$this->stored['u-persons']['enabled'] = false;
		$this->stored['u-memberships']['enabled'] = false;

		$this->repair()->run($this->createMock(IOutput::class));

		$this->assertSame(0, $this->saves);
		$this->assertTrue($this->config[DisableOriPersonEndpoints::MARKER_KEY]);
	}

	/**
	 * A failed save warns and leaves the marker unset, so the next upgrade retries.
	 *
	 * @return void
	 */
	public function testAFailedSaveLeavesTheMarkerUnsetSoTheNextUpgradeRetries(): void {
		$this->saveFails = true;
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning');

		$this->repair()->run($output);

		$this->assertArrayNotHasKey(DisableOriPersonEndpoints::MARKER_KEY, $this->config);
	}

	/**
	 * The repair step over the fake store; findAll honours the slug filter.
	 *
	 * @return DisableOriPersonEndpoints
	 */
	private function repair(): DisableOriPersonEndpoints {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				$this->assertSame('integriq', $config['filters']['register']);
				$this->assertSame('endpoint', $config['filters']['schema']);
				$found = [];
				foreach ($this->stored as $uuid => $data) {
					if ($data['slug'] === $config['filters']['slug']) {
						$entity = new ObjectEntity();
						$entity->setUuid($uuid);
						$entity->setObject($data);
						$found[] = $entity;
					}
				}
				return ['results' => $found];
			}
		);
		$objects->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true): ObjectEntity {
				if ($this->saveFails === true) {
					throw new RuntimeException('database down');
				}
				$this->assertSame(['integriq', 'endpoint'], [$options->target->register, $options->target->schema]);
				$this->assertFalse($_rbac);
				$this->stored[(string)$options->uuid] = $object;
				$this->saves++;
				return new ObjectEntity();
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('OCA\\OpenRegister\\Service\\ObjectService')->willReturn($objects);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(fn (string $app, string $key, bool $default = false): bool => ($this->config[$key] ?? $default));
		$appConfig->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		return new DisableOriPersonEndpoints($container, $appConfig);
	}
}
