<?php

/**
 * Unit tests for the NarrowEngineConfigWriteDefaults repair step.
 *
 * The step runs against the real ActionAuthService over an in-memory
 * IAppConfig, so each test asserts on the JSON actually stored.
 *
 * @category Test
 * @package  OCA\Integriq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\NarrowEngineConfigWriteDefaults;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\ObjectRightsService;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Integriq\Repair\NarrowEngineConfigWriteDefaults::class)]
final class NarrowEngineConfigWriteDefaultsTest extends TestCase {

	/**
	 * In-memory app config values, keyed by key.
	 *
	 * @var array<string, mixed>
	 */
	private array $store = [];

	/**
	 * Number of writes to the `actions` key.
	 *
	 * @var int
	 */
	private int $matrixWrites = 0;

	/**
	 * The step under test.
	 *
	 * @var NarrowEngineConfigWriteDefaults
	 */
	private NarrowEngineConfigWriteDefaults $step;

	/**
	 * Build the step over an in-memory IAppConfig.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store        = [];
		$this->matrixWrites = 0;

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => (string) ($this->store[$key] ?? $default)
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				if ($key === 'actions') {
					$this->matrixWrites++;
				}

				$this->store[$key] = $value;
				return true;
			}
		);
		$appConfig->method('getValueBool')->willReturnCallback(
			fn (string $app, string $key, bool $default = false): bool => (bool) ($this->store[$key] ?? $default)
		);
		$appConfig->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value): bool {
				$this->store[$key] = $value;
				return true;
			}
		);

		$actionAuth = new ActionAuthService($appConfig, $this->createMock(IGroupManager::class));
		$this->step = new NarrowEngineConfigWriteDefaults($actionAuth, $appConfig, $this->createMock(LoggerInterface::class));
	}//end setUp()

	/**
	 * Store a matrix as JSON.
	 *
	 * @param array<string, array<int, string>> $matrix The matrix.
	 *
	 * @return void
	 */
	private function givenMatrix(array $matrix): void {
		$this->store['actions'] = json_encode($matrix, JSON_THROW_ON_ERROR);
	}//end givenMatrix()

	/**
	 * Read the stored matrix back.
	 *
	 * @return array<string, array<int, string>>
	 */
	private function storedMatrix(): array {
		return json_decode((string) ($this->store['actions'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
	}//end storedMatrix()

	/**
	 * The old open seed of every engine-config write right.
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function oldSeed(): array {
		$matrix = [];
		foreach (NarrowEngineConfigWriteDefaults::SCHEMAS as $schema) {
			foreach (ObjectRightsService::VERBS as $verb) {
				$matrix['object.' . $schema . '.' . $verb] = ['admin', 'authenticated'];
			}
		}

		return $matrix;
	}//end oldSeed()

	/**
	 * Untouched write rights become admin-only; read and every other row are kept.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#scenario-an-upgrade-narrows-the-untouched-open-default
	 */
	public function testUntouchedWriteRightsAreNarrowed(): void {
		$this->givenMatrix(self::oldSeed() + ['object.api_product.update' => ['admin', 'authenticated'], 'job.run' => ['admin', 'ops']]);

		$this->step->run($this->createMock(IOutput::class));

		$matrix = $this->storedMatrix();
		foreach (NarrowEngineConfigWriteDefaults::SCHEMAS as $schema) {
			foreach (['create', 'update', 'delete'] as $verb) {
				$this->assertSame(['admin'], $matrix['object.' . $schema . '.' . $verb], $schema . '.' . $verb);
			}

			$this->assertSame(['admin', 'authenticated'], $matrix['object.' . $schema . '.read'], $schema . '.read');
		}

		$this->assertSame(['admin', 'authenticated'], $matrix['object.api_product.update']);
		$this->assertSame(['admin', 'ops'], $matrix['job.run']);
		$this->assertSame(1, $this->matrixWrites);
		$this->assertTrue($this->store[NarrowEngineConfigWriteDefaults::MARKER_KEY]);
	}//end testUntouchedWriteRightsAreNarrowed()

	/**
	 * A delegation an administrator made to a named group is never narrowed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#scenario-an-upgrade-narrows-the-untouched-open-default
	 */
	public function testADelegatedGroupIsKept(): void {
		$this->givenMatrix(['object.mapping.update' => ['admin', 'integratie-beheer'], 'object.job.create' => ['authenticated', 'admin']]);

		$this->step->run($this->createMock(IOutput::class));

		$matrix = $this->storedMatrix();
		$this->assertSame(['admin', 'integratie-beheer'], $matrix['object.mapping.update']);
		$this->assertSame(['admin'], $matrix['object.job.create']);
	}//end testADelegatedGroupIsKept()

	/**
	 * An absent row is left absent, so the register's admin-only block stays in force.
	 *
	 * @return void
	 */
	public function testAnAbsentRowIsNotAdded(): void {
		$this->givenMatrix(['job.run' => ['admin']]);

		$this->step->run($this->createMock(IOutput::class));

		$this->assertSame(0, $this->matrixWrites);
		$this->assertSame(['job.run' => ['admin']], $this->storedMatrix());
		$this->assertTrue($this->store[NarrowEngineConfigWriteDefaults::MARKER_KEY]);
	}//end testAnAbsentRowIsNotAdded()

	/**
	 * An empty matrix belongs to the seeding step; nothing is written, no marker.
	 *
	 * @return void
	 */
	public function testEmptyMatrixIsLeftAlone(): void {
		$this->step->run($this->createMock(IOutput::class));

		$this->assertSame(0, $this->matrixWrites);
		$this->assertArrayNotHasKey(NarrowEngineConfigWriteDefaults::MARKER_KEY, $this->store);
	}//end testEmptyMatrixIsLeftAlone()

	/**
	 * Every signed-in user granted again after the first run survives the next upgrade.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#scenario-an-upgrade-narrows-the-untouched-open-default
	 */
	public function testTheStepRunsOnce(): void {
		$this->givenMatrix(self::oldSeed());
		$this->step->run($this->createMock(IOutput::class));

		$matrix = $this->storedMatrix();
		$matrix['object.mapping.update'] = ['admin', 'authenticated'];
		$this->givenMatrix($matrix);
		$this->step->run($this->createMock(IOutput::class));

		$this->assertSame(['admin', 'authenticated'], $this->storedMatrix()['object.mapping.update']);
		$this->assertSame(1, $this->matrixWrites);
	}//end testTheStepRunsOnce()

	/**
	 * Applying the narrowed matrix keeps the register's admin-only writes on the schema.
	 *
	 * Without this step ApplyObjectRights reads the old open seed as untouched
	 * and drops every verb from the block, which OpenRegister reads as default-open.
	 *
	 * @return void
	 */
	public function testApplyingTheNarrowedMatrixKeepsTheLockdown(): void {
		$seed     = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/lib/actions.seed.json'), true, 512, JSON_THROW_ON_ERROR);
		$defaults = array_filter($seed['actions'], static fn (string $key): bool => str_starts_with($key, 'object.'), ARRAY_FILTER_USE_KEY);
		$lockdown = ['create' => ['admin'], 'read' => ['authenticated'], 'update' => ['admin'], 'delete' => ['admin']];

		$this->givenMatrix(self::oldSeed());
		$this->step->run($this->createMock(IOutput::class));
		$matrix = $this->storedMatrix();

		foreach (NarrowEngineConfigWriteDefaults::SCHEMAS as $schema) {
			$verbs = [];
			foreach (ObjectRightsService::VERBS as $verb) {
				$verbs[$verb] = $matrix['object.' . $schema . '.' . $verb];
			}

			$block = ObjectRightsService::authorizationFor(current: $lockdown, slug: $schema, verbs: $verbs, defaults: $defaults);
			foreach (['create', 'update', 'delete'] as $verb) {
				$this->assertSame(['admin'], $block[$verb], $schema . '.' . $verb);
			}

			$this->assertContains('authenticated', $block['read'], $schema . '.read');
		}
	}//end testApplyingTheNarrowedMatrixKeepsTheLockdown()

	/**
	 * The step names what it does.
	 *
	 * @return void
	 */
	public function testTheNameSaysWhatItDoes(): void {
		$this->assertSame('Make engine configuration writes admin-only where the default was never changed', $this->step->getName());
	}//end testTheNameSaysWhatItDoes()

	/**
	 * A row that is not a list of groups is not the old default and is kept.
	 *
	 * @return void
	 */
	public function testARowThatIsNotAListIsKept(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(false);
		$appConfig->expects($this->once())->method('setValueBool')->with('integriq', NarrowEngineConfigWriteDefaults::MARKER_KEY, true);
		$actionAuth = $this->createMock(ActionAuthServiceInterface::class);
		$actionAuth->method('getMatrix')->willReturn(['object.mapping.create' => 'admin', 'job.run' => ['admin']]);
		$actionAuth->expects($this->never())->method('setMatrix');

		(new NarrowEngineConfigWriteDefaults($actionAuth, $appConfig, $this->createMock(LoggerInterface::class)))->run($this->createMock(IOutput::class));
	}//end testARowThatIsNotAListIsKept()

	/**
	 * A matrix that cannot be written is warned about, logged, and the marker
	 * is not set so the next upgrade tries again.
	 *
	 * @return void
	 */
	public function testAMatrixThatCannotBeWrittenIsRetriedNextTime(): void {
		$appConfig  = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(false);
		$appConfig->expects($this->never())->method('setValueBool');
		$actionAuth = $this->createMock(ActionAuthServiceInterface::class);
		$actionAuth->method('getMatrix')->willReturn(['object.job.update' => ['authenticated', 'admin']]);
		$actionAuth->expects($this->once())->method('setMatrix')
			->with(['object.job.update' => ['admin']])
			->willThrowException(new \JsonException('Malformed UTF-8'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('[integriq] engine configuration write rights not narrowed: Malformed UTF-8');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('Could not narrow the engine configuration write rights: Malformed UTF-8');
		$output->expects($this->never())->method('info');

		(new NarrowEngineConfigWriteDefaults($actionAuth, $appConfig, $logger))->run($output);
	}//end testAMatrixThatCannotBeWrittenIsRetriedNextTime()
}//end class
