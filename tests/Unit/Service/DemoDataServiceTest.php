<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace Unit\Service;

use OCA\Integriq\Service\DemoDataService;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * ADR-111 rule 1 — the shipped demo dataset.
 *
 * Every failure path here exists because the caller reports the outcome to an
 * operator who just asked for demo data: "nothing happened" must never be
 * presentable as success, so each one must THROW rather than return empty.
 */
class DemoDataServiceTest extends TestCase {
	private string $appPath;
	private IAppManager $appManager;
	private ContainerInterface $container;

	protected function setUp(): void {
		$this->appPath = sys_get_temp_dir() . '/or-demo-' . uniqid();
		mkdir($this->appPath . '/lib/Settings', 0777, true);

		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('getAppPath')->willReturn($this->appPath);
		$this->appManager->method('getAppVersion')->willReturn('1.2.3');
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$this->container = $this->createMock(ContainerInterface::class);
	}

	protected function tearDown(): void {
		FunctionShadow::reset();
		$file = $this->descriptor();
		if (is_file($file) === true) {
			unlink($file);
		}

		@rmdir($this->appPath . '/lib/Settings');
		@rmdir($this->appPath . '/lib');
		@rmdir($this->appPath);
	}

	private function descriptor(): string {
		return $this->appPath . '/lib/Settings/integriq_mock_register.json';
	}

	private function service(): DemoDataService {
		return new DemoDataService(
			$this->appManager,
			$this->container,
			$this->createMock(LoggerInterface::class)
		);
	}

	public function testIsAvailableIsFalseWithoutADescriptor(): void {
		$this->assertFalse($this->service()->isAvailable());
	}

	public function testIsAvailableIsTrueWithADescriptor(): void {
		file_put_contents($this->descriptor(), '{}');

		$this->assertTrue($this->service()->isAvailable());
	}

	public function testDecliningIsOfferedEvenWhenNoDatasetShips(): void {
		// 🔴 "NO THANKS" HAS TO BE SAYABLE. Every app in this fleet implemented a
		// `skip-demo-data` action that no manifest step could reach, so the step
		// stayed outstanding and CnAppRoot reopened the wizard over every page
		// unless the operator imported data they did not want.
		$choices = $this->service()->listChoices();

		$this->assertSame(['none'], array_column($choices, 'id'));
		$this->assertNotSame('', $choices[0]['description']);
		$this->assertNotSame('', $choices[0]['icon']);
	}

	public function testTheShippedDatasetIsOfferedWithTheCountItActuallyCarries(): void {
		// The card promises a number, so the number has to come from the file
		// that will be imported rather than from a manifest that could disagree
		// with it.
		file_put_contents(
			$this->descriptor(),
			json_encode(['components' => ['objects' => [['a' => 1], ['b' => 2], ['c' => 3]]]])
		);

		$choices = $this->service()->listChoices();

		$this->assertSame(['none', 'demo'], array_column($choices, 'id'));
		$this->assertSame(3, $choices[1]['objectCount']);
		$this->assertNotSame('', $choices[1]['label']);
		$this->assertNotSame('', $choices[1]['description']);
	}

	public function testAMalformedDescriptorOffersNothingRatherThanAnImportThatCannotRun(): void {
		file_put_contents($this->descriptor(), 'not json at all');

		$this->assertSame(['none'], array_column($this->service()->listChoices(), 'id'));
	}

	public function testTheOfferedDescriptionCarriesNoNumber(): void {
		// 🔴 THE WIZARD TRANSLATES A CARD'S DESCRIPTION BY LITERAL LOOKUP. A
		// count interpolated into the sentence would make it untranslatable and
		// leave a Dutch operator reading English. The count travels separately,
		// as `objectCount`.
		file_put_contents(
			$this->descriptor(),
			json_encode(['components' => ['objects' => [['a' => 1]]]])
		);

		$demo = $this->service()->listChoices()[1];

		$this->assertDoesNotMatchRegularExpression('/\d/', $demo['description']);
	}

