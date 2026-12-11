<?php

/**
 * Tests for the move of a source's login from the deprecated fields into its configuration.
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

use OCA\Integriq\Repair\MigrateSourceLoginToConfiguration;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * The rules of MigrateSourceLoginToConfiguration::migrate().
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-logins-in-deprecated-fields-are-moved-into-configuration-req-sdl-002
 */
class MigrateSourceLoginToConfigurationTest extends TestCase {

	/**
	 * The step under test.
	 *
	 * @var MigrateSourceLoginToConfiguration
	 */
	private MigrateSourceLoginToConfiguration $step;

	/**
	 * Build the step.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->step = new MigrateSourceLoginToConfiguration(
			$this->createMock(ContainerInterface::class),
			$this->createMock(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * An API key moves into the header the source names, and the fields are cleared.
	 *
	 * @return void
	 */
	public function testAnApiKeyMovesIntoItsHeader(): void {
		$migrated = $this->step->migrate(
			source: ['auth' => 'apikey', 'apikey' => 'sleutel-123', 'authorizationHeader' => 'API-KEY', 'configuration' => ['headers.Accept' => '*/*']]
		);

		$this->assertSame('sleutel-123', $migrated['configuration']['headers']['API-KEY']);
		$this->assertSame('*/*', $migrated['configuration']['headers.Accept'], 'existing configuration is kept');
		$this->assertNull($migrated['apikey']);
		$this->assertNull($migrated['authorizationHeader']);
		$this->assertNull($migrated['auth']);
	}//end testAnApiKeyMovesIntoItsHeader()

	/**
	 * An API key without a header name goes in Authorization, as the engine sent it.
	 *
	 * @return void
	 */
	public function testAnApiKeyWithoutAHeaderNameGoesInAuthorization(): void {
		$migrated = $this->step->migrate(source: ['auth' => 'apikey', 'apikey' => 'sleutel-123']);

		$this->assertSame('sleutel-123', $migrated['configuration']['headers']['Authorization']);
	}//end testAnApiKeyWithoutAHeaderNameGoesInAuthorization()

	/**
	 * A Basic login moves into configuration.auth.
	 *
	 * @return void
	 */
	public function testABasicLoginMovesIntoConfigurationAuth(): void {
		$migrated = $this->step->migrate(source: ['auth' => 'basic', 'username' => 'koppeling', 'password' => 'geheim']);

		$this->assertSame(['koppeling', 'geheim'], $migrated['configuration']['auth']);
		$this->assertNull($migrated['username']);
		$this->assertNull($migrated['password']);
	}//end testABasicLoginMovesIntoConfigurationAuth()

	/**
	 * The deprecated headers move beneath what configuration already says.
	 *
	 * @return void
	 */
	public function testDeprecatedHeadersNeverOverwriteTheConfiguration(): void {
		$migrated = $this->step->migrate(
			source: [
				'headers' => ['X-Tenant' => 'oud', 'authorization' => 'oud', 'X-New' => 'nieuw'],
				'configuration' => ['headers.X-Tenant' => 'huidig', 'headers' => ['Authorization' => 'Bearer huidig']],
			]
		);

		$this->assertSame('huidig', $migrated['configuration']['headers.X-Tenant']);
		$this->assertSame('Bearer huidig', $migrated['configuration']['headers']['Authorization']);
		$this->assertArrayNotHasKey('X-Tenant', $migrated['configuration']['headers'], 'a header the dot key sets is not added twice');
		$this->assertArrayNotHasKey('authorization', $migrated['configuration']['headers'], 'header names are case-insensitive');
		$this->assertSame('nieuw', $migrated['configuration']['headers']['X-New']);
		$this->assertNull($migrated['headers']);
	}//end testDeprecatedHeadersNeverOverwriteTheConfiguration()

	/**
	 * A configured Basic login wins over the deprecated one.
	 *
	 * @return void
	 */
	public function testAConfiguredBasicLoginWins(): void {
		$migrated = $this->step->migrate(
			source: ['auth' => 'basic', 'username' => 'oud', 'password' => 'oud', 'configuration' => ['auth' => ['beheer', 'huidig']]]
		);

		$this->assertSame(['beheer', 'huidig'], $migrated['configuration']['auth']);
	}//end testAConfiguredBasicLoginWins()

	/**
	 * Nothing to move, nothing written; a key the broker holds is left alone; and a second run changes nothing.
	 *
	 * @return void
	 */
	public function testItIsIdempotentAndLeavesBrokeredKeysAlone(): void {
		$this->assertNull($this->step->migrate(source: ['name' => 'leeg', 'auth' => 'none', 'configuration' => []]));
		$this->assertNull($this->step->migrate(source: ['auth' => 'apikey', 'apikey' => ['credentialRef' => ['credentialId' => 'x']]]));
		$this->assertNull(
			$this->step->migrate(
				source: [
					'auth' => 'apikey',
					'apikey' => null,
					'configuration' => ['authentication' => ['apikey' => ['credentialRef' => ['credentialId' => 'x']]]],
				]
			),
			'a key the inline secret migration moved into the broker is left alone'
		);

		$once = $this->step->migrate(source: ['auth' => 'apikey', 'apikey' => 'sleutel-123', 'headers' => ['X-A' => 'b']]);
		$this->assertNull($this->step->migrate(source: $once), 'a migrated source has nothing left to move');
	}//end testItIsIdempotentAndLeavesBrokeredKeysAlone()

