<?php

/**
 * AllowIntegriqOnBrokeredCredentials on rows it cannot or need not update.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\AllowIntegriqOnBrokeredCredentials;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Malformed rows and pages are skipped, never saved.
 */
#[CoversClass(AllowIntegriqOnBrokeredCredentials::class)]
final class AllowIntegriqOnBrokeredCredentialsEdgesTest extends TestCase {

	/**
	 * The repair over an object service answering one fixed page.
	 *
	 * @param mixed $page   What findAll answers.
	 * @param array $saved  Receives the uuids saved.
	 *
	 * @return AllowIntegriqOnBrokeredCredentials
	 */
	private function repair(mixed $page, array &$saved): AllowIntegriqOnBrokeredCredentials {
		$service = new class ($page, $saved) {
			/**
			 * @param mixed $page  The page.
			 * @param array $saved The saves.
			 */
			public function __construct(private mixed $page, private array &$saved) {
			}

			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): mixed {
				return $this->page;
			}

			public function saveObject(mixed $object, mixed $options = null, bool $_rbac = true, bool $_multitenancy = true): void {
				$this->saved[] = $options->uuid;
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($service);

		return new AllowIntegriqOnBrokeredCredentials(container: $container);
	}//end repair()

	/**
	 * A credential row object.
	 *
	 * @param mixed  $data The getObject() answer.
	 * @param string $uuid The uuid.
	 *
	 * @return object
	 */
	private function row(mixed $data, string $uuid): object {
		return new class ($data, $uuid) {
			/**
			 * @param mixed  $data The data.
			 * @param string $uuid The uuid.
			 */
			public function __construct(private mixed $data, private string $uuid) {
			}

			public function getObject(): mixed {
				return $this->data;
			}

			public function getUuid(): string {
				return $this->uuid;
			}
		};
	}//end row()

	/**
	 * The step has a name.
	 *
	 * @return void
	 */
	public function testName(): void {
		$saved = [];
		$this->assertSame(
			'Allow integriq on brokered credentials that allow its old app id',
			$this->repair(page: [], saved: $saved)->getName()
		);
	}//end testName()

	/**
	 * Scalars, rows without data, and rows without a uuid are skipped; only the good row is saved.
	 *
	 * @return void
	 */
	public function testMalformedRowsAreSkipped(): void {
		$saved = [];
		$page = [
			'results' => [
				'a string',
				new \stdClass(),
				$this->row(data: 'not-an-array', uuid: 'c-1'),
				$this->row(data: ['allowedApps' => ['openconnector']], uuid: ''),
				$this->row(data: ['allowedApps' => ['openconnector']], uuid: 'c-ok'),
			],
		];
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: allowed integriq on 1 brokered credential(s).');

		$this->repair(page: $page, saved: $saved)->run(output: $output);

		$this->assertSame(['c-ok'], $saved);
	}//end testMalformedRowsAreSkipped()

	/**
	 * A page that is not a list updates nothing.
	 *
	 * @return void
	 */
	public function testANonListPageUpdatesNothing(): void {
		$saved = [];
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: allowed integriq on 0 brokered credential(s).');

		$this->repair(page: ['results' => 'broken'], saved: $saved)->run(output: $output);

		$this->assertSame([], $saved);
	}//end testANonListPageUpdatesNothing()
}//end class
