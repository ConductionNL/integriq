<?php

/**
 * Unit tests for DisableOriRuledEndpoints: the seeded ruled ORI endpoints are switched off once.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoint-can-be-switched-off-without-being-deleted-req-ep-015
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\DisableOriRuledEndpoints;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * DisableOriRuledEndpoints over a fake endpoint store.
 */
final class DisableOriRuledEndpointsTest extends TestCase {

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
	 * Five seeded endpoints: the four ruled ones and one other.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->stored = [
			'u-persons' => ['slug' => 'ori-parity-persons', 'endpoint' => 'ori-parity/v1/persons/{{id}}'],
			'u-memberships' => ['slug' => 'ori-parity-memberships', 'endpoint' => 'ori-parity/v1/memberships/{{id}}'],
			'u-votes' => ['slug' => 'ori-parity-votes', 'endpoint' => 'ori-parity/v1/votes/{{id}}'],
			'u-voteevents' => ['slug' => 'ori-parity-voteevents', 'endpoint' => 'ori-parity/v1/voteevents/{{id}}'],
			'u-motions' => ['slug' => 'ori-parity-motions', 'endpoint' => 'ori-parity/v1/motions/{{id}}'],
		];
	}

	/**
	 * The four ruled endpoints are switched off; the others are untouched.
	 *
	 * @return void
	 */
	public function testTheSeededPersonAndMembershipEndpointsAreSwitchedOff(): void {
		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));

		$this->assertFalse(condition: $this->stored['u-persons']['enabled']);
		$this->assertFalse(condition: $this->stored['u-memberships']['enabled']);
		$this->assertFalse(condition: $this->stored['u-votes']['enabled']);
		$this->assertFalse(condition: $this->stored['u-voteevents']['enabled']);
		$this->assertArrayNotHasKey(key: 'enabled', array: $this->stored['u-motions'], message: 'Only the ruled endpoints are touched.');
		$this->assertSame(
			expected: 'ori-parity/v1/persons/{{id}}',
			actual: $this->stored['u-persons']['endpoint'],
			message: 'The rest of the endpoint is kept.'
		);
		$this->assertTrue(condition: $this->config[DisableOriRuledEndpoints::MARKER_KEY]);
	}

	/**
	 * Once run, the step leaves an endpoint an administrator switched back on.
	 *
	 * @return void
	 */
	public function testALaterUpgradeLeavesAnAdministratorsChoiceAlone(): void {
		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));
		$this->stored['u-persons']['enabled'] = true;
		$saves = $this->saves;

		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));

		$this->assertTrue(condition: $this->stored['u-persons']['enabled']);
		$this->assertSame(expected: $saves, actual: $this->saves);
	}

	/**
	 * An endpoint that is already off is not saved again.
	 *
	 * @return void
	 */
	public function testAnEndpointAlreadyOffIsNotSavedAgain(): void {
		$this->stored['u-persons']['enabled'] = false;
		$this->stored['u-memberships']['enabled'] = false;
		$this->stored['u-votes']['enabled'] = false;
		$this->stored['u-voteevents']['enabled'] = false;

		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));

		$this->assertSame(expected: 0, actual: $this->saves);
		$this->assertTrue(condition: $this->config[DisableOriRuledEndpoints::MARKER_KEY]);
	}

	/**
	 * A failed save warns and leaves the marker unset, so the next upgrade retries.
	 *
	 * @return void
	 */
	public function testAFailedSaveLeavesTheMarkerUnsetSoTheNextUpgradeRetries(): void {
		$this->saveFails = true;
		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method('warning');

		$this->repair()->run(output: $output);

		$this->assertArrayNotHasKey(key: DisableOriRuledEndpoints::MARKER_KEY, array: $this->config);
	}

	/**
	 * The repair step over the fake store; findAll honours the slug filter.
	 *
	 * @return DisableOriRuledEndpoints
	 */
	private function repair(): DisableOriRuledEndpoints {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('findAll')->willReturnCallback(callback: 
			function (array $config = []): array {
				$this->assertSame(expected: 'integriq', actual: $config['filters']['register']);
				$this->assertSame(expected: 'endpoint', actual: $config['filters']['schema']);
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
		$objects->method('saveObject')->willReturnCallback(callback: 
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true): ObjectEntity {
				if ($this->saveFails === true) {
					throw new RuntimeException('database down');
				}
				$this->assertSame(expected: ['integriq', 'endpoint'], actual: [$options->target->register, $options->target->schema]);
				$this->assertFalse(condition: $_rbac);
				$this->stored[(string)$options->uuid] = $object;
				$this->saves++;
				return new ObjectEntity();
			}
		);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn(value: $objects);

		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(
			callback: fn (string $app, string $key, bool $default = false): bool => ($this->config[$key] ?? $default)
		);
		$appConfig->method('setValueBool')->willReturnCallback(callback: 
			function (string $app, string $key, bool $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		return new DisableOriRuledEndpoints(container: $container, appConfig: $appConfig);
	}
}
