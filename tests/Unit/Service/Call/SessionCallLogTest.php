<?php

/**
 * SessionCallLog writes a session login as an outbound CallLog row without its secrets.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\SessionCallLog;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;

/**
 * The row holds method, path, status and duration, as a system write to call_log.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-session-login-is-in-the-call-log-without-its-secrets
 */
class SessionCallLogTest extends TestCase {

	/**
	 * The row is saved unscoped to integriq/call_log with only the login's line, status and duration.
	 *
	 * @return void
	 */
	public function testItSavesTheLoginAsAnOutboundRow(): void {
		$saved = [];
		$objectService = $this->createMock(originalClassName: ObjectService::class);
		$objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$arguments) use (&$saved): ObjectEntity {
				$saved = $arguments;
				return new ObjectEntity();
			}
		);

		$source = new ObjectEntity();
		$source->setUuid('5e55a0b1-0000-4000-8000-000000000001');
		$source->setObject(['auth' => 'session-login']);

		(new SessionCallLog(objectService: $objectService))->record(
			source: $source,
			exchange: ['method' => 'POST', 'path' => '/v1/session', 'statusCode' => 200, 'statusMessage' => 'OK', 'durationMs' => 12]
		);

		[$row, $options, $rbac, $multitenancy] = $saved;
		$this->assertSame(expected: '5e55a0b1-0000-4000-8000-000000000001', actual: $row['source']);
		$this->assertSame(expected: 'outbound', actual: $row['direction']);
		$this->assertSame(expected: [200, 'OK', 12], actual: [$row['statusCode'], $row['statusMessage'], $row['durationMs']]);
		$this->assertSame(expected: ['method' => 'POST', 'path' => '/v1/session'], actual: $row['request']);
		$this->assertSame(expected: ['statusCode' => 200], actual: $row['response']);
		$this->assertInstanceOf(expected: ObjectSaveOptions::class, actual: $options);
		$this->assertFalse(condition: $rbac);
		$this->assertFalse(condition: $multitenancy);
	}//end testItSavesTheLoginAsAnOutboundRow()
}//end class
