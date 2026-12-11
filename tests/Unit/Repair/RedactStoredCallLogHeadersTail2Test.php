<?php

/**
 * Tail unit tests for RedactStoredCallLogHeaders.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\RedactStoredCallLogHeaders;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCP\DB\IResult;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use OCA\Integriq\Tests\Support\FunctionShadow;

/**
 * No register row, an unusable shard id, a response that is not JSON, and the step's name.
 */
#[CoversClass(RedactStoredCallLogHeaders::class)]
final class RedactStoredCallLogHeadersTail2Test extends TestCase {

	/**
	 * The app config values written.
	 *
	 * @var array<string, bool>
	 */
	private array $config = [];

	/**
	 * The repair over a database whose register lookup answers $registerRow.
	 *
	 * @param mixed $registerRow What the register/schema lookup fetches.
	 * @param array<int, array<string, mixed>> $rows The shard rows.
	 * @param IDBConnection|null $db A preconfigured database double.
	 *
	 * @return RedactStoredCallLogHeaders
	 */
	private function repair(mixed $registerRow, array $rows = [], ?IDBConnection $db = null): RedactStoredCallLogHeaders {
		$db = ($db ?? $this->createMock(IDBConnection::class));
		$db->method('tableExists')->willReturn(true);
		$db->method('executeQuery')->willReturnCallback(
			function (string $sql) use ($registerRow, $rows): IResult {
				$result = $this->createMock(IResult::class);
				$result->method('fetch')->willReturn($registerRow);
				$result->method('fetchAll')->willReturn($rows);
				return $result;
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(false);
		$appConfig->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		return new RedactStoredCallLogHeaders(db: $db, appConfig: $appConfig, registry: new SensitiveFieldRegistry());

	}//end repair()

	/**
	 * The step names what it does.
	 *
	 * @return void
	 */
	public function testName(): void {
		$this->assertSame(
			'Redact secret response headers in call records written before they were masked',
			$this->repair(registerRow: false)->getName()
		);

	}//end testName()

	/**
	 * Without the register and schema rows there is no table, and the step is done.
	 *
	 * @return void
	 */
	public function testNoRegisterRowMeansNoTable(): void {
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: no call record table yet; nothing to redact.');

		$this->repair(registerRow: false)->run(output: $output);

		$this->assertTrue($this->config[RedactStoredCallLogHeaders::MARKER_KEY]);

	}//end testNoRegisterRowMeansNoTable()

	/**
	 * A register row without usable ids names no table; nothing is asked of the shard.
	 *
	 * @return void
	 */
	public function testZeroIdsNameNoTable(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->never())->method('executeStatement');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: no call record table yet; nothing to redact.');

		$this->repair(registerRow: ['register_id' => '0', 'schema_id' => '34'], db: $db)->run(output: $output);

		$this->assertTrue($this->config[RedactStoredCallLogHeaders::MARKER_KEY]);

	}//end testZeroIdsNameNoTable()

	/**
	 * A stored response that is not a JSON object is left alone.
	 *
	 * @return void
	 */
	public function testNonJsonResponseIsLeftAlone(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->never())->method('executeStatement');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: redacted the response of 0 stored call record(s).');

		$this->repair(
			registerRow: ['register_id' => '12', 'schema_id' => '34'],
			rows: [['_id' => '1', 'response' => 'not json'], ['_id' => '2', 'response' => '"a string"']],
			db: $db
		)->run(output: $output);

	}//end testNonJsonResponseIsLeftAlone()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A redacted response that cannot be encoded again is left as stored, not overwritten.
	 *
	 * @return void
	 */
	public function testARedactedResponseThatCannotBeEncodedIsLeftAlone(): void {
		$stored = json_encode(['headers' => ['Authorization' => 'Bearer secret-token'], 'body' => '']);
		$withSecret = $this->createMock(IDBConnection::class);
		$withSecret->expects($this->once())->method('executeStatement');
		$this->repair(
			registerRow: ['register_id' => '12', 'schema_id' => '34'],
			rows: [['_id' => '1', 'response' => $stored]],
			db: $withSecret
		)->run(output: $this->createMock(IOutput::class));

		FunctionShadow::override('json_encode', static fn (): bool => false);
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->never())->method('executeStatement');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: redacted the response of 0 stored call record(s).');

		$this->repair(
			registerRow: ['register_id' => '12', 'schema_id' => '34'],
			rows: [['_id' => '1', 'response' => $stored]],
			db: $db
		)->run(output: $output);

	}//end testARedactedResponseThatCannotBeEncodedIsLeftAlone()
}//end class
