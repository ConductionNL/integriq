<?php

/**
 * Tests for the repair step that keeps every source sending what it sent once request options and lifecycle settings are split.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Repair\SeparateSourceRequestOptions;
use OCA\Integriq\Service\Call\SourceConfiguration;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * SeparateSourceRequestOptions: the rules and the run.
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
 */
final class SeparateSourceRequestOptionsTest extends TestCase {

	/**
	 * Whether the run-once marker was set.
	 *
	 * @var boolean
	 */
	private bool $marked = false;

	/**
	 * A source with only declared keys and lifecycle settings is left alone.
	 *
	 * @return void
	 */
	public function testASourceWithNothingUnknownIsUnchanged(): void {
		$step = $this->stepWith($this->createMock(OrObjectService::class), $this->createMock(LoggerInterface::class));

		$this->assertNull($step->migrate(source: ['configuration' => ['headers' => ['A' => 'b'], 'webhook' => ['events' => []]]]));
		$this->assertNull($step->migrate(source: ['configuration' => []]));
		$this->assertNull($step->migrate(source: ['name' => 'no configuration']));
	}//end testASourceWithNothingUnknownIsUnchanged()

	/**
	 * Every listed source is read raw; only one with an unknown key is saved, and the log names keys, never values.
	 *
	 * @return void
	 */
	public function testRunCopiesUnknownKeysAndMarksDone(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturn(['results' => [['id' => 's-1'], ['id' => 's-2']], 'total' => 2]);
		$stored = [
			's-1' => $this->sourceEntity('s-1', ['id' => 's-1', 'configuration' => ['customHandlerOption' => 'secret-value', 'webhook' => ['events' => ['push']]]]),
			's-2' => $this->sourceEntity('s-2', ['id' => 's-2', 'configuration' => ['headers' => ['A' => 'b']]]),
		];
		$objects->method('find')->willReturnCallback(
			function (...$args) use ($stored) {
				$named = self::named('find', $args);
				$this->assertFalse($named['options']->render, 'read raw, so write-only values survive the save');
				return $stored[$named['id']];
			}
		);
		$saved = [];
		$objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved) {
				$saved = self::named('saveObject', $args);
				return $this->createMock(ObjectEntity::class);
			}
		);

		$logged = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(
			function (string $message, array $context = []) use (&$logged): void {
				$logged[] = $message . json_encode($context);
			}
		);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('1 source(s)'));

		$this->stepWith($objects, $logger)->run($output);

		$this->assertSame('s-1', $saved['options']->uuid);
		$this->assertTrue($saved['options']->policy->silent);
		$this->assertSame(['customHandlerOption' => 'secret-value'], $saved['object']['configuration']['request']);
		$this->assertSame(['events' => ['push']], $saved['object']['configuration']['webhook']);
		$this->assertArrayNotHasKey('id', $saved['object']);
		$this->assertTrue($this->marked, 'the marker is set once every source was handled');
		$this->assertCount(1, $logged);
		$this->assertStringContainsString('customHandlerOption', $logged[0]);
		$this->assertStringNotContainsString('secret-value', $logged[0]);
	}//end testRunCopiesUnknownKeysAndMarksDone()

	/**
	 * A source that cannot be saved leaves the marker unset, so the next upgrade retries.
	 *
	 * @return void
	 */
	public function testAFailureLeavesTheMarkerUnset(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturn([['id' => 's-1']]);
		$objects->method('find')->willReturn($this->sourceEntity('s-1', ['configuration' => ['custom' => 1]]));
		$objects->method('saveObject')->willThrowException(new RuntimeException('database down'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('could not separate'));

		$this->stepWith($objects, $logger)->run($this->createMock(IOutput::class));

		$this->assertFalse($this->marked);
	}//end testAFailureLeavesTheMarkerUnset()

	/**
	 * Once marked, the step reads nothing.
	 *
	 * @return void
	 */
	public function testAMarkedInstallIsLeftAlone(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->never())->method('findAll');

		$this->stepWith($objects, $this->createMock(LoggerInterface::class), true)->run($this->createMock(IOutput::class));
	}//end testAMarkedInstallIsLeftAlone()

	/**
	 * Without OpenRegister the step says so and does nothing.
	 *
	 * @return void
	 */
	public function testRunSkipsWithoutOpenRegister(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('not installed'));
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('not available'));

		$step = new SeparateSourceRequestOptions($container, $this->appConfig(false), $this->createMock(LoggerInterface::class), new SourceConfiguration());
		$step->run($output);

		$this->assertFalse($this->marked);
		$this->assertNotSame('', $step->getName());
	}//end testRunSkipsWithoutOpenRegister()

	/**
	 * An app config whose marker reads as given and records being set.
	 *
	 * @param boolean $marked The marker's current value.
	 *
	 * @return IAppConfig The app config.
	 */
	private function appConfig(bool $marked): IAppConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->with(AppIdentity::APP_ID, SeparateSourceRequestOptions::MARKER_KEY, false)->willReturn($marked);
		$appConfig->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value): bool {
				$this->marked = ($key === SeparateSourceRequestOptions::MARKER_KEY && $value === true);
				return true;
			}
		);

		return $appConfig;
	}//end appConfig()

	/**
	 * A step whose container hands out the given object service.
	 *
	 * @param OrObjectService $objects The object service.
	 * @param LoggerInterface $logger  The logger.
	 * @param boolean         $marked  Whether the marker is already set.
	 *
	 * @return SeparateSourceRequestOptions The step.
	 */
	private function stepWith(OrObjectService $objects, LoggerInterface $logger, bool $marked = false): SeparateSourceRequestOptions {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(OrObjectService::class)->willReturn($objects);

		return new SeparateSourceRequestOptions($container, $this->appConfig($marked), $logger, new SourceConfiguration());
	}//end stepWith()

	/**
	 * A mocked call's arguments by parameter name.
	 *
	 * @param string $method The object-service method.
	 * @param array  $args   The arguments the callback received.
	 *
	 * @return array<string, mixed> The arguments keyed by parameter name.
	 */
	private static function named(string $method, array $args): array {
		$named = [];
		foreach ((new ReflectionMethod(OrObjectService::class, $method))->getParameters() as $parameter) {
			if (array_key_exists($parameter->getPosition(), $args) === true) {
				$named[$parameter->getName()] = $args[$parameter->getPosition()];
			}
		}

		return $named;
	}//end named()

	/**
	 * A stored source, as OpenRegister returns it unrendered.
	 *
	 * @param string $uuid   The uuid.
	 * @param array  $object The source's data.
	 *
	 * @return ObjectEntity The entity.
	 */
	private function sourceEntity(string $uuid, array $object): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($object);

		return $entity;
	}//end sourceEntity()
}//end class
