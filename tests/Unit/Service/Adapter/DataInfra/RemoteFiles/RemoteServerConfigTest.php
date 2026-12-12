<?php

/**
 * An SFTP or FTPS source object is read into the server it points at.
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

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemotePath;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteServer;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteServerConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers RemoteServerConfig::serverOf().
 */
#[CoversClass(RemoteServerConfig::class)]
#[UsesClass(RemoteServer::class)]
#[UsesClass(RemotePath::class)]
final class RemoteServerConfigTest extends TestCase {

	/**
	 * A fully configured SFTP source: every setting is read, the host lower-cased and the root normalised.
	 *
	 * @return void
	 */
	public function testEverySettingIsRead(): void {
		$server = (new RemoteServerConfig())->serverOf(source: [
			'type' => 'SFTP',
			'location' => ' Files.Example.NL ',
			'configuration' => [
				'port' => '2222',
				'username' => 'partner',
				'rootPath' => 'home//partner/./exchange/',
				'hostKeyFingerprint' => 'SHA256:abc',
				'authentication' => ['mode' => 'key', 'credentialRef' => ['credentialId' => 'cred-1']],
			],
			'@self' => ['organisation' => 'org-1'],
			'organisation' => 'not-this-one',
		]);

		self::assertSame(
			['sftp', 'files.example.nl', 2222, 'partner', '/home/partner/exchange', 'SHA256:abc', 'key', 'cred-1', 'org-1'],
			[$server->protocol, $server->host, $server->port, $server->username, $server->rootPath, $server->hostKeyFingerprint, $server->authMode, $server->credentialId, $server->organisation]
		);
	}//end testEverySettingIsRead()

	/**
	 * A URL location supplies the protocol, host and port; the rest takes its defaults.
	 *
	 * @return void
	 */
	public function testAUrlLocationSuppliesProtocolHostAndPort(): void {
		$server = (new RemoteServerConfig())->serverOf(source: ['location' => 'ftps://[FTP.example.nl]:990/ignored', 'organisation' => 'org-2']);

		self::assertSame(
			['ftps', 'ftp.example.nl', 990, '', '/', '', 'password', '', 'org-2'],
			[$server->protocol, $server->host, $server->port, $server->username, $server->rootPath, $server->hostKeyFingerprint, $server->authMode, $server->credentialId, $server->organisation]
		);
	}//end testAUrlLocationSuppliesProtocolHostAndPort()

	/**
	 * Without a port the protocol's own is used; the configured port wins over the URL's.
	 *
	 * @return void
	 */
	public function testThePortDefaultsPerProtocolAndConfigurationWins(): void {
		$config = new RemoteServerConfig();

		self::assertSame(22, $config->serverOf(source: ['type' => 'sftp', 'location' => 'sftp.example.nl'])->port);
		self::assertSame(21, $config->serverOf(source: ['type' => 'ftps', 'location' => 'ftp.example.nl'])->port);
		self::assertSame(2121, $config->serverOf(source: ['location' => 'ftps://ftp.example.nl:990', 'configuration' => ['port' => 2121]])->port);
		self::assertSame('', $config->serverOf(source: ['type' => 'sftp', 'location' => 'sftp.example.nl'])->organisation);
	}//end testThePortDefaultsPerProtocolAndConfigurationWins()

	/**
	 * Sources the adapter cannot serve, with the reason.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string}>
	 */
	public static function refusedSources(): array {
		$protocol = 'The source type must be sftp or ftps; plain FTP is not supported because it sends the password in the clear.';
		$host = 'The source has no host: set its location to the server name, for example sftp.example.nl.';
		$port = 'The port of the source must be between 1 and 65535.';

		return [
			'plain ftp' => [['type' => 'ftp', 'location' => 'ftp.example.nl'], $protocol],
			'ftp url' => [['location' => 'ftp://ftp.example.nl'], $protocol],
			'no type' => [['location' => 'ftp.example.nl'], $protocol],
			'no host' => [['type' => 'sftp', 'location' => '  '], $host],
			'empty brackets' => [['type' => 'sftp', 'location' => '[]'], $host],
			'port zero' => [['type' => 'sftp', 'location' => 'x.nl', 'configuration' => ['port' => 0]], $port],
			'port too high' => [['type' => 'sftp', 'location' => 'x.nl', 'configuration' => ['port' => 65536]], $port],
		];
	}//end refusedSources()

	/**
	 * A source with an unsupported protocol, no host or a port out of range is refused.
	 *
	 * @param array<string,mixed> $source  The source.
	 * @param string              $message The refusal.
	 *
	 * @return void
	 */
	#[DataProvider('refusedSources')]
	public function testAnUnusableSourceIsRefused(array $source, string $message): void {
		$this->expectException(RemoteFileException::class);
		$this->expectExceptionMessage($message);

		(new RemoteServerConfig())->serverOf(source: $source);
	}//end testAnUnusableSourceIsRefused()

	/**
	 * The edges of the port range are accepted.
	 *
	 * @return void
	 */
	public function testThePortRangeEdgesAreAccepted(): void {
		$config = new RemoteServerConfig();

		self::assertSame(1, $config->serverOf(source: ['type' => 'sftp', 'location' => 'x.nl', 'configuration' => ['port' => 1]])->port);
		self::assertSame(65535, $config->serverOf(source: ['type' => 'sftp', 'location' => 'x.nl', 'configuration' => ['port' => 65535]])->port);
	}//end testThePortRangeEdgesAreAccepted()
}//end class
