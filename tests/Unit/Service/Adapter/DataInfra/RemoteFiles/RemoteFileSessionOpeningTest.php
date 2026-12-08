<?php

/**
 * Opening a remote file session: availability, protocol choice, host key and key login.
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
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\HostKeyPin;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileSessionFactory;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteServer;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\SftpSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers RemoteFileSessionFactory::open() and presentedFingerprint().
 */
#[CoversClass(RemoteFileSessionFactory::class)]
#[UsesClass(HostKeyPin::class)]
#[UsesClass(RemoteServer::class)]
#[UsesClass(SftpSession::class)]
#[UsesClass(FtpsSession::class)]
#[UsesClass(RemoteFileException::class)]
final class RemoteFileSessionOpeningTest extends TestCase {

	/**
	 * The server's key line.
	 */
	private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

	/**
	 * Reset the stand-in's shared state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		FakeSftpConnection::$hostKey     = self::KEY;
		FakeSftpConnection::$instances   = [];
		FakeSftpConnection::$loginResult = true;

	}//end setUp()

	/**
	 * A server with the given protocol, pin and auth mode.
	 *
	 * @param string $protocol `sftp` or `ftps`.
	 * @param string $pin      The pinned fingerprint.
	 * @param string $authMode `password` or `ssh-key`.
	 *
	 * @return RemoteServer
	 */
	private function server(string $protocol='sftp', string $pin='', string $authMode='password'): RemoteServer {
		return new RemoteServer(
			protocol: $protocol,
			host: 'sftp.example.nl',
			port: 2222,
			username: 'gemeente',
			rootPath: '/outgoing',
			hostKeyFingerprint: $pin,
			authMode: $authMode,
			credentialId: 'cred-1'
		);

	}//end server()

	/**
	 * The fingerprint of the stand-in's key.
	 *
	 * @return string
	 */
	private function pin(): string {
		return (new HostKeyPin())->fingerprintOf(publicKey: self::KEY);

	}//end pin()

	/**
	 * An unavailable protocol is refused, naming what is missing.
	 *
	 * @return void
	 */
	public function testAnUnavailableProtocolIsRefused(): void {
		$this->expectException(exception: RemoteFileException::class);
		$this->expectExceptionMessage(message: 'SFTP is not available on this instance: phpseclib 3 is not installed.');

		(new RemoteFileSessionFactory(sftpClass: 'No\\Such\\Sftp'))->open(server: $this->server(), secret: 'geheim');

	}//end testAnUnavailableProtocolIsRefused()

	/**
	 * An FTPS server opens an FTPS session without touching SFTP.
	 *
	 * @return void
	 */
	public function testAnFtpsServerOpensAnFtpsSession(): void {
		if (function_exists('curl_init') === false || defined('CURLUSESSL_ALL') === false) {
			$this->markTestSkipped(message: 'curl with TLS is not installed');
		}

		$session = (new RemoteFileSessionFactory(sftpClass: FakeSftpConnection::class))->open(server: $this->server(protocol: 'ftps'), secret: 'geheim');

		$this->assertInstanceOf(expected: FtpsSession::class, actual: $session);
		$this->assertSame(expected: [], actual: FakeSftpConnection::$instances);

	}//end testAnFtpsServerOpensAnFtpsSession()

	/**
	 * An SFTP server connects to its host and port, checks the pin and logs in.
	 *
	 * @return void
	 */
	public function testAnSftpServerConnectsChecksThePinAndLogsIn(): void {
		$session = (new RemoteFileSessionFactory(sftpClass: FakeSftpConnection::class))->open(server: $this->server(pin: $this->pin()), secret: 'geheim');

		$this->assertInstanceOf(expected: SftpSession::class, actual: $session);
		$this->assertCount(expectedCount: 1, haystack: FakeSftpConnection::$instances);
		$sftp = FakeSftpConnection::$instances[0];
		$this->assertSame(expected: ['sftp.example.nl', 2222, 15], actual: $sftp->connectedTo);
		$this->assertSame(expected: ['hostkey', 'login:gemeente'], actual: $sftp->calls);
		$this->assertSame(expected: 'geheim', actual: $sftp->credential);

	}//end testAnSftpServerConnectsChecksThePinAndLogsIn()

