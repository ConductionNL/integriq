<?php

/**
 * An SFTP session maps phpseclib results onto entries and refusals.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\SftpSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers SftpSession over a scripted stand-in for phpseclib's SFTP client.
 */
#[CoversClass(SftpSession::class)]
final class SftpSessionTest extends TestCase {

	/**
	 * Builds a fake SFTP client whose every call returns the given result.
	 *
	 * @param mixed $result The value each transfer method returns.
	 *
	 * @return object The fake client, recording calls in its $calls property.
	 */
	private function fakeSftp(mixed $result): object {
		return new class ($result) {
			/**
			 * @var list<array{0: string, 1: array<int, mixed>}>
			 */
			public array $calls = [];

			public function __construct(private mixed $result) {
			}

			public function rawlist(string $dir): mixed {
				$this->calls[] = ['rawlist', [$dir]];
				return $this->result;
			}

			public function get(string $path, mixed $target): mixed {
				$this->calls[] = ['get', [$path, $target]];
				return $this->result;
			}

			public function put(string $path, mixed $source): mixed {
				$this->calls[] = ['put', [$path, $source]];
				return $this->result;
			}

			public function rename(string $from, string $to): mixed {
				$this->calls[] = ['rename', [$from, $to]];
				return $this->result;
			}

			public function delete(string $path, bool $recursive): mixed {
				$this->calls[] = ['delete', [$path, $recursive]];
				return $this->result;
			}

			public function disconnect(): void {
				$this->calls[] = ['disconnect', []];
			}
		};
	}//end fakeSftp()

	/**
	 * An unreadable folder is refused with its path in the message.
	 *
	 * @return void
	 */
	public function testListDirectoryRefusesUnreadableFolder(): void {
		$session = new SftpSession($this->fakeSftp(false));

		$this->expectException(RemoteFileException::class);
		$this->expectExceptionMessage('The folder "/in" cannot be read on the server.');
		$session->listDirectory('/in');
	}//end testListDirectoryRefusesUnreadableFolder()

	/**
	 * A raw listing becomes entries without the dot entries.
	 *
	 * @return void
	 */
	public function testListDirectoryMapsEntries(): void {
		$session = new SftpSession(
			$this->fakeSftp(
				[
					'.'     => ['type' => 2],
					'..'    => ['type' => 2],
					'a.csv' => ['size' => '12', 'mtime' => '1700000000', 'type' => 1],
					'sub'   => ['type' => 2],
				]
			)
		);

		$this->assertSame(
			[
				['name' => 'a.csv', 'size' => 12, 'modifiedAt' => 1700000000, 'isDirectory' => false],
				['name' => 'sub', 'size' => null, 'modifiedAt' => null, 'isDirectory' => true],
			],
			$session->listDirectory('/in')
		);
	}//end testListDirectoryMapsEntries()

	/**
	 * Every failed transfer is refused with the path in the message.
	 *
	 * @return void
	 */
	public function testFailedTransfersAreRefused(): void {
		$session  = new SftpSession($this->fakeSftp(false));
		$messages = [];
		$actions  = [
			static fn () => $session->fetch('/in/a', 'target'),
			static fn () => $session->deliver('/out/b', 'source'),
			static fn () => $session->move('/in/a', '/done/a'),
			static fn () => $session->delete('/in/c'),
		];
		foreach ($actions as $action) {
			try {
				$action();
				$this->fail('expected a refusal');
			} catch (RemoteFileException $e) {
				$messages[] = $e->getMessage();
			}
		}

		$this->assertSame(
			[
				'The file "/in/a" cannot be read on the server.',
				'The file "/out/b" cannot be written on the server.',
				'The file "/in/a" cannot be moved to "/done/a" on the server.',
				'The file "/in/c" cannot be deleted on the server.',
			],
			$messages
		);
	}//end testFailedTransfersAreRefused()

	/**
	 * Successful transfers pass their arguments through and close disconnects.
	 *
	 * @return void
	 */
	public function testSuccessfulTransfersReachTheClient(): void {
		$sftp    = $this->fakeSftp(true);
		$session = new SftpSession($sftp);

		$session->fetch('/in/a', 'target');
		$session->deliver('/out/b', 'source');
		$session->move('/in/a', '/done/a');
		$session->delete('/in/c');
		$session->close();

		$this->assertSame(
			[
				['get', ['/in/a', 'target']],
				['put', ['/out/b', 'source']],
				['rename', ['/in/a', '/done/a']],
				['delete', ['/in/c', false]],
				['disconnect', []],
			],
			$sftp->calls
		);
	}//end testSuccessfulTransfersReachTheClient()
}//end class
