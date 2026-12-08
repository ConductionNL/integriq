<?php

/**
 * Unit tests for AllowIntegriqOnBrokeredCredentials: credentials that allow the old app id also allow integriq.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\AllowIntegriqOnBrokeredCredentials;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * AllowIntegriqOnBrokeredCredentials over a fake credential store.
 */
final class AllowIntegriqOnBrokeredCredentialsTest extends TestCase {

	/**
	 * Stored credentials by uuid, in insertion order.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $stored = [];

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
	 * The page size findAll was asked for.
	 *
	 * @var array<int, int>
	 */
	private array $offsets = [];

	/**
	 * Four credentials: old id only, old id and another app, already migrated, and another app only.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->stored = [
			'c-old' => ['name' => 'github-publiccode', 'allowedApps' => ['openconnector']],
			'c-shared' => ['name' => 'shared', 'allowedApps' => ['dossiq', 'openconnector']],
			'c-done' => ['name' => 'done', 'allowedApps' => ['openconnector', 'integriq']],
			'c-other' => ['name' => 'pipelinq only', 'allowedApps' => ['pipelinq']],
		];
	}

	/**
	 * Every credential that allows the old id now also allows integriq; the old id stays.
	 *
	 * @return void
	 */
	public function testCredentialsThatAllowTheOldIdAlsoAllowIntegriq(): void {
		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));

		$this->assertSame(expected: ['openconnector', 'integriq'], actual: $this->stored['c-old']['allowedApps']);
		$this->assertSame(expected: ['dossiq', 'openconnector', 'integriq'], actual: $this->stored['c-shared']['allowedApps']);
		$this->assertSame(expected: 'github-publiccode', actual: $this->stored['c-old']['name'], message: 'The rest of the credential is kept.');
		$this->assertSame(expected: 2, actual: $this->saves);
	}

	/**
	 * A credential that already allows integriq, or never allowed the old id, is not saved.
	 *
	 * @return void
	 */
	public function testOtherCredentialsAreLeftAlone(): void {
		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));

		$this->assertSame(expected: ['openconnector', 'integriq'], actual: $this->stored['c-done']['allowedApps']);
		$this->assertSame(expected: ['pipelinq'], actual: $this->stored['c-other']['allowedApps']);
	}

	/**
	 * A second run changes nothing.
	 *
	 * @return void
	 */
	public function testASecondRunChangesNothing(): void {
		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));
		$saves = $this->saves;

		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));

		$this->assertSame(expected: $saves, actual: $this->saves);
	}

	/**
	 * More credentials than one page are all read.
	 *
	 * @return void
	 */
	public function testEveryPageIsRead(): void {
		$this->stored = [];
		for ($i = 0; $i < 450; $i++) {
			$this->stored['c-' . $i] = ['name' => 'n' . $i, 'allowedApps' => ['openconnector']];
		}

		$this->repair()->run(output: $this->createMock(originalClassName: IOutput::class));

		$this->assertSame(expected: [0, 200, 400], actual: $this->offsets);
		$this->assertSame(expected: 450, actual: $this->saves);
	}

	/**
	 * A failed save warns and never throws, so the install or upgrade goes on.
	 *
	 * @return void
	 */
	public function testAFailedSaveWarnsAndDoesNotThrow(): void {
		$this->saveFails = true;
		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method('warning');

		$this->repair()->run(output: $output);

		$this->assertSame(expected: ['openconnector'], actual: $this->stored['c-old']['allowedApps']);
	}

	/**
	 * The repair step over the fake store; findAll pages by limit and offset.
	 *
	 * @return AllowIntegriqOnBrokeredCredentials
	 */
	private function repair(): AllowIntegriqOnBrokeredCredentials {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('findAll')->willReturnCallback(callback:
			function (array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				$this->assertSame(expected: 'credential-broker', actual: $config['filters']['register']);
				$this->assertSame(expected: 'brokeredcredential', actual: $config['filters']['schema']);
				$this->assertFalse(condition: $_rbac);
				$this->offsets[] = $config['offset'];
				$found = [];
				foreach (array_slice($this->stored, $config['offset'], $config['limit'], true) as $uuid => $data) {
					$entity = new ObjectEntity();
					$entity->setUuid((string)$uuid);
					$entity->setObject($data);
					$found[] = $entity;
				}
				return ['results' => $found];
			}
		);
		$objects->method('saveObject')->willReturnCallback(callback:
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true): ObjectEntity {
				if ($this->saveFails === true) {
					throw new RuntimeException('database down');
				}
				$this->assertSame(expected: ['credential-broker', 'brokeredcredential'], actual: [$options->target->register, $options->target->schema]);
				$this->assertFalse(condition: $_rbac);
				$this->stored[(string)$options->uuid] = $object;
				$this->saves++;
				return new ObjectEntity();
			}
		);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn(value: $objects);

		return new AllowIntegriqOnBrokeredCredentials(container: $container);
	}
}