	/**
	 * An ssh-key server logs in with the loaded private key, not the raw text.
	 *
	 * @return void
	 */
	public function testAnSshKeyServerLogsInWithTheLoadedKey(): void {
		if (class_exists(RemoteFileSessionFactory::KEY_LOADER_CLASS) === false) {
			$this->markTestSkipped(message: 'phpseclib 3 is not installed');
		}

		$private = \phpseclib3\Crypt\EC::createKey('Ed25519');
		(new RemoteFileSessionFactory(sftpClass: FakeSftpConnection::class))->open(
			server: $this->server(pin: $this->pin(), authMode: 'ssh-key'),
			secret: $private->toString('OpenSSH')
		);

		$credential = FakeSftpConnection::$instances[0]->credential;
		$this->assertInstanceOf(expected: \phpseclib3\Crypt\Common\PrivateKey::class, actual: $credential);
		$this->assertSame(expected: $private->getPublicKey()->toString('OpenSSH'), actual: $credential->getPublicKey()->toString('OpenSSH'));

	}//end testAnSshKeyServerLogsInWithTheLoadedKey()

	/**
	 * The presented fingerprint is read over a fresh connection that is closed after.
	 *
	 * @return void
	 */
	public function testThePresentedFingerprintIsReadAndTheConnectionClosed(): void {
		$fingerprint = (new RemoteFileSessionFactory(sftpClass: FakeSftpConnection::class))->presentedFingerprint(server: $this->server());

		$this->assertSame(expected: $this->pin(), actual: $fingerprint);
		$this->assertSame(expected: ['hostkey', 'disconnect'], actual: FakeSftpConnection::$instances[0]->calls);

	}//end testThePresentedFingerprintIsReadAndTheConnectionClosed()

	/**
	 * A server presenting no key is refused, and still disconnected.
	 *
	 * @return void
	 */
	public function testAServerPresentingNoKeyIsRefused(): void {
		FakeSftpConnection::$hostKey = false;

		try {
			(new RemoteFileSessionFactory(sftpClass: FakeSftpConnection::class))->presentedFingerprint(server: $this->server());
			$this->fail(message: 'a server without a key gave a fingerprint');
		} catch (RemoteFileException $exception) {
			$this->assertSame(expected: 'The SFTP server sftp.example.nl presented no host key.', actual: $exception->getMessage());
		}

		$this->assertSame(expected: ['hostkey', 'disconnect'], actual: FakeSftpConnection::$instances[0]->calls);

	}//end testAServerPresentingNoKeyIsRefused()

}//end class

/**
 * A stand-in for phpseclib3\Net\SFTP constructed by class name.
 */
final class FakeSftpConnection {

	/**
	 * The host key every instance presents.
	 *
	 * @var string|false
	 */
	public static string|false $hostKey = '';

	/**
	 * Whether a login succeeds.
	 *
	 * @var bool
	 */
	public static bool $loginResult = true;

	/**
	 * Every instance constructed.
	 *
	 * @var list<self>
	 */
	public static array $instances = [];

	/**
	 * What this instance was asked, in order.
	 *
	 * @var list<string>
	 */
	public array $calls = [];

	/**
	 * Host, port and timeout.
	 *
	 * @var list<mixed>
	 */
	public array $connectedTo;

	/**
	 * The credential the login received.
	 *
	 * @var mixed
	 */
	public mixed $credential = null;

	/**
	 * Constructor.
	 *
	 * @param string $host    The host.
	 * @param int    $port    The port.
	 * @param int    $timeout The timeout.
	 */
	public function __construct(string $host, int $port, int $timeout) {
		$this->connectedTo = [$host, $port, $timeout];
		self::$instances[] = $this;

	}//end __construct()

	/**
	 * The presented key.
	 *
	 * @return string|false
	 */
	public function getServerPublicHostKey(): string|false {
		$this->calls[] = 'hostkey';
		return self::$hostKey;

	}//end getServerPublicHostKey()

	/**
	 * Log in.
	 *
	 * @param string $user       The user.
	 * @param mixed  $credential The password or key.
	 *
	 * @return bool
	 */
	public function login(string $user, mixed $credential): bool {
		$this->calls[]    = 'login:' . $user;
		$this->credential = $credential;
		return self::$loginResult;

	}//end login()

	/**
	 * Close.
	 *
	 * @return void
	 */
	public function disconnect(): void {
		$this->calls[] = 'disconnect';

	}//end disconnect()

}//end class
