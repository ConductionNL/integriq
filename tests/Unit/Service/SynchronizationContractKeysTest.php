<?php

/**
 * Unit tests for SynchronizationContractKeys — the identifiers a
 * synchronization's contracts are looked up under.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SynchronizationContractKeys;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Tests for the identifier resolution of a synchronization reference.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
 */
class SynchronizationContractKeysTest extends TestCase {

	private const UUID = '4f696e6a-50d9-4e2f-a92b-20060f602ef3';

	private const SLUG = 'xxllnc-convenanten';

	/**
	 * What OpenRegister answers per identifier; an identifier that is not listed does not exist.
	 *
	 * @var array<string, ObjectEntity|Throwable|null>
	 */
	private array $answers = [];

	/**
	 * The identifiers looked up in OpenRegister, in order.
	 *
	 * @var array<int, string>
	 */
	private array $lookups = [];

	/**
	 * The context of every warning logged.
	 *
	 * @var array<int, array>
	 */
	private array $warnings = [];

	/**
	 * The current time, in seconds.
	 *
	 * @var int
	 */
	private int $now = 1000;

	/**
	 * @var SynchronizationContractKeys
	 */
	private SynchronizationContractKeys $keys;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$orObjectService = ObjectServiceMockBuilder::make($this);
		$orObjectService->method('find')->willReturnCallback(
			function (string $id): ?ObjectEntity {
				$this->lookups[] = $id;
				$answer = (array_key_exists($id, $this->answers) === true ? $this->answers[$id] : new DoesNotExistException('Object not found'));
				if ($answer instanceof Throwable) {
					throw $answer;
				}

				return $answer;
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string $message, array $context = []): void {
				$this->warnings[] = $context;
			}
		);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->keys = new SynchronizationContractKeys($orObjectService, $logger, $timeFactory);
	}//end setUp()

	/**
	 * A reference without a confirmed answer is looked up once per minute, under itself only, until it resolves.
	 *
	 * @param Throwable|null $answer What OpenRegister answers for the reference.
	 * @param array<int, string> $errors The errors of the expected warnings.
	 *
	 * @return void
	 *
	 * @dataProvider unconfirmedAnswers
	 */
	public function testAnUnconfirmedReferenceIsRetriedAfterAMinute(?Throwable $answer, array $errors): void {
		$this->answers[self::SLUG] = $answer;

		for ($call = 0; $call < 1000; $call++) {
			$this->assertSame(['synchronizationId' => self::SLUG], $this->keys->widen(['synchronizationId' => self::SLUG]));
		}

		$this->answers[self::SLUG] = $this->synchronization();
		$this->now += 59;
		$this->assertSame([self::SLUG], $this->keys->forReference(self::SLUG));
		$this->assertSame([self::SLUG], $this->lookups);

		$this->now += 1;
		$this->assertSame([self::SLUG, self::UUID], $this->keys->forReference(self::SLUG));
		$this->assertSame($errors, array_column($this->warnings, 'error'));
		$this->assertSame(array_fill(0, count($errors), self::SLUG), array_column($this->warnings, 'reference'));
	}//end testAnUnconfirmedReferenceIsRetriedAfterAMinute()

	/**
	 * The answers that do not name one synchronization, and the errors they log.
	 *
	 * @return array<string, array{0: Throwable|null, 1: array<int, string>}>
	 */
	public static function unconfirmedAnswers(): array {
		return [
			'not found' => [new DoesNotExistException('Object not found'), []],
			'null' => [null, []],
			'ambiguous' => [new MultipleObjectsReturnedException('more than one object'), ['more than one object']],
			'database error' => [new RuntimeException('database gone'), ['database gone']],
		];
	}//end unconfirmedAnswers()

	/**
	 * A resolved reference is read once, however much later it is used again.
	 *
	 * @return void
	 */
	public function testAResolvedSlugReferenceIsReadOnce(): void {
		$this->answers[self::SLUG] = $this->synchronization();

		$this->keys->forReference(self::SLUG);
		$this->now += 86400;
		$this->keys->forReference(self::SLUG);

		$this->assertSame([self::SLUG], $this->lookups);
	}//end testAResolvedSlugReferenceIsReadOnce()

	/**
	 * A synchronization as OpenRegister returns it: its uuid as `id`, its metadata under `@self`.
	 *
	 * @param string $uuid The object's uuid.
	 * @param array $body The data properties.
	 * @param string|null $slug The slug OpenRegister looks the object up by.
	 *
	 * @return ObjectEntity
	 */
	private function synchronization(string $uuid = self::UUID, array $body = ['slug' => self::SLUG], ?string $slug = self::SLUG): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity($this, $body + ['id' => $uuid, '@self' => ['id' => $uuid, 'slug' => $slug]], $uuid);
	}//end synchronization()
}//end class
