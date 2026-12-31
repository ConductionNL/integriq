<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileClient;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileSessionFactory;
use OCA\Integriq\Service\Adapter\DataInfra\SftpAdapter;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(\OCA\Integriq\Service\Adapter\DataInfra\SftpAdapter::class)]
final class SftpAdapterTest extends TestCase {

	public function testTheLabelIsTranslated(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->expects($this->once())->method('t')
			->with('SFTP server with a pinned host key')
			->willReturn('SFTP-server met vastgepinde hostsleutel');

		$adapter = new SftpAdapter(
			credentialBroker: $this->createMock(CredentialBrokerService::class),
			appConfig: $this->createMock(IAppConfig::class),
			logger: new NullLogger(),
			l10n: $l10n,
			client: $this->createMock(RemoteFileClient::class),
			sessionFactory: $this->createMock(RemoteFileSessionFactory::class),
		);

		$this->assertSame('SFTP-server met vastgepinde hostsleutel', $adapter->getLabel());
	}
}
