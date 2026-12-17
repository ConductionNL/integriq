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

	private const OTHER_UUID = '9b2d7c11-0c57-4d0e-8f4e-5a1f7f0f2c33';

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
			'database error' => [new RuntimeException('database gone'), ['database gone']],
		];
	}//end unconfirmedAnswers()

	/**
	 * A reference several synchronizations share is a final answer: looked up under itself only, logged once, and read again after five minutes.
	 *
	 * @return void
	 */
	public function testASharedSlugReferenceIsReadAgainAfterFiveMinutes(): void {
		$this->answers[self::SLUG] = new MultipleObjectsReturnedException('more than one object');

		$this->assertSame([self::SLUG], $this->keys->forReference(self::SLUG));
		$this->now += 299;
		$this->assertSame([self::SLUG], $this->keys->forReference(self::SLUG));
		$this->assertSame([self::SLUG], $this->lookups);
		$this->assertSame(['more than one object'], array_column($this->warnings, 'error'));

		$this->now += 1;
		$this->keys->forReference(self::SLUG);
		$this->assertSame([self::SLUG, self::SLUG], $this->lookups);
	}//end testASharedSlugReferenceIsReadAgainAfterFiveMinutes()

	/**
	 * A resolved reference is read once per five minutes.
	 *
	 * @return void
	 */
	public function testAResolvedSlugReferenceIsReadAgainAfterFiveMinutes(): void {
		$this->answers[self::SLUG] = $this->synchronization();

		$this->keys->forReference(self::SLUG);
		$this->now += 299;
		$this->keys->forReference(self::SLUG);
		$this->assertSame([self::SLUG], $this->lookups);

		$this->now += 1;
		$this->keys->forReference(self::SLUG);
		$this->assertSame([self::SLUG, self::SLUG], $this->lookups);
	}//end testAResolvedSlugReferenceIsReadAgainAfterFiveMinutes()

	/**
	 * A slug that is renamed, and then taken by another synchronization, is picked up once the five minutes have passed.
	 *
	 * @return void
	 */
	public function testARenamedSlugIsPickedUpAfterFiveMinutes(): void {
		$this->answers = [self::UUID => $this->synchronization(), self::SLUG => $this->synchronization()];
		$this->assertSame([self::UUID, self::SLUG], $this->keys->forReference(self::UUID));

		// Renamed to `new-slug`; another synchronization now has the old one.
		$renamed = $this->synchronization(body: ['slug' => 'new-slug'], slug: 'new-slug');
		$this->answers = [self::UUID => $renamed, 'new-slug' => $renamed, self::SLUG => $this->synchronization(uuid: self::OTHER_UUID)];
		$this->now += 300;

		$this->assertSame([self::UUID, 'new-slug'], $this->keys->forReference(self::UUID));
	}//end testARenamedSlugIsPickedUpAfterFiveMinutes()

	/**
	 * A uuid reference gains the slug after one extra read that confirms it.
	 *
	 * @return void
	 */
	public function testAUuidReferenceGainsItsConfirmedSlug(): void {
		$this->answers = [self::UUID => $this->synchronization(), self::SLUG => $this->synchronization()];

		$this->assertSame([self::UUID, self::SLUG], $this->keys->forReference(self::UUID));
		$this->now += 299;
		$this->assertSame([self::UUID, self::SLUG], $this->keys->forReference(self::UUID));
		$this->assertSame([self::UUID, self::SLUG], $this->lookups);
		$this->assertSame([], $this->warnings);
	}//end testAUuidReferenceGainsItsConfirmedSlug()

	/**
	 * A synchronization without a slug needs no extra read.
	 *
	 * @return void
	 */
	public function testASynchronizationWithoutASlugIsReadOnce(): void {
		$this->answers[self::UUID] = $this->synchronization(body: [], slug: null);

		$this->assertSame([self::UUID], $this->keys->forReference(self::UUID));
		$this->assertSame([self::UUID], $this->lookups);
	}//end testASynchronizationWithoutASlugIsReadOnce()

	/**
	 * An identifier that does not lead back to this synchronization is left out with one warning.
	 *
	 * @param string $property The data property holding the identifier.
	 * @param string $answer What OpenRegister answers for it: `other`, `ambiguous` or `none`.
	 *
	 * @return void
	 *
	 * @dataProvider foreignIdentifiers
	 */
	public function testAnIdentifierOfAnotherSynchronizationIsLeftOut(string $property, string $answer): void {
		$this->answers[self::UUID] = $this->synchronization(body: [$property => 'shared'], slug: null);
		if ($answer === 'other') {
			$this->answers['shared'] = $this->synchronization(uuid: self::OTHER_UUID);
		} else if ($answer === 'ambiguous') {
			$this->answers['shared'] = new MultipleObjectsReturnedException('more than one object');
		}

		$this->assertSame([self::UUID], $this->keys->forReference(self::UUID));
		// Another synchronization's uuid, or several, is final and kept for five minutes; not found is asked again after one.
		$this->now += 60;
		$this->assertSame([self::UUID], $this->keys->forReference(self::UUID));
		$expected = match ($answer) {
			'none' => [self::UUID, 'shared', self::UUID, 'shared'],
			default => [self::UUID, 'shared'],
		};
		$this->assertSame($expected, $this->lookups);
		$this->assertCount(count($expected) / 2, $this->warnings);
		$this->assertSame('shared', $this->warnings[0]['identifier']);
		$this->assertSame(self::UUID, $this->warnings[0]['synchronization']);
	}//end testAnIdentifierOfAnotherSynchronizationIsLeftOut()

	/**
	 * Identifiers that do not lead back to the synchronization that carries them.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function foreignIdentifiers(): array {
		return [
			'slug of another synchronization' => ['slug', 'other'],
			'slug of several synchronizations' => ['slug', 'ambiguous'],
			'slug OpenRegister does not know' => ['slug', 'none'],
			'uuid property of another synchronization' => ['uuid', 'other'],
		];
	}//end foreignIdentifiers()

	/**
	 * The slug OpenRegister knows stays in the list when the `slug` property differs from it.
	 *
	 * @return void
	 */
	public function testTheKnownSlugStaysWhenTheSlugPropertyDiffers(): void {
		$synchronization = $this->synchronization(body: ['slug' => 'renamed']);
		$this->answers = [self::UUID => $synchronization, self::SLUG => $synchronization];

		$this->assertSame([self::UUID, self::SLUG], $this->keys->forReference(self::UUID));
		$this->assertSame([self::SLUG, self::UUID], $this->keys->forReference(self::SLUG));
		$this->assertSame(['renamed', 'renamed'], array_column($this->warnings, 'identifier'));
	}//end testTheKnownSlugStaysWhenTheSlugPropertyDiffers()

	/**
	 * A slug whose check fails is left out for a minute and checked again after it.
	 *
	 * @param Throwable $failure How the failed check surfaces.
	 *
	 * @return void
	 *
	 * @dataProvider failedSlugChecks
	 */
	public function testAFailedSlugCheckIsRetriedAfterAMinute(Throwable $failure): void {
		$this->answers = [self::UUID => $this->synchronization(), self::SLUG => $failure];

		$this->assertSame([self::UUID], $this->keys->forReference(self::UUID));

		$this->answers[self::SLUG] = $this->synchronization();
		$this->now += 59;
		$this->assertSame([self::UUID], $this->keys->forReference(self::UUID));
		$this->assertSame([self::UUID, self::SLUG], $this->lookups);

		$this->now += 1;
		$this->assertSame([self::UUID, self::SLUG], $this->keys->forReference(self::UUID));
		$this->assertSame([self::SLUG], array_column($this->warnings, 'identifier'));
	}//end testAFailedSlugCheckIsRetriedAfterAMinute()

	/**
	 * A failed query surfaces as itself, or as "not found" on OpenRegister versions that convert it.
	 *
	 * @return array<string, array{0: Throwable}>
	 */
	public static function failedSlugChecks(): array {
		return [
			'database error' => [new RuntimeException('database gone')],
			'database error reported as not found' => [new DoesNotExistException('database gone')],
		];
	}//end failedSlugChecks()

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
