<?php

/**
 * An FTPS folder listing (MLSD) is read into entries.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-a-partners-sftp-or-ftps-server-is-a-source-req-sftp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\FtpsSession;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers FtpsSession: MLSD parsing and URLs directly, the transfers against a
 * local server that refuses TLS (no real FTPS server in a unit run).
 */
#[CoversClass(FtpsSession::class)]
#[UsesClass(RemoteServer::class)]
final class FtpsSessionTest extends TestCase {

	/**
	 * A fake FTP server that refuses TLS: it logs every connection and command.
	 */
	private const FAKE_SERVER = <<<'PHP'
		<?php
		$log = $argv[1];
		$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
		$name = stream_socket_get_name($server, false);
		echo substr($name, strrpos($name, ':') + 1), "\n";
		while (($client = @stream_socket_accept($server, 10)) !== false) {
			file_put_contents($log, "CONNECT\n", FILE_APPEND);
			fwrite($client, "220 fake\r\n");
			while (($line = fgets($client)) !== false) {
				file_put_contents($log, trim($line) . "\n", FILE_APPEND);
				$command = strtoupper((string) strtok(trim($line), ' '));
				if ($command === 'QUIT') {
					fwrite($client, "221 bye\r\n");
					break;
				}
				fwrite($client, $command === 'AUTH' ? "534 TLS refused\r\n" : "530 not logged in\r\n");
			}
			fclose($client);
		}
		PHP;

	/**
	 * The fake server's process, while a test runs one.
	 *
	 * @var resource|null
	 */
	private $process = null;

	/**
	 * The fake server's command log.
	 *
	 * @var string
	 */
	private string $log = '';

	/**
	 * The fake server's script file.
	 *
	 * @var string
	 */
	private string $script = '';

