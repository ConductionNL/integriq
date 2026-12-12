<?php

/**
 * The case-system mock answers unknown references and refuses bad input.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\CaseSystem
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CaseSystem;

use OCA\Integriq\Service\CaseSystem\CaseSystemMock;
use OCA\Integriq\Service\CaseSystem\CaseSystemRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the empty answers and the refusals of CaseSystemMock.
 */
#[CoversClass(CaseSystemMock::class)]
final class CaseSystemMockTest extends TestCase {

	/**
	 * An unknown case reads as an empty case.
	 *
	 * @return void
	 */
	public function testUnknownCaseReadsEmpty(): void {
		$this->assertSame(
			['url' => '', 'identification' => '', 'title' => ''],
			(new CaseSystemMock())->run('read-case', ['reference' => 'ZAAK-NOPE'])
		);
	}//end testUnknownCaseReadsEmpty()

	/**
	 * An unknown case lists no documents.
	 *
	 * @return void
	 */
	public function testUnknownCaseListsNoDocuments(): void {
		$this->assertSame(['documents' => []], (new CaseSystemMock())->run('list-documents', ['case' => '']));
	}//end testUnknownCaseListsNoDocuments()

	/**
	 * Refused requests with their status and message.
	 *
	 * @return array<string, array{0: string, 1: array<string, string>, 2: int, 3: string}>
	 */
	public static function refusals(): array {
		return [
			'unknown document' => ['read-document', ['document' => 'https://x.invalid/d'], 404, 'The case system holds no document at https://x.invalid/d.'],
			'unknown kind' => ['add-document', ['kind' => 'memo', 'case' => 'ZAAK-2026-0001'], 422, 'The kind "memo" has no document type in this case system\'s kinds table.'],
			'unknown case' => ['add-document', ['kind' => 'agenda', 'case' => 'ZAAK-NOPE'], 404, 'The case system holds no case at ZAAK-NOPE.'],
			'wrong kind' => ['create-case', ['kind' => 'other', 'date' => '2026-10-08'], 422, 'create-case needs kind "meeting" and a date as year-month-day.'],
			'bad date' => ['create-case', ['kind' => 'meeting', 'date' => '2026-02-30'], 422, 'create-case needs kind "meeting" and a date as year-month-day.'],
		];
	}//end refusals()

	/**
	 * Bad input is refused with the matching status.
	 *
	 * @param string                $operation The operation.
	 * @param array<string, string> $body      The request body.
	 * @param int                   $status    The expected status.
	 * @param string                $message   The expected message.
	 *
	 * @return void
	 */
	#[DataProvider('refusals')]
	public function testRefusals(string $operation, array $body, int $status, string $message): void {
		try {
			(new CaseSystemMock())->run($operation, $body);
			$this->fail('expected a refusal');
		} catch (CaseSystemRefusal $refusal) {
			$this->assertSame($status, $refusal->getStatus());
			$this->assertSame($message, $refusal->getMessage());
		}
	}//end testRefusals()
}//end class
