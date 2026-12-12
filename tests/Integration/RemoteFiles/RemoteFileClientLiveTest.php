<?php

/**
 * Integration test: the SFTP and FTPS adapters against real servers.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The unit tests drive RemoteFileClient over fake sessions. This one drives it
 * over the real session factory (phpseclib for SFTP, curl for FTPS) and a real
 * server, so listing, transfer, moving, deleting, the root jail, the host key
 * pin and login refusal are answered by the server itself. It self-SKIPS
 * (never fails) unless a server is named:
 *
 *   INTEGRIQ_TEST_SFTP   host:port:user:password:rootPath of an SFTP server
 *   INTEGRIQ_TEST_FTPS   host:port:user:password:rootPath of an FTPS server
 *                        (explicit TLS, with a certificate this machine trusts)
 *
 * The root path must hold a writable `outbox` and `archive` folder. The test
 * writes files named after its own run into them and removes them again. The
 * credential broker and the egress guard are doubles: the broker hands back the
 * password, the guard allows the test server.
 *
 * Run it for real:
 *   INTEGRIQ_TEST_SFTP=127.0.0.1:2222:partner:secret:/home/partner/exchange \
 *   INTEGRIQ_TEST_FTPS=127.0.0.1:2121:partner:secret:/home/partner/exchange \
 *   vendor/bin/phpunit -c phpunit-unit.xml --testsuite "Integration Tests" \
 *       --filter RemoteFileClientLiveTest
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Integration\RemoteFiles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-29-sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-a-partners-sftp-or-ftps-server-is-a-source-req-sftp-001
 */

namespace OCA\Integriq\Tests\Integration\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\HostKeyPin;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileClient;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileSessionFactory;
use OCA\Integriq\Service\Security\EgressGuardInterface;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Transfer, jail, pin and login on a live SFTP and FTPS server.
 */
class RemoteFileClientLiveTest extends TestCase {

	/**
	 * The servers this run may use, one per protocol.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function servers(): array {
		return [
			'SFTP' => ['sftp', 'INTEGRIQ_TEST_SFTP'],
			'FTPS' => ['ftps', 'INTEGRIQ_TEST_FTPS'],
		];
	}//end servers()

	/**
	 * The connection named by an environment variable, or a skip.
	 *
	 * @param string $protocol The protocol.
	 * @param string $env      The variable naming the server.
	 *
	 * @return array{host: string, port: string, user: string, password: string, root: string}
	 */
	private function server(string $protocol, string $env): array {
		$value = getenv($env);
		if (is_string($value) === false || $value === '') {
			$this->markTestSkipped(message: $env . ' is not set; no ' . strtoupper($protocol) . ' server to run against.');
		}

		if ((new RemoteFileSessionFactory())->isAvailable(protocol: $protocol) === false) {
			$this->markTestSkipped(message: strtoupper($protocol) . ' is not available in this PHP.');
		}

		$parts = explode(separator: ':', string: $value, limit: 5);
		$this->assertCount(expectedCount: 5, haystack: $parts, message: $env . ' must be host:port:user:password:rootPath');

		return ['host' => $parts[0], 'port' => $parts[1], 'user' => $parts[2], 'password' => $parts[3], 'root' => $parts[4]];
	}//end server()

	/**
	 * The client, with a broker that hands back the given password and a guard that allows the server.
	 *
	 * @param string $password The secret the broker resolves.
	 *
	 * @return RemoteFileClient
	 */
	private function client(string $password): RemoteFileClient {
		$broker = $this->createMock(originalClassName: CredentialBrokerService::class);
		$broker->method('resolveInjectable')->willReturn($password);

		return new RemoteFileClient(
			credentialBroker: $broker,
			egressGuard: $this->createMock(originalClassName: EgressGuardInterface::class),
			sessionFactory: new RemoteFileSessionFactory()
		);
	}//end client()

	/**
	 * A source over the given server.
	 *
	 * @param string               $protocol    The protocol.
	 * @param array<string,string> $server      The connection.
	 * @param string               $fingerprint The pinned host key, SFTP only.
	 *
	 * @return array<string,mixed>
	 */
	private static function source(string $protocol, array $server, string $fingerprint=''): array {
		return [
			'type' => $protocol,
			'location' => $server['host'],
			'configuration' => [
				'port' => (int) $server['port'],
				'username' => $server['user'],
				'rootPath' => $server['root'],
				'hostKeyFingerprint' => $fingerprint,
				'authentication' => ['mode' => 'password', 'credentialRef' => ['credentialId' => 'live-test']],
			],
		];
	}//end source()

	/**
	 * The source for a server, pinned to the key it presents when it is SFTP.
	 *
	 * @param string               $protocol The protocol.
	 * @param array<string,string> $server   The connection.
	 *
	 * @return array<string,mixed>
	 */
	private function pinnedSource(string $protocol, array $server): array {
		$source = self::source(protocol: $protocol, server: $server);
		if ($protocol === 'sftp') {
			$fingerprint = $this->client(password: $server['password'])->presentedHostKey(source: $source);
			$source      = self::source(protocol: $protocol, server: $server, fingerprint: $fingerprint);
		}

		return $source;
	}//end pinnedSource()