	/**
	 * Stop the fake server and remove its files.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if (is_resource($this->process) === true) {
			proc_terminate($this->process);
			proc_close($this->process);
		}

		foreach ([$this->log, $this->script] as $file) {
			if ($file !== '' && is_file($file) === true) {
				unlink($file);
			}
		}
	}//end tearDown()

	/**
	 * Start the fake server and return a session pointed at it.
	 *
	 * @return FtpsSession
	 */
	private function sessionAtFakeServer(): FtpsSession {
		$this->script = (string) tempnam(sys_get_temp_dir(), 'iq-ftp-server');
		$this->log = (string) tempnam(sys_get_temp_dir(), 'iq-ftp-log');
		file_put_contents($this->script, self::FAKE_SERVER);
		$this->process = proc_open([PHP_BINARY, $this->script, $this->log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$port = (int) fgets($pipes[1]);
		self::assertGreaterThan(0, $port, 'the fake server did not start');

		return new FtpsSession(
			server: new RemoteServer(protocol: 'ftps', host: '127.0.0.1', port: $port, username: 'partner', rootPath: '/', hostKeyFingerprint: '', authMode: 'password', credentialId: ''),
			password: 's3cret'
		);
	}//end sessionAtFakeServer()

	/**
	 * The commands the fake server received.
	 *
	 * @return array<int,string>
	 */
	private function received(): array {
		return array_values(array_filter(explode("\n", (string) file_get_contents($this->log))));
	}//end received()

	/**
	 * Files and folders are read with their size and time; the folder itself and its parent are left out.
	 *
	 * @return void
	 */
	public function testAnMlsdAnswerIsReadIntoEntries(): void {
		$answer = "type=cdir;modify=20261114070000; .\r\n"
			. "type=pdir;modify=20261114070000; ..\r\n"
			. "type=file;size=1204;modify=20261114072500.123;perm=r; besluiten 2026-11-14.csv\r\n"
			. "type=dir;modify=20261101000000; processed\r\n"
			. "garbage-without-space\r\n";

		$this->assertSame(
			expected: [
				['name' => 'besluiten 2026-11-14.csv', 'size' => 1204, 'modifiedAt' => gmmktime(7, 25, 0, 11, 14, 2026), 'isDirectory' => false],
				['name' => 'processed', 'size' => null, 'modifiedAt' => gmmktime(0, 0, 0, 11, 1, 2026), 'isDirectory' => true],
			],
			actual: FtpsSession::parseMlsd(answer: $answer)
		);
	}//end testAnMlsdAnswerIsReadIntoEntries()

	/**
	 * A server path becomes a URL curl reads from the server root, not the login directory.
	 *
	 * @return void
	 */
	public function testAServerPathIsAddressedFromTheServerRoot(): void {
		$this->assertSame(
			expected: 'ftp://files.example.nl:21/%2Fhome/partner/exchange/outbox/besluiten%202026.csv',
			actual: FtpsSession::urlOf(host: 'files.example.nl', port: 21, path: '/home/partner/exchange/outbox/besluiten 2026.csv')
		);
		$this->assertSame(
			expected: 'ftp://files.example.nl:2121/%2F',
			actual: FtpsSession::urlOf(host: 'files.example.nl', port: 2121, path: '/')
		);
		$this->assertSame(
			expected: 'ftp://files.example.nl:21/%2Foutbox/',
			actual: FtpsSession::urlOf(host: 'files.example.nl', port: 21, path: 'outbox/')
		);
	}//end testAServerPathIsAddressedFromTheServerRoot()

	/**
	 * Facts without a value are ignored; a missing or unreadable time or size is null; a nameless line is skipped.
	 *
	 * @return void
	 */
	public function testIncompleteFactsAreReadAsUnknown(): void {
		$answer = "size=7; zonder-type.txt\n"
			. "type=file;junk;modify=gisteren;size=3; kapotte-tijd.txt\n"
			. "type=file;size=1; \n";

		$this->assertSame(
			expected: [
				['name' => 'zonder-type.txt', 'size' => 7, 'modifiedAt' => null, 'isDirectory' => false],
				['name' => 'kapotte-tijd.txt', 'size' => 3, 'modifiedAt' => null, 'isDirectory' => false],
			],
			actual: FtpsSession::parseMlsd(answer: $answer)
		);
	}//end testIncompleteFactsAreReadAsUnknown()

	/**
	 * A server that refuses TLS gets no login: a listing tries MLSD, falls back to LIST, and fails
	 * without the username or password ever being sent.
	 *
	 * @return void
	 */
	public function testAListingNeverLogsInWithoutTls(): void {
		$session = $this->sessionAtFakeServer();

		try {
			$session->listDirectory(directory: '/outbox/');
			self::fail('a server without TLS must be refused');
		} catch (RemoteFileException $exception) {
			self::assertStringStartsWith('The FTPS server 127.0.0.1 refused the request for "/outbox/": ', $exception->getMessage());
		}

		$received = $this->received();
		self::assertSame(2, count(array_keys($received, 'CONNECT', true)), 'MLSD first, then the LIST fallback');
		self::assertNotEmpty(preg_grep('/^AUTH /', $received), 'TLS was asked for');
		self::assertSame([], preg_grep('/^(USER|PASS)\b/', $received), 'no credentials in the clear');
	}//end testAListingNeverLogsInWithoutTls()

	/**
	 * Fetch, deliver, move and delete each fail with the server and path named when the server refuses.
	 *
	 * @return void
	 */
	public function testEveryTransferReportsTheRefusal(): void {
		$session = $this->sessionAtFakeServer();
		$stream = fopen('php://memory', 'w+');
		$messages = [];
		foreach ([
			static fn () => $session->fetch(path: '/outbox/a.csv', target: $stream),
			static fn () => $session->deliver(path: '/inbox/b.csv', source: $stream),
			static fn () => $session->move(from: '/outbox/a.csv', to: '/done/a.csv'),
			static fn () => $session->delete(path: '/outbox/a.csv'),
		] as $call) {
			try {
				$call();
				$messages[] = 'none';
			} catch (RemoteFileException $exception) {
				$messages[] = substr($exception->getMessage(), 0, (int) strpos($exception->getMessage(), '": ') + 1);
			}
		}

		fclose($stream);
		$session->close();
		self::assertSame(
			[
				'The FTPS server 127.0.0.1 refused the request for "/outbox/a.csv"',
				'The FTPS server 127.0.0.1 refused the request for "/inbox/b.csv"',
				'The FTPS server 127.0.0.1 refused the request for "/"',
				'The FTPS server 127.0.0.1 refused the request for "/"',
			],
			$messages
		);
		self::assertSame([], preg_grep('/^(USER|PASS|RNFR|RNTO|DELE)\b/', $this->received()));
	}//end testEveryTransferReportsTheRefusal()
}//end class
