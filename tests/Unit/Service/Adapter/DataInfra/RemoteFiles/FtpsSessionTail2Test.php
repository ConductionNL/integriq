<?php

/**
 * FtpsSessionTail2Test
 *
 * A file whose modification time the server cannot answer (MDTM refused or the
 * connection failing) reads as an unknown time, never as an error.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-29-sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-a-partners-sftp-or-ftps-server-is-a-source-req-sftp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\FtpsSession;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Covers FtpsSession::modifiedTimeOf's failure path against a closed local port.
 */
#[CoversClass(FtpsSession::class)]
#[UsesClass(RemoteServer::class)]
final class FtpsSessionTail2Test extends TestCase {

	/**
	 * A failed MDTM request yields null rather than throwing.
	 *
	 * @return void
	 */
	public function testAnUnanswerableModifiedTimeIsNull(): void {
		// Bind and release a port so nothing listens on it: curl fails to connect at once.
		$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
		self::assertNotFalse($socket);
		$name = (string) stream_socket_get_name($socket, false);
		$port = (int) substr($name, strrpos($name, ':') + 1);
		fclose($socket);

		$session = new FtpsSession(
			server: new RemoteServer(protocol: 'ftps', host: '127.0.0.1', port: $port, username: 'partner', rootPath: '/', hostKeyFingerprint: '', authMode: 'password', credentialId: ''),
			password: 's3cret'
		);

		$method = new ReflectionMethod(FtpsSession::class, 'modifiedTimeOf');
		self::assertNull($method->invoke($session, '/outbox/a.csv'));
	}//end testAnUnanswerableModifiedTimeIsNull()
}//end class
