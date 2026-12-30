<?php

/**
 * Unit tests for RedactStoredCallLogHeaders: old call records lose their raw secret headers (#2844).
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
use OCA\Integriq\Service\Security\StoredResponseMasker;
use OCP\DB\IResult;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * RedactStoredCallLogHeaders over a fake shard table, with the engine's real masking.
 */
final class RedactStoredCallLogHeadersTest extends TestCase {

	/**
	 * The shard table rows by `_id`: the stored `response` column.
	 *
	 * @var array<int, string|null>
	 */
	private array $rows = [];

	/**
	 * The app config values.
	 *
	 * @var array<string, bool>
	 */
	private array $config = [];

	/**
	 * Whether the call_log schema resolves to a table.
	 *
	 * @var bool
	 */
	private bool $tableExists = true;

	/**
	 * Whether every update throws.
	 *
	 * @var bool
	 */
	private bool $updateFails = false;

	/**
	 * The updates made: [_id, response].
	 *
	 * @var array<int, array{0:int,1:string}>
	 */
	private array $updates = [];

	/**
	 * The table names the queries named.
	 *
	 * @var array<int, string>
	 */
	private array $sql = [];

	/**
	 * Three records: one with a raw Set-Cookie and an issued token, one already masked, one without a response.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->rows = [
			3 => json_encode([
				'statusCode' => 200,
				'headers' => ['Set-Cookie' => ['sid=abc123; HttpOnly'], 'Content-Type' => ['application/json']],
				'body' => '{"access_token":"eyJraw","name":"x"}',
			]),
			7 => json_encode(['statusCode' => 200, 'headers' => ['Set-Cookie' => ['***REDACTED***']], 'body' => 'ok']),
			9 => null,
		];
	}

	/**
	 * An old record's Set-Cookie and issued token are masked; the rest of it is kept.
	 *
	 * @return void
	 */
	public function testAnOldRecordsSetCookieIsMasked(): void {
		$this->repair()->run(output: $this->createMock(IOutput::class));

		$response = json_decode((string)$this->rows[3], true);
		$this->assertSame(['***REDACTED***'], $response['headers']['Set-Cookie']);
		$this->assertSame(['application/json'], $response['headers']['Content-Type'], 'Other headers are kept.');
		$this->assertStringNotContainsString('eyJraw', $response['body'], 'An issued token in the body is masked too.');
		$this->assertStringContainsString('"name":"x"', $response['body']);
		$this->assertSame(200, $response['statusCode']);
		$this->assertTrue($this->config[RedactStoredCallLogHeaders::MARKER_KEY]);
	}

	/**
	 * A record that is already masked, or has no response, is not written.
	 *
	 * @return void
	 */
	public function testOnlyChangedRecordsAreWritten(): void {
		$this->repair()->run(output: $this->createMock(IOutput::class));

		$this->assertSame([3], array_column($this->updates, 0));
		foreach ($this->sql as $statement) {
			$this->assertMatchesRegularExpression('/openregister_(table_12_34|registers)/', $statement);
		}
	}

	/**
	 * Once run, the step does nothing on a later upgrade.
	 *
	 * @return void
	 */
	public function testItRunsOnce(): void {
		$this->repair()->run(output: $this->createMock(IOutput::class));
		$this->updates = [];
		$this->rows[11] = json_encode(['headers' => ['Authorization' => 'Bearer raw']]);

		$this->repair()->run(output: $this->createMock(IOutput::class));

		$this->assertSame([], $this->updates);
	}

	/**
	 * Without a call record table there is nothing to do, and the step is done.
	 *
	 * @return void
	 */
	public function testWithoutATableItIsDone(): void {
		$this->tableExists = false;

		$this->repair()->run(output: $this->createMock(IOutput::class));

		$this->assertSame([], $this->updates);
		$this->assertTrue($this->config[RedactStoredCallLogHeaders::MARKER_KEY]);
	}

	/**
	 * A failed update warns, never throws, and leaves the marker unset so the next upgrade continues.
	 *
	 * @return void
	 */
	public function testAFailureLeavesTheMarkerUnset(): void {
		$this->updateFails = true;
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning');

		$this->repair()->run(output: $output);

		$this->assertArrayNotHasKey(RedactStoredCallLogHeaders::MARKER_KEY, $this->config);
	}

	/**
	 * The repair step over the fake table.
	 *
	 * @return RedactStoredCallLogHeaders
	 */
	private function repair(): RedactStoredCallLogHeaders {
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturnCallback(
			fn (string $table): bool => $this->tableExists === true && $table === 'openregister_table_12_34'
		);
		$db->method('executeQuery')->willReturnCallback(
			function (string $sql, array $params = []): IResult {
				$this->sql[] = $sql;
				$result = $this->createMock(IResult::class);
				if (str_contains($sql, 'openregister_registers') === true) {
					$this->assertSame(['integriq', 'call_log', 'integriq'], $params);
					$result->method('fetch')->willReturn(['register_id' => '12', 'schema_id' => '34']);
					return $result;
				}

				$rows = [];
				foreach ($this->rows as $id => $response) {
					if ($id > $params[0]) {
						$rows[] = ['_id' => (string)$id, 'response' => $response];
					}
				}

				$result->method('fetchAll')->willReturn($rows);
				return $result;
			}
		);
		$db->method('executeStatement')->willReturnCallback(
			function (string $sql, array $params = []): int {
				if ($this->updateFails === true) {
					throw new RuntimeException('database down');
				}

				$this->sql[] = $sql;
				$this->rows[(int)$params[1]] = $params[0];
				$this->updates[] = [(int)$params[1], $params[0]];
				return 1;
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(
			fn (string $app, string $key, bool $default = false): bool => ($this->config[$key] ?? $default)
		);
		$appConfig->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		return new RedactStoredCallLogHeaders(db: $db, appConfig: $appConfig, masker: new StoredResponseMasker(registry: new SensitiveFieldRegistry()));
	}
}
