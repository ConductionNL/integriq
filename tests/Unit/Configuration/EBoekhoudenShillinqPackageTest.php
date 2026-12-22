<?php

/**
 * The eboekhouden-shillinq package: a read-only source and its mappings.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * The package's source is read-only and its mappings give shillinq's auditfile shape (synthetic fixtures).
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/integration-configuration-packages/spec.md#requirement-a-bookkeeping-package-reads-never-writes-req-ebs-001
 */
final class EBoekhoudenShillinqPackageTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/eboekhouden-shillinq';

	private const FIXTURES = __DIR__ . '/../../fixtures/eboekhouden-shillinq';

	/**
	 * The mapping engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Set up the engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * A JSON file of the package or the fixtures, decoded.
	 *
	 * @param string $path The path.
	 *
	 * @return array<mixed> The decoded file.
	 */
	private static function json(string $path): array {
		self::assertFileExists($path);
		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end json()

	/**
	 * A package mapping run on an input, with the package settings for administration `adm`.
	 *
	 * @param string       $slug  The mapping slug.
	 * @param array<mixed> $input The input.
	 *
	 * @return array<mixed> The mapped output.
	 */
	private function map(string $slug, array $input): array {
		$settings = $this->engine->executeMapping(self::json(self::PACKAGE . '/mappings/eboekhouden-settings.json'), ['administration' => 'adm']);
		return $this->engine->executeMapping(self::json(self::PACKAGE . '/mappings/' . $slug . '.json'), $input + ['settings' => $settings]);
	}//end map()

	/**
	 * The ledger id to code map of the ledger fixture.
	 *
	 * @return array<string, string> The codes.
	 */
	private static function ledgerCodes(): array {
		return array_column(self::json(self::FIXTURES . '/ledger.json')['items'], 'code', 'id');
	}//end ledgerCodes()

	/**
	 * The shipped source refuses every write but its session login and logout.
	 *
	 * @return void
	 */
	public function testTheShippedSourceIsReadOnly(): void {
		$source = self::json(self::PACKAGE . '/sources/eboekhouden-api.json');

		$this->assertTrue($source['readOnly']);
		$this->assertFalse($source['isEnabled']);
		$this->assertSame(
			expected: [['method' => 'POST', 'endpoint' => '/v1/session'], ['method' => 'DELETE', 'endpoint' => '/v1/session']],
			actual: $source['readOnlyAllow']
		);
		$this->assertSame(expected: 'eboekhouden-api-token', actual: $source['configuration']['authentication']['login']['body']['accessToken']['credentialRef']['credentialName']);
	}//end testTheShippedSourceIsReadOnly()

	/**
	 * Every package mapping is strict JSON with its own slug.
	 *
	 * @return void
	 */
	public function testEveryMappingNamesItsSlug(): void {
		$files = glob(self::PACKAGE . '/mappings/*.json');
		$this->assertNotEmpty($files);
		foreach ($files as $file) {
			$this->assertSame(expected: basename($file, '.json'), actual: self::json($file)['slug']);
		}
	}//end testEveryMappingNamesItsSlug()

	/**
	 * A VW ledger is profit and loss, any other balance, each with a source reference and a stable hash.
	 *
	 * @return void
	 */
	public function testLedgersMapToTheirType(): void {
		$items = self::json(self::FIXTURES . '/ledger.json')['items'];
		$bank  = $this->map('eboekhouden-ledger', ['ledger' => $items[0]]);
		$sales = $this->map('eboekhouden-ledger', ['ledger' => $items[5]]);

		$this->assertSame(expected: ['1100', 'Bank', 'B'], actual: [$bank['code'], $bank['name'], $bank['type']]);
		$this->assertSame(expected: ['8000', 'P'], actual: [$sales['code'], $sales['type']]);
		$this->assertSame(expected: 'e-boekhouden:adm:ledger:101', actual: $bank['sourceRef']);
		$this->assertSame(expected: $bank['hash'], actual: $this->map('eboekhouden-ledger', ['ledger' => $items[0]])['hash']);
		$this->assertNotSame(expected: $bank['hash'], actual: $sales['hash']);
	}//end testLedgersMapToTheirType()

	/**
	 * A relation takes its details from the detail answer.
	 *
	 * @return void
	 */
	public function testARelationReadsItsDetail(): void {
		$item     = self::json(self::FIXTURES . '/relation.json')['items'][0];
		$relation = $this->map('eboekhouden-relation', ['item' => $item, 'detail' => self::json(self::FIXTURES . '/relation-201.json')])['relation'];

		$this->assertSame(expected: ['R001', 'Voorbeeld B.V.', '12345678', 'NL000000000B01'], actual: [$relation['code'], $relation['name'], $relation['kvk'], $relation['vat']]);
		$this->assertSame(expected: 'e-boekhouden:adm:relation:201', actual: $relation['sourceRef']);
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f]{64}$/', string: $relation['hash']);
	}//end testARelationReadsItsDetail()

	/**
	 * A memoriaal maps row by row, balanced, with no finding.
	 *
	 * @return void
	 */
	public function testAMemoriaalMapsRowByRow(): void {
		$mutation    = self::json(self::FIXTURES . '/mutation-301.json');
		$transaction = $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction'];

		$this->assertSame(
			expected: [['accountCode' => '4000', 'amount' => 50, 'amountType' => 'D'], ['accountCode' => '1100', 'amount' => 50, 'amountType' => 'C']],
			actual: self::linesOf($transaction)
		);
		$this->assertSame(expected: 'e-boekhouden:adm:mutation:301', actual: $transaction['sourceRef']);
		$this->assertSame(expected: [], actual: $this->findings($mutation, $transaction));
	}//end testAMemoriaalMapsRowByRow()

	/**
	 * An EX-VAT invoice adds its VAT, balances on its own ledger and is marked for review.
	 *
	 * @return void
	 */
	public function testAnInvoiceBalancesAndIsMarkedForReview(): void {
		$mutation    = self::json(self::FIXTURES . '/mutation-302.json');
		$transaction = $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction'];

		$this->assertSame(
			expected: [['accountCode' => '8000', 'amount' => 121, 'amountType' => 'C'], ['accountCode' => '1300', 'amount' => 121, 'amountType' => 'D']],
			actual: self::linesOf($transaction)
		);
		$this->assertSame(expected: ['F2026-001', '2026-11-05'], actual: [$transaction['invoiceNumber'], $transaction['date']]);
		$this->assertSame(expected: ['sign-rule-unverified'], actual: array_column($this->findings($mutation, $transaction), 'code'));
	}//end testAnInvoiceBalancesAndIsMarkedForReview()

	/**
	 * Lines that do not add up give an error finding; the transaction is still answered.
	 *
	 * @return void
	 */
	public function testAnUnbalancedMutationKeepsItsFinding(): void {
		$mutation         = self::json(self::FIXTURES . '/mutation-301.json');
		$mutation['rows'][1]['amount'] = -40.0;
		$transaction      = $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction'];
		$findings         = $this->findings($mutation, $transaction);

		$this->assertCount(expectedCount: 2, haystack: $transaction['lines']);
		$this->assertSame(expected: ['unbalanced-mutation'], actual: array_column($findings, 'code'));
		$this->assertEquals(expected: 10, actual: $findings[0]['context']['difference']);
	}//end testAnUnbalancedMutationKeepsItsFinding()

	/**
	 * Period balances map ledger code to the amount in cents precision.
	 *
	 * @return void
	 */
	public function testBalancesAreKeyedOnLedgerCode(): void {
		$balances = $this->map('eboekhouden-balances', ['answer' => self::json(self::FIXTURES . '/balances-2026-11.json')])['balances'];

		$this->assertEquals(expected: ['1100' => -50, '4000' => 50, '8000' => -121], actual: $balances);
	}//end testBalancesAreKeyedOnLedgerCode()

	/**
	 * The findings mapping's output for a mutation and its transaction.
	 *
	 * @param array<mixed> $mutation    The mutation detail.
	 * @param array<mixed> $transaction The mapped transaction.
	 *
	 * @return array<mixed> The findings.
	 */
	private function findings(array $mutation, array $transaction): array {
		return (array)$this->map('eboekhouden-mutation-findings', ['mutation' => $mutation, 'transaction' => $transaction])['findings'];
	}//end findings()

	/**
	 * The lines of a transaction, amounts as numbers for comparison.
	 *
	 * @param array<mixed> $transaction The transaction.
	 *
	 * @return list<array<mixed>> The lines.
	 */
	private static function linesOf(array $transaction): array {
		return array_map(static fn (array $line): array => ['accountCode' => $line['accountCode'], 'amount' => (int)round((float)$line['amount']), 'amountType' => $line['amountType']], $transaction['lines']);
	}//end linesOf()
}//end class