	public function testADescriptorWithNoObjectsBlockOffersTheSetWithNoCount(): void {
		// A descriptor can ship schemas and no objects. That is a real dataset
		// with nothing to count, not a broken file, so it stays on offer.
		file_put_contents($this->descriptor(), json_encode(['components' => ['schemas' => []]]));

		$choices = $this->service()->listChoices();

		$this->assertSame(['none', 'demo'], array_column($choices, 'id'));
		$this->assertSame(0, $choices[1]['objectCount']);
	}

	public function testInstallThrowsWhenNoDatasetShips(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/No demo dataset/');

		$this->service()->install();
	}

	public function testInstallThrowsOnInvalidJson(): void {
		file_put_contents($this->descriptor(), 'not json at all');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/not valid JSON/');

		$this->service()->install();
	}

	public function testInstallNamesTheMissingAppWhenOpenRegisterIsAbsent(): void {
		file_put_contents($this->descriptor(), '{"components":{"objects":[]}}');
		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('getAppPath')->willReturn($this->appPath);
		$this->appManager->method('getInstalledApps')->willReturn([]);

		// 🔴 The message must NAME the missing app. Asking the container for a
		// class from an app that is not installed otherwise surfaces as an error
		// about a class the operator never mentioned.
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/OpenRegister/');

		$this->service()->install();
	}

	/**
	 * Only the objects reach the importer: the descriptor's schemas and register
	 * are integriq's own, and imported under the demo namespace they became a
	 * second set of schemas with the same slugs that held every demo object.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	public function testOnlyTheObjectsAreHandedToTheImporter(): void {
		file_put_contents(
			$this->descriptor(),
			json_encode(
				[
					'openapi' => '3.0.0',
					'components' => [
						'registers' => ['integriq' => ['slug' => 'integriq']],
						'schemas' => ['consumer' => ['slug' => 'consumer']],
						'objects' => [['@self' => ['register' => 'integriq', 'schema' => 'consumer'], 'name' => 'Demo']],
					],
				]
			)
		);

		$importer = new class {
			public array $data = [];

			public function importFromApp(string $appId, array $data, string $version, bool $force): array {
				$this->data = $data;

				return [];
			}
		};
		$this->container->method('get')->willReturn($importer);

		$this->service()->install();

		$this->assertSame(expected: ['objects'], actual: array_keys($importer->data['components']));
		$this->assertCount(expectedCount: 1, haystack: $importer->data['components']['objects']);
		$this->assertSame(expected: '3.0.0', actual: $importer->data['openapi']);
	}//end testOnlyTheObjectsAreHandedToTheImporter()

	/**
	 * The demo sources go in a second call, under integriq's own app id, with only
	 * their source objects, after the demo descriptor (connector-templates-not-sources D2).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-demo-sources-come-only-with-demo-data-req-cts-002
	 */
	public function testTheDemoSourcesAreImportedIntoIntegriqsOwnRegister(): void {
		file_put_contents($this->descriptor(), json_encode(['components' => ['objects' => [['name' => 'Demo']]]]));
		mkdir($this->appPath . '/lib/Settings/demo');
		$sources = $this->appPath . '/lib/Settings/demo/flow-node-demo-sources.json';
		file_put_contents(
			$sources,
			json_encode(
				[
					'components' => [
						'objects' => [
							['@self' => ['register' => 'integriq', 'schema' => 'source', 'slug' => 'demo-echo-api'], 'name' => 'Echo'],
							['@self' => ['register' => 'integriq', 'schema' => 'consumer', 'slug' => 'not-a-source'], 'name' => 'Other'],
						],
					],
				]
			)
		);

		$importer = new class {
			public array $calls = [];

			public function importFromApp(string $appId, array $data, string $version, bool $force): array {
				$this->calls[] = ['appId' => $appId, 'data' => $data, 'version' => $version, 'force' => $force];

				return [];
			}
		};
		$this->container->method('get')->willReturn($importer);

		try {
			$this->service()->install();
		} finally {
			unlink($sources);
			rmdir($this->appPath . '/lib/Settings/demo');
		}

		$this->assertCount(expectedCount: 2, haystack: $importer->calls);
		$this->assertSame(expected: 'integriq.demo', actual: $importer->calls[0]['appId']);
		$this->assertSame(expected: 'integriq', actual: $importer->calls[1]['appId']);
		$this->assertSame(expected: '1.2.3', actual: $importer->calls[1]['version']);
		$this->assertTrue(condition: $importer->calls[1]['force']);
		$this->assertSame(
			expected: ['demo-echo-api'],
			actual: array_column(array_column($importer->calls[1]['data']['components']['objects'], '@self'), 'slug')
		);
	}//end testTheDemoSourcesAreImportedIntoIntegriqsOwnRegister()