	/**
	 * A step whose container hands out the given object service.
	 *
	 * @param OrObjectService  $objects The object service.
	 * @param LoggerInterface  $logger  The logger.
	 *
	 * @return MigrateSourceLoginToConfiguration The step.
	 */
	private function stepWith(OrObjectService $objects, LoggerInterface $logger): MigrateSourceLoginToConfiguration {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(OrObjectService::class)->willReturn($objects);

		return new MigrateSourceLoginToConfiguration($container, $logger);
	}//end stepWith()

	/**
	 * A mocked call's arguments by parameter name.
	 *
	 * PHPUnit hands a callback the arguments by position, and the order
	 * differs between OpenRegister and the test stub, so map them by name.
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

	/**
	 * Every listed source is read raw; only one with a login to move is saved, under its own uuid.
	 *
	 * @return void
	 */
	public function testRunMovesTheLoginOfEverySourceThatHasOne(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturn(
			[
				$this->sourceEntity('s-1', []),
				['id' => 's-2'],
				['uuid' => 's-3'],
				['name' => 'no id at all'],
			]
		);
		$stored = [
			's-1' => $this->sourceEntity('s-1', ['id' => 's-1', 'auth' => 'apikey', 'apikey' => 'sleutel', 'authorizationHeader' => 'API-KEY']),
			's-2' => $this->sourceEntity('s-2', ['id' => 's-2', 'auth' => 'none', 'configuration' => []]),
			's-3' => null,
		];
		$objects->method('find')->willReturnCallback(
			function (...$args) use ($stored) {
				$named = self::named('find', $args);
				$this->assertFalse($named['options']->render, 'read raw, so the write-only key is intact');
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

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('1 source(s)'));

		$this->stepWith($objects, $this->createMock(LoggerInterface::class))->run($output);

		$this->assertSame('s-1', $saved['options']->uuid);
		$this->assertSame('source', $saved['options']->target->schema);
		$this->assertTrue($saved['options']->policy->silent);
		$this->assertFalse($saved['_rbac']);
		$this->assertSame('sleutel', $saved['object']['configuration']['headers']['API-KEY']);
		$this->assertArrayNotHasKey('id', $saved['object'], 'the id is not written back into the data');
	}//end testRunMovesTheLoginOfEverySourceThatHasOne()

	/**
	 * Without OpenRegister the step says so and does nothing.
	 *
	 * @return void
	 */
	public function testRunSkipsWithoutOpenRegister(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('not installed'));
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('skipping'));

		(new MigrateSourceLoginToConfiguration($container, $this->createMock(LoggerInterface::class)))->run($output);
	}//end testRunSkipsWithoutOpenRegister()

	/**
	 * A source list that cannot be read is logged, secret-free, and nothing is moved.
	 *
	 * @return void
	 */
	public function testRunLogsAListingFailure(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willThrowException(new RuntimeException('database down'));
		$objects->expects($this->never())->method('saveObject');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not list'),
			['exceptionClass' => RuntimeException::class]
		);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('info');

		$this->stepWith($objects, $logger)->run($output);
	}//end testRunLogsAListingFailure()

	/**
	 * One source that cannot be saved is logged with its uuid only, and does not stop the others.
	 *
	 * @return void
	 */
	public function testRunLogsASourceThatCannotBeSaved(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturn(['results' => [['id' => 's-1'], ['id' => 's-2']], 'total' => 2]);
		$objects->method('find')->willReturnCallback(
			fn (...$args) => $this->sourceEntity(
				self::named('find', $args)['id'],
				['id' => self::named('find', $args)['id'], 'auth' => 'basic', 'username' => 'u', 'password' => 'geheim']
			)
		);
		$objects->expects($this->exactly(2))->method('saveObject')->willReturnCallback(
			function (...$args) {
				if (self::named('saveObject', $args)['options']->uuid === 's-1') {
					throw new RuntimeException('geheim must never reach the log');
				}

				return $this->createMock(ObjectEntity::class);
			}
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not move'),
			['uuid' => 's-1', 'exceptionClass' => RuntimeException::class]
		);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('1 source(s)'));

		$this->stepWith($objects, $logger)->run($output);
	}//end testRunLogsASourceThatCannotBeSaved()

	/**
	 * The step names itself for the repair output.
	 *
	 * @return void
	 */
	public function testItHasAName(): void {
		$this->assertStringContainsString('source logins', $this->step->getName());
	}//end testItHasAName()

	/**
	 * A configuration that is not a map, or whose headers are not a map, is replaced by the moved login.
	 *
	 * @return void
	 */
	public function testAMalformedConfigurationOrHeaderMapStartsAfresh(): void {
		$migrated = $this->step->migrate(source: ['auth' => 'apikey', 'apikey' => 'sleutel-123', 'authorizationHeader' => 'API-KEY', 'configuration' => 'kapot']);
		$this->assertSame(['headers' => ['API-KEY' => 'sleutel-123']], $migrated['configuration']);

		$migrated = $this->step->migrate(source: ['headers' => ['X-A' => 'b'], 'configuration' => ['headers' => 'kapot']]);
		$this->assertSame(['headers' => ['X-A' => 'b']], $migrated['configuration']);
		$this->assertNull($migrated['headers']);
	}//end testAMalformedConfigurationOrHeaderMapStartsAfresh()
}//end class
