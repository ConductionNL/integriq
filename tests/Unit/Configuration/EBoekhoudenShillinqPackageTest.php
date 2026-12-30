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
		// REQ-ROG-002: the switch is also kept in the always-stored configuration.
		$this->assertTrue($source['configuration']['readOnly']);
		$this->assertSame(expected: $source['readOnlyAllow'], actual: $source['configuration']['readOnlyAllow']);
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
	 * A mutation also answers its booking: type, main ledger and rows by identity, amounts in cents, the target VAT code.
	 *
	 * @return void
	 */
	public function testAMutationAnswersItsBooking(): void {
		$invoice  = $this->map('eboekhouden-mutation', ['mutation' => self::json(self::FIXTURES . '/mutation-302.json'), 'ledgerCodes' => self::ledgerCodes()])['transaction']['booking'];
		$memorial = $this->map('eboekhouden-mutation', ['mutation' => self::json(self::FIXTURES . '/mutation-301.json'), 'ledgerCodes' => self::ledgerCodes()])['transaction']['booking'];

		$this->assertSame(expected: [2, 'e-boekhouden:adm:ledger:102', 'ex'], actual: [$invoice['type'], $invoice['mainLedgerId'], $invoice['inExVat']]);
		$this->assertSame(expected: 'e-boekhouden:adm:ledger:106', actual: $invoice['lines'][0]['ledgerId']);
		$this->assertEquals(expected: 10000, actual: $invoice['lines'][0]['amount']);
		$this->assertSame(expected: 'high-sales', actual: $invoice['lines'][0]['vatCode']);
		$this->assertSame(expected: [7, null, 'in'], actual: [$memorial['type'], $memorial['mainLedgerId'], $memorial['inExVat']]);
		$this->assertEquals(expected: [5000, -5000], actual: array_column($memorial['lines'], 'amount'));
		$this->assertSame(expected: 'exempt', actual: $memorial['lines'][0]['vatCode']);
	}//end testAMutationAnswersItsBooking()

	/**
	 * A row with VAT states the source's VAT in cents, so the target books it to the cent; a row without VAT states none.
	 *
	 * @return void
	 */
	public function testARowStatesItsOwnVat(): void {
		$mutation = self::json(self::FIXTURES . '/mutation-302.json');
		$mutation['inExVat']           = 'IN';
		$mutation['rows'][0]['amount'] = 100.0;
		$mutation['rows'][0]['vatAmount'] = 17.35;

		$invoice  = $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction']['booking'];
		$memorial = $this->map('eboekhouden-mutation', ['mutation' => self::json(self::FIXTURES . '/mutation-301.json'), 'ledgerCodes' => self::ledgerCodes()])['transaction']['booking'];

		$this->assertEquals(expected: [10000, 1735], actual: [$invoice['lines'][0]['amount'], $invoice['lines'][0]['vatAmount']]);
		$this->assertSame(expected: [false, false], actual: array_map(static fn (array $line): bool => array_key_exists('vatAmount', $line), $memorial['lines']));
	}//end testARowStatesItsOwnVat()

	/**
	 * A row with VAT whose source code maps to no target code is kept as unmapped, so the target refuses it.
	 *
	 * @return void
	 */
	public function testAnUnmappedVatCodeWithVatIsNamedNotDropped(): void {
		$mutation = self::json(self::FIXTURES . '/mutation-302.json');
		$mutation['rows'][0]['vatCode'] = 'AFW_VERK';

		$booking = $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction']['booking'];

		$this->assertSame(expected: 'unmapped:AFW_VERK', actual: $booking['lines'][0]['vatCode']);
	}//end testAnUnmappedVatCodeWithVatIsNamedNotDropped()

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
	 * Every balance is also one item: with the ledger's reference when the answer names its id, so a shared code keeps both.
	 *
	 * @return void
	 */
	public function testBalanceItemsKeepEveryLedgerOfASharedCode(): void {
		$answer = ['items' => [
			['id' => 11, 'code' => '1600', 'balance' => -121.004],
			['id' => 12, 'code' => '1600', 'balance' => 21.0],
			['code' => '8000', 'balance' => -100.0],
		]];
		$mapped = $this->map('eboekhouden-balances', ['answer' => $answer]);
		$prefix = $mapped['balanceItems'][0]['ledgerRef'];

		$this->assertStringEndsWith(suffix: ':adm:ledger:11', string: $prefix);
		$this->assertEquals(
			expected: [['1600', -121], ['1600', 21], ['8000', -100]],
			actual: array_map(static fn (array $item): array => [$item['code'], $item['balance']], $mapped['balanceItems'])
		);
		$this->assertStringEndsWith(suffix: ':adm:ledger:12', string: $mapped['balanceItems'][1]['ledgerRef']);
		$this->assertSame(expected: '', actual: $mapped['balanceItems'][2]['ledgerRef']);
		$this->assertCount(expectedCount: 2, haystack: $mapped['balances']);
	}//end testBalanceItemsKeepEveryLedgerOfASharedCode()

	/**
	 * The pull flow calls only the package's read-only source: GETs, and the declared logout last.
	 *
	 * @return void
	 */
	public function testThePullFlowOnlyReadsTheReadOnlySource(): void {
		$source = self::json(self::PACKAGE . '/sources/eboekhouden-api.json');
		$flow   = self::json(self::PACKAGE . '/flows/eboekhouden-pull.json');
		$calls  = array_filter($flow['nodes'], static fn (array $node): bool => $node['type'] === 'openconnector.source-call');
		$writes = array_values(array_filter($calls, static fn (array $node): bool => $node['config']['method'] !== 'GET'));

		$this->assertSame(expected: $flow['slug'], actual: $source['configuration']['pullFlow']);
		$this->assertSame(expected: ['eboekhouden-api'], actual: array_values(array_unique(array_column(array_column($calls, 'config'), 'source'))));
		$this->assertSame(expected: [['logout', 'DELETE', '/v1/session', true]], actual: array_map(static fn (array $node): array => [$node['id'], $node['config']['method'], $node['config']['endpoint'], $node['exit'] ?? false], $writes));
		$this->assertContains(needle: ['method' => 'DELETE', 'endpoint' => '/v1/session'], haystack: $source['readOnlyAllow']);
	}//end testThePullFlowOnlyReadsTheReadOnlySource()

	/**
	 * The pull flow is one graph: every edge and route names a node, every mapping ships in the package.
	 *
	 * @return void
	 */
	public function testThePullFlowIsOneGraphOverPackageMappings(): void {
		$flow = self::json(self::PACKAGE . '/flows/eboekhouden-pull.json');
		$ids  = array_column($flow['nodes'], 'id');
		$to   = array_column($flow['edges'], 'to');

		$this->assertSame(expected: [], actual: array_diff(array_merge(array_column($flow['edges'], 'from'), $to), $ids));
		$this->assertSame(expected: ['trigger'], actual: array_values(array_diff($ids, $to)));
		foreach ($flow['nodes'] as $node) {
			$this->assertGraphNode(node: $node, edges: $flow['edges']);
		}
	}//end testThePullFlowIsOneGraphOverPackageMappings()

	/**
	 * One pull flow node: its mapping ships in the package, and each route output is an edge.
	 *
	 * @param array<mixed> $node  The node.
	 * @param array<mixed> $edges The flow's edges.
	 *
	 * @return void
	 */
	private function assertGraphNode(array $node, array $edges): void {
		if (isset($node['config']['mapping']) === true) {
			$this->assertFileExists(self::PACKAGE . '/mappings/' . $node['config']['mapping'] . '.json');
		}

		$outputs = array_merge(array_column(($node['config']['rules'] ?? []), 'output'), array_filter([($node['config']['default'] ?? null)]));
		foreach ($outputs as $output) {
			$this->assertContains(needle: ['from' => $node['id'], 'id' => $node['id'] . '-' . $output, 'to' => $output], haystack: $edges);
		}
	}//end assertGraphNode()

	/**
	 * Ledger ids map to their codes, numeric ids kept as keys.
	 *
	 * @return void
	 */
	public function testLedgerIdsMapToTheirCodes(): void {
		$codes = $this->map('eboekhouden-ledger-codes', ['ledgersPage' => self::json(self::FIXTURES . '/ledger.json')])['ledgerCodes'];

		$this->assertEquals(expected: self::ledgerCodes(), actual: $codes);
		$this->assertSame(expected: [], actual: $this->map('eboekhouden-ledger-codes', ['ledgersPage' => ['items' => []]])['ledgerCodes']);
	}//end testLedgerIdsMapToTheirCodes()

	/**
	 * A mutation page is read in id order; its highest id is the next cursor, a short page is complete.
	 *
	 * @return void
	 */
	public function testAMutationPageIsReadInIdOrder(): void {
		$page  = $this->map('eboekhouden-mutation-page', ['pull' => ['cursor' => 300], 'mutationsPage' => ['items' => [['id' => 302], ['id' => 301]]]])['mutationPage'];
		$empty = $this->map('eboekhouden-mutation-page', ['pull' => ['cursor' => 300], 'mutationsPage' => ['items' => []]])['mutationPage'];

		$this->assertEquals(expected: ['ids' => [301, 302], 'nextCursor' => 302, 'complete' => true], actual: $page);
		$this->assertEquals(expected: ['ids' => [], 'nextCursor' => 300, 'complete' => true], actual: $empty);
	}//end testAMutationPageIsReadInIdOrder()

	/**
	 * The mutation page size is a run input; without it the page holds 2000, and the offset-paged reads keep 2000.
	 *
	 * @return void
	 */
	public function testTheMutationPageSizeIsARunInput(): void {
		$mapping = self::json(self::PACKAGE . '/mappings/eboekhouden-settings.json');
		$given   = $this->engine->executeMapping($mapping, ['administration' => 'adm', 'pageLimit' => 2]);
		$default = $this->engine->executeMapping($mapping, ['administration' => 'adm']);

		$this->assertEquals(expected: 2, actual: $given['mutationPageLimit']);
		$this->assertEquals(expected: 2000, actual: $given['pageLimit']);
		$this->assertEquals(expected: 2000, actual: $default['mutationPageLimit']);

		$page = $this->engine->executeMapping(
			self::json(self::PACKAGE . '/mappings/eboekhouden-mutation-page.json'),
			['pull' => ['cursor' => 300], 'mutationsPage' => ['items' => [['id' => 301], ['id' => 302]]], 'settings' => $given]
		)['mutationPage'];
		$this->assertFalse($page['complete'], 'a full page of the given size is not the last');
	}//end testTheMutationPageSizeIsARunInput()

	/**
	 * A caller's bounded batch sizes the mutation page through the pull; a run input still wins.
	 *
	 * @return void
	 */
	public function testThePullsPageLimitSizesTheMutationPage(): void {
		$mapping = self::json(self::PACKAGE . '/mappings/eboekhouden-settings.json');
		$pulled  = $this->engine->executeMapping($mapping, ['administration' => 'adm', 'pull' => ['cursor' => 0, 'pageLimit' => 25]]);
		$given   = $this->engine->executeMapping($mapping, ['administration' => 'adm', 'pageLimit' => 2, 'pull' => ['pageLimit' => 25]]);

		$this->assertEquals(expected: 25, actual: $pulled['mutationPageLimit']);
		$this->assertEquals(expected: 2, actual: $given['mutationPageLimit']);
		$this->assertEquals(expected: 2000, actual: $pulled['pageLimit'], message: 'the offset-paged reads keep their own page size');
	}//end testThePullsPageLimitSizesTheMutationPage()

	/**
	 * Every VAT code the source's OpenAPI enum lists maps onto a target VAT code; an unspecified percentage maps to null.
	 *
	 * @return void
	 */
	public function testEverySourceVatCodeIsMapped(): void {
		$mapping    = self::json(path: self::PACKAGE . '/mappings/eboekhouden-settings.json');
		$settings   = $this->engine->executeMapping($mapping, ['administration' => 'adm']);
		$sourceEnum = [
			'HOOG_VERK_21', 'LAAG_VERK_9', 'VERL_VERK', 'VERL_VERK_L9', 'AFW', 'BU_EU_VERK', 'BI_EU_VERK', 'BI_EU_VERK_D',
			'AFST_VERK', 'LAAG_INK_9', 'HOOG_INK_21', 'VERL_INK', 'AFW_VERK', 'BU_EU_INK', 'BI_EU_INK', 'GEEN',
		];

		$this->assertEqualsCanonicalizing(expected: $sourceEnum, actual: array_keys($settings['vatCodes']));
		$this->assertSame(expected: 'high-sales', actual: $settings['vatCodes']['HOOG_VERK_21']);
		$this->assertSame(expected: 'exempt', actual: $settings['vatCodes']['GEEN']);
		$this->assertNull(actual: $settings['vatCodes']['AFW'], message: 'an unspecified percentage is a finding, never a guessed code');
		$this->assertNull(actual: $settings['vatCodes']['AFW_VERK']);
	}//end testEverySourceVatCodeIsMapped()

	/**
	 * A direct run without context.pull ends as a failed run with a message, before the settings or any call.
	 *
	 * @return void
	 */
	public function testARunWithoutAPullEndsAsAnError(): void {
		$flow  = self::json(self::PACKAGE . '/flows/eboekhouden-pull.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$next  = array_column(array_filter($flow['edges'], static fn (array $edge): bool => $edge['from'] === 'trigger'), 'to');

		$this->assertSame(expected: ['pull'], actual: array_values($next), message: 'the pull is read before anything else');
		$this->assertSame(expected: 'no-pull', actual: $nodes['pull-route']['config']['rules'][0]['output']);
		$this->assertSame(expected: 'settings', actual: $nodes['pull-route']['config']['default']);
		$this->assertSame(expected: 'openregister.end', actual: $nodes['no-pull']['type']);
		$this->assertTrue($nodes['no-pull']['config']['error']);
		$this->assertStringContainsString(needle: 'context.pull', haystack: $nodes['no-pull']['config']['message']);
	}//end testARunWithoutAPullEndsAsAnError()

	/**
	 * The administration comes from the linked source's pull settings, else the overlay; without one the flow
	 * ends as an error before any read, so nothing is staged under a placeholder administration.
	 *
	 * @return void
	 */
	public function testTheAdministrationComesFromTheSourceOrTheRunRefuses(): void {
		$mapping = self::json(self::PACKAGE . '/mappings/eboekhouden-settings.json');
		$this->assertSame(expected: '4711', actual: $this->engine->executeMapping($mapping, ['pull' => ['sourceSettings' => ['administration' => '4711']]])['administration']);
		$this->assertSame(expected: 'adm', actual: $this->engine->executeMapping($mapping, ['administration' => 'adm', 'pull' => []])['administration']);
		$this->assertSame(expected: '', actual: $this->engine->executeMapping($mapping, ['pull' => []])['administration']);

		$flow  = self::json(self::PACKAGE . '/flows/eboekhouden-pull.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$this->assertSame(expected: ['condition' => ['!' => [['var' => 'json.settings.administration']]], 'output' => 'no-administration'], actual: $nodes['administration-route']['config']['rules'][0]);
		$this->assertSame(expected: 'ledgers-read', actual: $nodes['administration-route']['config']['default']);
		$this->assertTrue($nodes['no-administration']['config']['error']);
		$into = array_column(array_filter($flow['edges'], static fn (array $edge): bool => $edge['to'] === 'ledgers-read'), 'from');
		$this->assertSame(expected: ['administration-route'], actual: array_values($into), message: 'no read before the administration is known');
	}//end testTheAdministrationComesFromTheSourceOrTheRunRefuses()

	/**
	 * The transaction id is the entry number, or the mutation id when e-Boekhouden leaves the entry number empty.
	 *
	 * @return void
	 */
	public function testTheTransactionIdFallsBackToTheMutationId(): void {
		$mutation = self::json(self::FIXTURES . '/mutation-301.json');

		$mutation['entryNumber'] = '';
		$this->assertSame(expected: '301', actual: $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction']['transactionId']);
		$mutation['entryNumber'] = 'M-17';
		$this->assertSame(expected: 'M-17', actual: $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction']['transactionId']);
		unset($mutation['entryNumber']);
		$this->assertSame(expected: '301', actual: $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction']['transactionId']);
	}//end testTheTransactionIdFallsBackToTheMutationId()

	/**
	 * A later page of a batch (`pull.masterData` false) skips the ledger mapping and every relation read,
	 * and still reads the ledger list for the codes its mutations need.
	 *
	 * @return void
	 */
	public function testALaterPageSkipsTheMasterData(): void {
		$flow  = self::json(self::PACKAGE . '/flows/eboekhouden-pull.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$skip  = ['===' => [['var' => 'json.pull.masterData'], false]];

		$this->assertSame(expected: ['condition' => $skip, 'output' => 'ledgers-none'], actual: $nodes['ledgers-route']['config']['rules'][0]);
		$this->assertSame(expected: ['condition' => $skip, 'output' => 'relations-none'], actual: $nodes['relations-gate']['config']['rules'][0]);
		$this->assertSame(expected: 'relations-read', actual: $nodes['relations-gate']['config']['default']);
		$into = array_column(array_filter($flow['edges'], static fn (array $edge): bool => $edge['to'] === 'relations-read'), 'from');
		$this->assertSame(expected: ['relations-gate'], actual: array_values($into), message: 'only the gate leads to the relation reads');
		$codes = array_column(array_filter($flow['edges'], static fn (array $edge): bool => $edge['to'] === 'ledger-codes'), 'from');
		$this->assertSame(expected: ['ledgers-read'], actual: array_values($codes), message: 'the ledger codes are read on every page');
	}//end testALaterPageSkipsTheMasterData()

	/**
	 * The answer carries what shillinq reads, with the per-mutation findings flattened.
	 *
	 * @return void
	 */
	public function testThePullAnswersInShillinqsShape(): void {
		$finding = ['severity' => 'warning', 'code' => 'sign-rule-unverified'];
		$error   = ['severity' => 'error', 'code' => 'unbalanced-mutation'];
		$answer  = $this->map('eboekhouden-pull-answer', [
			'ledgerAccounts'   => [['code' => '1100']],
			'relations'        => [],
			'mutations'        => [['transactionId' => '7']],
			'mutationFindings' => [[$error], [], [$finding]],
			'b'                => ['balances' => ['1100' => -50]],
			'mutationPage'     => ['nextCursor' => 302, 'complete' => false],
		])['answer'];

		$this->assertEquals(expected: [['code' => '1100']], actual: $answer['ledgerAccounts']);
		$this->assertEquals(expected: [$error, $finding], actual: $answer['findings']);
		$this->assertEquals(expected: [302, false, ['1100' => -50]], actual: [$answer['nextCursor'], $answer['complete'], $answer['balances']]);
		$this->assertSame(expected: [], actual: $answer['balanceItems']);
	}//end testThePullAnswersInShillinqsShape()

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

	/**
	 * Only a relation that is new, or whose list item changed, against the pull's `known` has its detail read.
	 *
	 * @return void
	 */
	public function testOnlyNewOrChangedRelationsAreRead(): void {
		$page  = self::json(self::FIXTURES . '/relation.json');
		$all   = $this->map('eboekhouden-relation-changes', ['relationsPage' => $page, 'pull' => []])['relationChanges'];
		$known = array_column($all['items'], 'listHash', 'id');
		$this->assertSame(expected: [201, 202], actual: array_column($all['items'], 'id'), message: 'without known every relation is read');
		$this->assertSame(expected: 0, actual: $all['known']);

		$pull    = ['known' => ['e-boekhouden:adm:relation:201' => $known[201], 'e-boekhouden:adm:relation:202' => str_repeat('0', 64)]];
		$changed = $this->map('eboekhouden-relation-changes', ['relationsPage' => $page, 'pull' => $pull])['relationChanges'];
		$this->assertSame(expected: [202], actual: array_column($changed['items'], 'id'), message: 'an unchanged one is left out, a changed one read');
		$this->assertSame(expected: 1, actual: $changed['known']);

		$page['items'][0]['code'] = 'R009';
		$moved = $this->map('eboekhouden-relation-changes', ['relationsPage' => $page, 'pull' => $pull])['relationChanges'];
		$this->assertSame(expected: [201, 202], actual: array_column($moved['items'], 'id'), message: 'a changed list item is read again');
	}//end testOnlyNewOrChangedRelationsAreRead()

	/**
	 * The mapped relation carries the list-item hash the caller hands back as `known`.
	 *
	 * @return void
	 */
	public function testARelationCarriesItsListHash(): void {
		$page     = self::json(self::FIXTURES . '/relation.json');
		$item     = $this->map('eboekhouden-relation-changes', ['relationsPage' => $page, 'pull' => []])['relationChanges']['items'][0];
		$relation = $this->map('eboekhouden-relation', ['item' => $item, 'detail' => self::json(self::FIXTURES . '/relation-201.json')])['relation'];

		$this->assertSame(expected: $item['listHash'], actual: $relation['listHash']);
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f]{64}$/', string: $relation['listHash']);
	}//end testARelationCarriesItsListHash()

	/**
	 * The flow explodes only the relations to read, and an all-known page takes the empty route, so the run still answers.
	 *
	 * @return void
	 */
	public function testThePullFlowReadsOnlyTheRelationsToRead(): void {
		$flow  = self::json(self::PACKAGE . '/flows/eboekhouden-pull.json');
		$nodes = array_column($flow['nodes'], null, 'id');

		$this->assertContains(needle: ['from' => 'relations-read', 'id' => 'relations-read-relation-changes', 'to' => 'relation-changes'], haystack: $flow['edges']);
		$this->assertSame(expected: 'eboekhouden-relation-changes', actual: $nodes['relation-changes']['config']['mapping']);
		$this->assertSame(expected: ['!' => [['var' => 'json.changes.relationChanges.items.0']]], actual: $nodes['relations-route']['config']['rules'][0]['condition']);
		$this->assertSame(expected: 'changes.relationChanges.items', actual: $nodes['relations']['config']['path']);
	}//end testThePullFlowReadsOnlyTheRelationsToRead()

	/**
	 * A re-run of the same source data answers the same source references and hashes, so shillinq writes nothing new.
	 *
	 * @return void
	 */
	public function testARerunOfTheSameDataAnswersTheSameReferencesAndHashes(): void {
		$mutation = self::json(self::FIXTURES . '/mutation-302.json');
		$first    = $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction'];
		$second   = $this->map('eboekhouden-mutation', ['mutation' => $mutation, 'ledgerCodes' => self::ledgerCodes()])['transaction'];

		$this->assertSame(expected: $first['sourceRef'], actual: $second['sourceRef']);
		$this->assertSame(expected: $first['hash'], actual: $second['hash']);
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f]{64}$/', string: $first['hash']);
	}//end testARerunOfTheSameDataAnswersTheSameReferencesAndHashes()
}//end class
