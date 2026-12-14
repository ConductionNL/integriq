<?php

/**
 * FtpsSession against a scripted curl: the MLSD answer, the LIST fallback with MDTM times, and curl_init failing.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\FtpListing;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\FtpsSession;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteServer;
use OCA\Integriq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A unit run has no TLS-capable FTP server, so the successful answers come from curl shadows.
 */
#[CoversClass(FtpsSession::class)]
#[UsesClass(RemoteServer::class)]
#[UsesClass(FtpListing::class)]
final class FtpsSessionCurlShadowTest extends TestCase {

	/**
	 * Options set per handle, by object id.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $options = [];

	/**
	 * The requests curl was asked to run, as "<method> <url>".
	 *
	 * @var list<string>
	 */
	private array $requests = [];

	/**
	 * Drop the curl overrides.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		FunctionShadow::reset();
	}//end tearDown()

	/**
	 * A session for a partner server; nothing connects, curl is scripted.
	 *
	 * @return FtpsSession
	 */
	private function session(): FtpsSession {
		return new FtpsSession(
			server: new RemoteServer(protocol: 'ftps', host: 'ftp.partner.test', port: 990, username: 'partner', rootPath: '/', hostKeyFingerprint: '', authMode: 'password', credentialId: ''),
			password: 's3cret'
		);
	}//end session()

	/**
	 * Script curl: $answer gets the request's options and returns [result, fileTime, error].
	 *
	 * @param callable $answer fn(array $options): array{0: string|bool, 1: int, 2: string}.
	 *
	 * @return void
	 */
	private function scriptCurl(callable $answer): void {
		FunctionShadow::override('curl_init', static fn (): stdClass => new stdClass());
		FunctionShadow::override(
			'curl_setopt_array',
			function (array $args): bool {
				$this->options[spl_object_id($args[0])] = $args[1];
				return true;
			}
		);
		$last = [];
		FunctionShadow::override(
			'curl_exec',
			function (array $args) use ($answer, &$last): string|bool {
				$options = $this->options[spl_object_id($args[0])];
				$method = $options[CURLOPT_CUSTOMREQUEST] ?? (($options[CURLOPT_NOBODY] ?? false) === true ? 'HEAD' : 'GET');
				$this->requests[] = $method . ' ' . $options[CURLOPT_URL];
				$last = $answer($options);
				return $last[0];
			}
		);
		FunctionShadow::override('curl_error', static function () use (&$last): string {
			return $last[2];
		});
		FunctionShadow::override('curl_getinfo', static function () use (&$last): int {
			return $last[1];
		});
		FunctionShadow::override('curl_close', static fn (): null => null);
	}//end scriptCurl()

	/**
	 * A server that answers MLSD is read from that answer alone.
	 *
	 * @return void
	 */
	public function testAnMlsdAnswerIsTheListing(): void {
		$this->scriptCurl(static fn (array $options): array => ["type=file;size=12;modify=20261114072500; a.csv\r\ntype=dir;modify=20261114072500; archive\r\n", -1, '']);

		$entries = $this->session()->listDirectory(directory: '/outbox');

		self::assertSame(['a.csv', 'archive'], array_column($entries, 'name'));
		self::assertSame([false, true], array_column($entries, 'isDirectory'));
		self::assertSame(['MLSD ftp://ftp.partner.test:990/%2Foutbox/'], $this->requests);
	}//end testAnMlsdAnswerIsTheListing()

	/**
	 * Without MLSD the LIST answer is used, each file's time taken from MDTM where the server answers it.
	 *
	 * @return void
	 */
	public function testWithoutMlsdTheListIsReadAndFileTimesComeFromMdtm(): void {
		$listing = "-rw-r--r-- 1 owner group 1204 Nov 14 07:25 a.csv\r\n"
			. "-rw-r--r-- 1 owner group 20 Nov 14 07:25 b.csv\r\n"
			. "-rw-r--r-- 1 owner group 30 Nov 14 07:25 c.csv\r\n"
			. "drwxr-xr-x 2 owner group 4096 Nov 14 07:25 archive\r\n";
		$this->scriptCurl(
			static function (array $options) use ($listing): array {
				if (($options[CURLOPT_CUSTOMREQUEST] ?? '') === 'MLSD') {
					return [false, -1, 'Server denied you to change to the given directory (500)'];
				}

				if (($options[CURLOPT_NOBODY] ?? false) === true) {
					return match (basename($options[CURLOPT_URL])) {
						'a.csv' => [true, 1765000000, ''],
						'b.csv' => [true, -1, ''],
						default => [false, -1, '550 MDTM refused'],
					};
				}

				return [$listing, -1, ''];
			}
		);

		$entries = $this->session()->listDirectory(directory: '/outbox/');
		$fromList = (new FtpListing())->parse(answer: $listing, now: time());

		self::assertSame(['a.csv', 'b.csv', 'c.csv', 'archive'], array_column($entries, 'name'));
		self::assertSame(1765000000, $entries[0]['modifiedAt'], 'MDTM wins over the LIST time');
		self::assertSame($fromList[1]['modifiedAt'], $entries[1]['modifiedAt'], 'an unknown MDTM time keeps the LIST time');
		self::assertSame($fromList[2]['modifiedAt'], $entries[2]['modifiedAt'], 'a refused MDTM keeps the LIST time');
		self::assertNotNull($entries[1]['modifiedAt']);
		self::assertSame(
			[
				'MLSD ftp://ftp.partner.test:990/%2Foutbox/',
				'GET ftp://ftp.partner.test:990/%2Foutbox/',
				'HEAD ftp://ftp.partner.test:990/%2Foutbox/a.csv',
				'HEAD ftp://ftp.partner.test:990/%2Foutbox/b.csv',
				'HEAD ftp://ftp.partner.test:990/%2Foutbox/c.csv',
			],
			$this->requests,
			'no MDTM for a folder'
		);
	}//end testWithoutMlsdTheListIsReadAndFileTimesComeFromMdtm()

	/**
	 * When curl cannot even make a handle, nothing is sent and the caller gets a plain refusal.
	 *
	 * @return void
	 */
	public function testAHandleCurlCannotMakeIsRefused(): void {
		FunctionShadow::override('curl_init', static fn (): bool => false);

		$this->expectException(RemoteFileException::class);
		$this->expectExceptionMessage('The FTPS connection could not be prepared.');
		$this->session()->delete(path: '/outbox/a.csv');
	}//end testAHandleCurlCannotMakeIsRefused()
}//end class
