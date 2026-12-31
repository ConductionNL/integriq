<?php

/**
 * The shipped learniq BRON/ROD learner export mapping, applied by the engine.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;

/**
 * Reads the `learniq-bron-rod-export-learner` row from the register fragment
 * the app ships and runs it through OpenRegister's mapping engine, so the test
 * fails when the shipped mapping stops naming the target's field.
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-004-the-jobs-mapping-transforms-each-allowed-record
 */
class LearniqLearnerExportMappingTest extends TestCase {

	/**
	 * The shipped mapping row, as seeded.
	 *
	 * @return array<string, mixed> The mapping object.
	 */
	private function shippedMapping(): array {
		$fragment = json_decode(
			(string)file_get_contents(__DIR__ . '/../../../../lib/Settings/register.d/learniq-exchange-jobs.json'),
			true,
			flags: JSON_THROW_ON_ERROR
		);

		foreach (($fragment['components']['objects'] ?? []) as $object) {
			if (($object['@self']['slug'] ?? '') === 'learniq-bron-rod-export-learner') {
				return $object;
			}
		}

		$this->fail('The learniq-bron-rod-export-learner mapping is no longer shipped.');

	}//end shippedMapping()

	/**
	 * The engine, as production wires it.
	 *
	 * @return MappingService The mapping service.
	 */
	private function engine(): MappingService {
		return OpenRegisterMappingEngine::mappingService(
			$this,
			$this->createMock(CallService::class),
			$this->createMock(FileService::class),
			$this->createMock(ObjectService::class),
			$this->createMock(OrObjectService::class),
			$this->createMock(SynchronizationContractService::class),
		);

	}//end engine()

	/**
	 * A learner's givenName reaches the handler as DUO's `voornamen`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#scenario-a-record-is-mapped-onto-the-targets-field-names
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#scenario-a-record-is-mapped-onto-the-target-s-field-names
	 */
	public function testARecordIsMappedOntoTheTargetsFieldNames(): void {
		$mapped = $this->engine()->executeMapping(
			$this->shippedMapping(),
			[
				'eckId' => 'https://ketenid.nl/201703/abc',
				'givenName' => 'Sanne',
				'familyName' => 'de Vries',
				'birthDate' => '2014-03-09',
				'schoolId' => '00AA',
			]
		);

		$this->assertSame('Sanne', $mapped['voornamen']);
		$this->assertSame('de Vries', $mapped['achternaam']);
		$this->assertSame('2014-03-09', $mapped['geboorteDatum']);
		$this->assertSame('00AA', $mapped['brinNummer']);
		$this->assertArrayNotHasKey('givenName', $mapped, 'passThrough is off: only target field names leave.');

	}//end testARecordIsMappedOntoTheTargetsFieldNames()
}//end class
