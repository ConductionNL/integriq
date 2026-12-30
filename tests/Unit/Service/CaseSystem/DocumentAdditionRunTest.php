<?php

/**
 * Unit tests for the state of one add-document operation.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\CaseSystem
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/archive/2026-11-12-case-system-operations-for-decidiq/specs/case-system-operations/spec.md#requirement-adding-a-document-maps-kind-and-confidentiality-onto-zgw-req-cso-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CaseSystem;

use Error;
use OCA\Integriq\Service\CaseSystem\DocumentAdditionRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A run keeps the request it was made from and starts with nothing resolved yet.
 */
#[CoversClass(DocumentAdditionRun::class)]
final class DocumentAdditionRunTest extends TestCase {

	/**
	 * The request body, configuration and source name are kept as given.
	 *
	 * @return void
	 */
	public function testKeepsTheRequestItWasMadeFrom(): void {
		$body          = ['case' => 'https://zaken.example/zaken/1', 'name' => 'Besluit.pdf'];
		$configuration = ['zakenSource' => 'zrc', 'documentenSource' => 'drc'];

		$run = new DocumentAdditionRun(body: $body, configuration: $configuration, sourceName: 'decidiq');

		$this->assertSame($body, $run->body);
		$this->assertSame($configuration, $run->configuration);
		$this->assertSame('decidiq', $run->sourceName);
	}//end testKeepsTheRequestItWasMadeFrom()

	/**
	 * Nothing is resolved before the operation runs: every resolved field starts empty.
	 *
	 * @return void
	 */
	public function testStartsWithNothingResolved(): void {
		$run = new DocumentAdditionRun(body: [], configuration: [], sourceName: '');

		$this->assertSame(['', '', '', '', ''], [$run->case, $run->name, $run->type, $run->zaken, $run->documenten]);
	}//end testStartsWithNothingResolved()

	/**
	 * The operation fills the resolved fields one by one as it reads the request.
	 *
	 * @return void
	 */
	public function testTheResolvedFieldsAreFilledInAsTheOperationRuns(): void {
		$run             = new DocumentAdditionRun(body: [], configuration: [], sourceName: 'decidiq');
		$run->case       = 'https://zaken.example/zaken/1';
		$run->name       = 'Besluit.pdf';
		$run->type       = 'https://catalogi.example/informatieobjecttypen/7';
		$run->zaken      = 'zrc';
		$run->documenten = 'drc';

		$this->assertSame('https://zaken.example/zaken/1', $run->case);
		$this->assertSame('Besluit.pdf', $run->name);
		$this->assertSame('https://catalogi.example/informatieobjecttypen/7', $run->type);
		$this->assertSame('zrc', $run->zaken);
		$this->assertSame('drc', $run->documenten);
	}//end testTheResolvedFieldsAreFilledInAsTheOperationRuns()

	/**
	 * The request a run was made from cannot be changed afterwards.
	 *
	 * @return void
	 */
	public function testTheRequestIsReadOnly(): void {
		$run = new DocumentAdditionRun(body: ['name' => 'a.pdf'], configuration: [], sourceName: 'decidiq');

		$this->expectException(Error::class);
		$run->body = ['name' => 'b.pdf'];
	}//end testTheRequestIsReadOnly()
}//end class