	public function testInstallCountsTheObjectsInTheFileNotTheImportersReply(): void {
		file_put_contents(
			$this->descriptor(),
			json_encode(['components' => ['objects' => [['a' => 1], ['b' => 2], ['c' => 3]]]])
		);

		// 🔴 THE PARAMETER NAMES ARE THE CONTRACT. install() calls this with
		// named arguments, so a fake whose parameters are named differently
		// fails at the call site rather than validating anything.
		$importer = new class {
			public array $seen = [];

			public function importFromApp(string $appId, array $data, string $version, bool $force): array {
				$this->seen = ['appId' => $appId, 'version' => $version, 'force' => $force];

				// Deliberately reports FEWER than the file holds: an object whose
				// schema does not resolve is skipped, and the operator is told
				// what was ASKED FOR so the discrepancy stays visible.
				return ['registers' => [1], 'schemas' => [1, 1]];
			}
		};
		$this->container->method('get')->willReturn($importer);

		$result = $this->service()->install();

		$this->assertSame(3, $result['objects']);
		$this->assertSame(1, $result['registers']);
		$this->assertSame(2, $result['schemas']);

		// Its own configuration namespace, so a demo import cannot mask — or be
		// masked by — a pending real configuration update.
		$this->assertSame('integriq.demo', $importer->seen['appId']);
		$this->assertTrue($importer->seen['force']);
	}

	/**
	 * The refusals name what is wrong, a descriptor without an objects list
	 * imports zero objects, and the import is logged with its counts.
	 *
	 * @return void
	 */
	public function testInstallRefusalsAndTheLoggedImport(): void {
		$messages = [];
		try {
			$this->service()->install();
		} catch (\RuntimeException $e) {
			$messages[] = $e->getMessage();
		}

		file_put_contents($this->descriptor(), '[1');
		try {
			$this->service()->install();
		} catch (\RuntimeException $e) {
			$messages[] = str_replace($this->appPath, '(app)', $e->getMessage());
		}

		$this->assertSame(
			[
				'No demo dataset ships with this app (/lib/Settings/integriq_mock_register.json not found).',
				'The demo dataset is not valid JSON: (app)/lib/Settings/integriq_mock_register.json',
			],
			$messages
		);

		file_put_contents($this->descriptor(), json_encode(['components' => ['objects' => 'not a list']]));
		$importer = new class {
			public array $seen = [];

			public function importFromApp(string $appId, array $data, string $version, bool $force): array {
				$this->seen = [$appId, $data, $version, $force];
				return ['registers' => 'x', 'schemas' => null];
			}
		};
		$this->container->method('get')->willReturn($importer);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')
			->with('[DemoDataService] imported demo data: 0 object(s), 1 register(s), 0 schema(s).', ['app' => 'integriq']);

		$result = (new DemoDataService($this->appManager, $this->container, $logger))->install();

		$this->assertSame(['objects' => 0, 'registers' => 1, 'schemas' => 0], $result);
		$this->assertSame(['integriq.demo', ['components' => ['objects' => 'not a list']], '1.2.3', true], $importer->seen);
	}//end testInstallRefusalsAndTheLoggedImport()

	public function testInstallThrowsWhenTheDescriptorCannotBeRead(): void {
		file_put_contents($this->descriptor(), json_encode(['components' => ['objects' => [['a' => 1]]]]));
		$descriptor = $this->descriptor();
		FunctionShadow::override(
			'file_get_contents',
			static fn (array $args, callable $real): string|false => $args[0] === $descriptor ? false : $real(...$args)
		);
		$this->container->expects($this->never())->method('get');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The demo dataset could not be read: ' . $descriptor);

		$this->service()->install();
	}
}

