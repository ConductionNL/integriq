<?php

/**
 * Unit tests for the rules for source objects with more than one contract (REQ-027).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\ContractDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which contract to use.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
 */
class ContractDoublesTest extends TestCase {

	/**
	 * Contracts of one origin id, and the uuid of the one to use.
	 *
	 * @return array<string, array{0: array<int, array>, 1: string|null, 2: string[], 3: string|null}>
	 */
	public static function preferredContracts(): array {
		$contract = static fn (string $uuid, ?string $action, ?string $targetId = 'target'): array
			=> ['uuid' => $uuid, 'synchronizationId' => $uuid, 'targetId' => $targetId, 'targetLastAction' => $action];
		$engine = $contract('engine', 'update');
		$flow = $contract('flow', 'updated');
		$other = $contract('other', 'update');

		return [
			'none' => [[], 'flow', [], null],
			'first without a reference' => [[$engine, $flow], null, [], 'engine'],
			'own reference between two written' => [[$engine, $flow], 'flow', [], 'flow'],
			'written before own reference' => [[$engine, $contract('flow', 'claimed')], 'flow', [], 'engine'],
			'written before claimed' => [[$contract('engine', 'claimed'), $flow], null, [], 'flow'],
			'a new uuid after a delete is not written' => [[$contract('engine', 'delete'), $flow], null, [], 'flow'],
			'a new uuid after a purge is not written' => [[$contract('engine', 'purge'), $flow], null, [], 'flow'],
			'without a last action counts as written' => [[$contract('engine', 'claimed'), $contract('flow', null)], null, [], 'flow'],
			'claimed before emptied' => [[$contract('engine', 'delete', null), $contract('flow', 'claimed')], 'engine', [], 'flow'],
			'an empty string is no target' => [[$contract('engine', 'update', ''), $contract('flow', 'claimed')], null, [], 'flow'],
			'own reference between two emptied' => [[$contract('engine', 'delete', null), $contract('flow', 'delete', null)], 'flow', [], 'flow'],
			'emptied, claimed and written' => [
				[$contract('engine', 'delete', null), $contract('third', 'claimed'), $flow], 'engine', [], 'flow',
			],
			'own and emptied before another one written' => [[$other, $contract('engine', 'delete', null)], null, ['engine', 'flow'], 'engine'],
			'written within the own contracts' => [
				[$other, $contract('engine', 'claimed'), $flow], null, ['engine', 'flow'], 'flow',
			],
			'another one when there is no own contract' => [[$other], null, ['engine', 'flow'], 'other'],
		];
	}//end preferredContracts()

	/**
	 * Own contracts first, then a written object, then a claimed uuid, then the reference, then the first one.
	 *
	 * @param array<int, array> $contracts      The contracts.
	 * @param string|null       $reference      The reference to prefer.
	 * @param string[]          $ownIdentifiers The synchronization's identifiers.
	 * @param string|null       $expected       The uuid of the contract to use.
	 *
	 * @return void
	 */
	#[DataProvider('preferredContracts')]
	public function testPreferred(array $contracts, ?string $reference, array $ownIdentifiers, ?string $expected): void {
		$this->assertSame($expected, (ContractDoubles::preferred($contracts, $reference, $ownIdentifiers)['uuid'] ?? null));
	}//end testPreferred()
}//end class