	/**
	 * A stream holding the given text.
	 *
	 * @param string $content The bytes.
	 *
	 * @return resource
	 */
	private static function stream(string $content) {
		$stream = fopen('php://temp', 'w+');
		fwrite($stream, $content);
		rewind($stream);

		return $stream;
	}//end stream()

	/**
	 * The listed entries with the given name.
	 *
	 * @param array<int, \OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileEntry> $entries The listing.
	 * @param string                                                                     $name    The file name.
	 *
	 * @return array<int, \OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileEntry>
	 */
	private static function named(array $entries, string $name): array {
		return array_values(array_filter($entries, static fn ($entry): bool => $entry->name === $name));
	}//end named()

	/**
	 * A file delivered to the outbox is listed with its size, fetched byte for byte, moved to the archive and deleted.
	 *
	 * @param string $protocol The protocol.
	 * @param string $env      The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testAFileGoesRoundTheOutboxAndArchive(string $protocol, string $env): void {
		$server = $this->server(protocol: $protocol, env: $env);
		$client = $this->client(password: $server['password']);
		$source = $this->pinnedSource(protocol: $protocol, server: $server);

		$name    = 'live-' . $protocol . '-' . bin2hex(random_bytes(4)) . '.csv';
		$content = "zaaknummer;onderwerp\nZ-0001;Kapvergunning Dorpsstraat 12\n";

		$client->deliver(source: $source, path: 'outbox/' . $name, stream: self::stream(content: $content));
		try {
			$listed = self::named(entries: $client->listFiles(source: $source, path: 'outbox', pattern: '*.csv'), name: $name);
			$this->assertCount(expectedCount: 1, haystack: $listed, message: 'the delivered file is listed');
			$this->assertSame(expected: 'outbox/' . $name, actual: $listed[0]->path);
			$this->assertSame(expected: strlen($content), actual: $listed[0]->size);

			$target = fopen('php://temp', 'w+');
			$client->fetch(source: $source, path: 'outbox/' . $name, target: $target);
			rewind($target);
			$this->assertSame(expected: $content, actual: stream_get_contents($target));

			$client->move(source: $source, from: 'outbox/' . $name, to: 'archive/' . $name);
			$this->assertSame(expected: [], actual: self::named(entries: $client->listFiles(source: $source, path: 'outbox'), name: $name));
			$this->assertCount(expectedCount: 1, haystack: self::named(entries: $client->listFiles(source: $source, path: 'archive'), name: $name));
		} finally {
			foreach (['outbox/', 'archive/'] as $folder) {
				try {
					$client->delete(source: $source, path: $folder . $name);
				} catch (RemoteFileException) {
					// Already moved or deleted.
				}
			}
		}

		$this->assertSame(expected: [], actual: self::named(entries: $client->listFiles(source: $source, path: 'archive'), name: $name));
	}//end testAFileGoesRoundTheOutboxAndArchive()

	/**
	 * A path that climbs out of the root is refused before the server is asked.
	 *
	 * @param string $protocol The protocol.
	 * @param string $env      The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testAPathWithDotDotIsRefused(string $protocol, string $env): void {
		$server = $this->server(protocol: $protocol, env: $env);

		$this->expectException(exception: RemoteFileException::class);
		$this->client(password: $server['password'])->listFiles(source: self::source(protocol: $protocol, server: $server), path: '../');
	}//end testAPathWithDotDotIsRefused()

	/**
	 * A wrong password is refused, and the refusal does not carry it.
	 *
	 * @param string $protocol The protocol.
	 * @param string $env      The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testAWrongPasswordIsRefusedWithoutCarryingIt(string $protocol, string $env): void {
		$server = $this->server(protocol: $protocol, env: $env);
		$source = $this->pinnedSource(protocol: $protocol, server: $server);
		$wrong  = 'not-the-password-' . bin2hex(random_bytes(4));

		try {
			$this->client(password: $wrong)->listFiles(source: $source, path: 'outbox');
			$this->fail(message: 'a wrong password must not log in');
		} catch (RemoteFileException $e) {
			$this->assertStringNotContainsString(needle: $wrong, haystack: $e->getMessage());
		}
	}//end testAWrongPasswordIsRefusedWithoutCarryingIt()

	/**
	 * An SFTP server presenting another key than the pinned one is refused, naming both fingerprints.
	 *
	 * @return void
	 */
	public function testAnSftpServerWithAnotherKeyIsRefusedNamingBothFingerprints(): void {
		$server    = $this->server(protocol: 'sftp', env: 'INTEGRIQ_TEST_SFTP');
		$client    = $this->client(password: $server['password']);
		$presented = $client->presentedHostKey(source: self::source(protocol: 'sftp', server: $server));
		$pinned    = (new HostKeyPin())->fingerprintOf(publicKey: 'not the server key ' . bin2hex(random_bytes(8)));

		try {
			$client->listFiles(source: self::source(protocol: 'sftp', server: $server, fingerprint: $pinned), path: 'outbox');
			$this->fail(message: 'a mismatching host key must not connect');
		} catch (RemoteFileException $e) {
			$this->assertStringContainsString(needle: (new HostKeyPin())->normalise(fingerprint: $pinned), haystack: $e->getMessage());
			$this->assertStringContainsString(needle: (new HostKeyPin())->normalise(fingerprint: $presented), haystack: $e->getMessage());
		}
	}//end testAnSftpServerWithAnotherKeyIsRefusedNamingBothFingerprints()
}//end class
