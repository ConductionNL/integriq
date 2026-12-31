<?php

/**
 * MappingOwnership: the ownership config check, the owners of a mapping and the writer's fields.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-12-connectors-service-desk-templates/specs/service-desk-connectors/spec.md#requirement-every-mapped-field-has-an-owner-and-an-update-never-overwrites-the-other-sides-fields-req-sdc-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\MappingOwnership;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * An update never overwrites the other side's fields.
 */
#[CoversClass(MappingOwnership::class)]
final class MappingOwnershipRulesTest extends TestCase {

	/**
	 * An IL10N that fills %n$s placeholders.
	 *
	 * @return IL10N The translator.
	 */
	private function l10n(): IL10N {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $args = []): string => vsprintf($text, $args)
		);

		return $l10n;
	}//end l10n()

	/**
	 * Configs that pass the check.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function validConfigs(): array {
		return [
			'no ownership' => [[]],
			'empty ownership' => [['ownership' => '']],
			'inbound with exists' => [['ownership' => 'inbound', 'exists' => 'id']],
			'outbound with path' => [['ownership' => 'outbound', 'exists' => 'meta.id']],
		];
	}//end validConfigs()

	/**
	 * A valid config passes without a refusal.
	 *
	 * @param array<string, mixed> $config The node config.
	 *
	 * @return void
	 */
	#[DataProvider('validConfigs')]
	public function testAValidConfigPasses(array $config): void {
		MappingOwnership::assertConfig(config: $config, l10n: $this->l10n());
		$this->addToAssertionCount(1);
	}//end testAValidConfigPasses()

	/**
	 * Configs that are refused, with the reason.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function invalidConfigs(): array {
		$needsExists = 'The "ownership" field needs "exists": the dot-path of the record id on the writing side.';

		return [
			'exists without ownership' => [['exists' => 'id'], 'The "exists" field only applies together with "ownership".'],
			'exists, empty ownership' => [['ownership' => '', 'exists' => 'id'], 'The "exists" field only applies together with "ownership".'],
			'unknown mode' => [['ownership' => 'both', 'exists' => 'id'], 'The "ownership" field must be inbound or outbound.'],
			'mode not a string' => [['ownership' => ['inbound'], 'exists' => 'id'], 'The "ownership" field must be inbound or outbound.'],
			'no exists' => [['ownership' => 'inbound'], $needsExists],
			'blank exists' => [['ownership' => 'outbound', 'exists' => '  '], $needsExists],
			'exists not a string' => [['ownership' => 'inbound', 'exists' => 5], $needsExists],
		];
	}//end invalidConfigs()

	/**
	 * An invalid config is refused with the reason.
	 *
	 * @param array<string, mixed> $config The node config.
	 * @param string $expected The reason.
	 *
	 * @return void
	 */
	#[DataProvider('invalidConfigs')]
	public function testAnInvalidConfigIsRefused(array $config, string $expected): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage($expected);

		MappingOwnership::assertConfig(config: $config, l10n: $this->l10n());
	}//end testAnInvalidConfigIsRefused()

	/**
	 * A fully owned mapping returns its owners, keyed and valued as strings.
	 *
	 * @return void
	 */
	public function testAFullyOwnedMappingReturnsItsOwners(): void {
		$owners = MappingOwnership::ownersOf(
			definition: ['mapping' => ['subject' => '{{ a }}', 0 => '{{ b }}'], 'ownership' => ['subject' => 'source', 0 => 'target']],
			reference: 'tickets',
			l10n: $this->l10n()
		);

		$this->assertSame(['subject' => 'source', '0' => 'target'], $owners);
	}//end testAFullyOwnedMappingReturnsItsOwners()

	/**
	 * A mapping with unowned fields is refused, naming them.
	 *
	 * @return void
	 */
	public function testAMappingWithUnownedFieldsIsRefusedNamingThem(): void {
		try {
			MappingOwnership::ownersOf(
				definition: ['mapping' => ['subject' => 'a', 'status' => 'b', 'body' => 'c'], 'ownership' => ['subject' => 'source', 'status' => ' ']],
				reference: 'tickets',
				l10n: $this->l10n()
			);
			$this->fail('An unowned field must be refused.');
		} catch (FlowNodeException $refusal) {
			$this->assertSame(
				'The mapping "tickets" does not say who owns status, body, so an update could overwrite them. Add them to its ownership.',
				$refusal->getMessage()
			);
			$this->assertSame(['kind' => 'mapping', 'mapping' => 'tickets', 'unowned' => ['status', 'body']], $refusal->getDetails());
		}
	}//end testAMappingWithUnownedFieldsIsRefusedNamingThem()

	/**
	 * Inbound keeps only the source-owned fields that are present, nested ones included.
	 *
	 * @return void
	 */
	public function testInboundKeepsTheSourceOwnedFields(): void {
		$mapped = ['subject' => 'Hi', 'status' => 'open', 'meta' => ['ref' => 'R-1', 'note' => 'x']];
		$ownership = ['subject' => 'source', 'status' => 'target', 'meta.ref' => 'source', 'missing' => 'source'];

		$this->assertSame(
			['subject' => 'Hi', 'meta' => ['ref' => 'R-1']],
			MappingOwnership::keepWriterFields(mapped: $mapped, ownership: $ownership, mode: 'inbound')
		);
	}//end testInboundKeepsTheSourceOwnedFields()

	/**
	 * Outbound keeps only the fields the other side owns.
	 *
	 * @return void
	 */
	public function testOutboundKeepsTheTargetOwnedFields(): void {
		$mapped = ['subject' => 'Hi', 'status' => 'open', 'priority' => null];
		$ownership = ['subject' => 'source', 'status' => 'target', 'priority' => 'target'];

		$this->assertSame(
			['status' => 'open', 'priority' => null],
			MappingOwnership::keepWriterFields(mapped: $mapped, ownership: $ownership, mode: 'outbound')
		);
	}//end testOutboundKeepsTheTargetOwnedFields()
}//end class
