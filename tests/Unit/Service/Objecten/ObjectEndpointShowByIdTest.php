<?php

/**
 * Tests for the narrowed read of ObjectEndpointHandler::show.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\NarrowedObjectReads;
use OCA\Integriq\Service\Objecten\ObjectEndpointHandler;
use OCA\Integriq\Service\Objecten\ObjectRecordTranslator;
use OCA\Integriq\Service\Objecten\ObjecttypeRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A read of one object asks OpenRegister for that id only, and answers what the full read answers.
 *
 * @spec openspec/specs/objecten-api-facade/spec.md#requirement-the-objecten-api-reads-objects-in-the-standards-shape-req-oaf-003
 */
class ObjectEndpointShowByIdTest extends TestCase {

	/**
	 * Every read, in order.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $reads = [];

	/**
	 * The objects of one schema a principal may read.
	 *
	 * @param string $schema    The schema.
	 * @param string $principal The principal.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function objectsFor(string $schema, string $principal): array {
		if ($principal !== 'alice') {
			return [];
		}

		if ($schema === 'boom') {
			return [['@self' => ['id' => 'tree-1', 'created' => '2026-03-01T10:00:00+00:00'], 'naam' => 'Eik']];
		}

		return [
			['@self' => ['id' => 'm-1', 'created' => '2026-01-02T03:04:05+00:00'], 'naam' => 'Kuil'],
			['@self' => ['id' => 'm-2', 'created' => '2026-01-03T03:04:05+00:00'], 'naam' => 'Lamp'],
		];
	}//end objectsFor()

	/**
	 * A handler with a full read and, unless told otherwise, an id read over the same objects.
	 *
	 * @param callable|null|false $idRead The id read; null builds one over the fixture, false leaves it out.
	 *
	 * @return ObjectEndpointHandler
	 */
	private function handler(callable|null|false $idRead = null): ObjectEndpointHandler {
		$registry = new ObjecttypeRegistry();
		$registry->load(
			declarations: [
				['uuid' => 'aaa', 'name' => 'melding', 'register' => 'meldingen', 'schema' => 'melding'],
				['uuid' => 'bbb', 'name' => 'boom', 'register' => 'groen', 'schema' => 'boom'],
			]
		);
		if ($idRead === null) {
			$idRead = function (string $register, string $schema, string $uuid, string $principal): array {
				$this->reads[] = ['id', $register, $schema, $uuid, $principal];
				return array_values(
					array_filter(
						$this->objectsFor(schema: $schema, principal: $principal),
						static fn (array $object): bool => $object['@self']['id'] === $uuid
					)
				);
			};
		}

		return new ObjectEndpointHandler(
			objecttypes: $registry,
			translator: new ObjectRecordTranslator(),
			objectRead: function (string $register, string $schema, string $principal): array {
				$this->reads[] = ['full', $register, $schema, $principal];
				return $this->objectsFor(schema: $schema, principal: $principal);
			},
			narrowed: new NarrowedObjectReads(id: $this->idReadOrNone(idRead: $idRead))
		);
	}//end handler()

	/**
	 * The id read to wire, or none.
	 *
	 * @param callable|false $idRead The id read, or false for none.
	 *
	 * @return \Closure|null The id read.
	 */
	private function idReadOrNone(callable|false $idRead): ?\Closure {
		if ($idRead === false) {
			return null;
		}

		return \Closure::fromCallable(callback: $idRead);
	}//end idReadOrNone()

	/**
	 * Every read the golden record pins.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function reads(): array {
		return [
			'found' => ['aaa', 'm-2', 'alice'],
			'absent' => ['aaa', 'm-9', 'alice'],
			'other type' => ['aaa', 'tree-1', 'alice'],
			'not readable' => ['aaa', 'm-2', 'bob'],
		];
	}//end reads()

	/**
	 * A read of one object asks for that id only and answers what the full read answers.
	 *
	 * @param string $type      The objecttype.
	 * @param string $uuid      The object.
	 * @param string $principal The principal.
	 *
	 * @return void
	 */
	#[DataProvider('reads')]
	public function testAReadAsksForOneIdAndAnswersWhatTheFullReadAnswers(string $type, string $uuid, string $principal): void {
		$expected = $this->handler(idRead: false)->show($type, $uuid, 'https://example.test', $principal);
		$this->reads = [];

		$actual = $this->handler()->show($type, $uuid, 'https://example.test', $principal);

		$this->assertSame(expected: $expected, actual: $actual);
		$this->assertSame(expected: [['id', 'meldingen', 'melding', $uuid, $principal]], actual: $this->reads);
	}//end testAReadAsksForOneIdAndAnswersWhatTheFullReadAnswers()

	/**
	 * An unknown objecttype reads nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownTypeReadsNothing(): void {
		$this->assertSame(expected: 404, actual: $this->handler()->show('zzz', 'm-2', '', 'alice')['status']);
		$this->assertSame(expected: [], actual: $this->reads);
	}//end testAnUnknownTypeReadsNothing()

	/**
	 * An answered object whose uuid differs is not taken for the one asked.
	 *
	 * @return void
	 */
	public function testAnAnsweredObjectWithAnotherUuidIsNotFound(): void {
		$handler = $this->handler(idRead: fn (): array => $this->objectsFor(schema: 'melding', principal: 'alice'));

		$this->assertSame(expected: 'm-1', actual: $handler->show('aaa', 'm-1', '', 'alice')['body']['uuid']);
		$this->assertSame(expected: 404, actual: $handler->show('aaa', 'm-7', '', 'alice')['status']);
	}//end testAnAnsweredObjectWithAnotherUuidIsNotFound()

	/**
	 * Id reads that cannot be used.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public static function failingIdReads(): array {
		return [
			'throws' => [static function (): array {
				throw new RuntimeException('register down');
			}],
			'not an array' => [static fn (): mixed => 'nope'],
		];
	}//end failingIdReads()

	/**
	 * An id read that fails falls back to the full read.
	 *
	 * @param callable $idRead The failing id read.
	 *
	 * @return void
	 */
	#[DataProvider('failingIdReads')]
	public function testAFailedIdReadFallsBackToTheFullRead(callable $idRead): void {
		$expected = $this->handler(idRead: false)->show('aaa', 'm-2', 'https://example.test', 'alice');
		$this->reads = [];

		$actual = $this->handler(idRead: $idRead)->show('aaa', 'm-2', 'https://example.test', 'alice');

		$this->assertSame(expected: $expected, actual: $actual);
		$this->assertSame(expected: 200, actual: $actual['status']);
		$this->assertSame(expected: [['full', 'meldingen', 'melding', 'alice']], actual: $this->reads);
	}//end testAFailedIdReadFallsBackToTheFullRead()
}//end class
