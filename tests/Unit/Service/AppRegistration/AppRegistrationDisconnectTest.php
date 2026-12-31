<?php

/**
 * Disconnecting a source forgets its app credential and clears its registration state.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AppRegistration;

use OCA\Integriq\Service\AppRegistration\AppRegistrationCredentials;
use OCA\Integriq\Service\AppRegistration\AppRegistrationDisconnect;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(\OCA\Integriq\Service\AppRegistration\AppRegistrationDisconnect::class)]
final class AppRegistrationDisconnectTest extends TestCase {

	/**
	 * A source with the given configuration.
	 *
	 * @param array<string, mixed> $configuration The configuration.
	 *
	 * @return ObjectEntity
	 */
	private static function source(array $configuration): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('src-1');
		$source->setObject(['name' => 'GitHub', 'configuration' => $configuration]);

		return $source;
	}//end source()

	/**
	 * Disconnect over a credentials double, answering the saved changes and the result.
	 *
	 * @param ObjectEntity                $source      The source.
	 * @param AppRegistrationCredentials  $credentials The credentials double.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function disconnect(ObjectEntity $source, AppRegistrationCredentials $credentials): array {
		$saved = [];
		$store = $this->createMock(ConnectionStoreInterface::class);
		$store->expects(self::once())->method('updateSource')->willReturnCallback(
			static function (string $uuid, array $changes) use (&$saved): void {
				$saved = [$uuid, $changes];
			}
		);

		$result = (new AppRegistrationDisconnect(credentials: $credentials, store: $store))->disconnect(source: $source);

		return [$saved, $result];
	}//end disconnect()

	public function testTheCredentialIsForgottenAndTheReferenceAndStateCleared(): void {
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->expects(self::once())->method('forget')->with('cred-1', 'organisation');
		$source = self::source([
			'registration'   => ['manifestTemplate' => ['name' => 'x'], 'state' => ['credentialId' => 'cred-1', 'scope' => 'organisation', 'slug' => 'app']],
			'authentication' => ['type' => 'app', 'credential' => ['credentialRef' => ['credentialId' => 'cred-1']]],
		]);

		[$saved, $result] = $this->disconnect(source: $source, credentials: $credentials);

		self::assertSame(
			expected: ['src-1', ['configuration' => ['registration' => ['manifestTemplate' => ['name' => 'x']], 'authentication' => ['type' => 'app']]]],
			actual: $saved
		);
		self::assertSame(expected: ['disconnected' => true, 'credentialRemoved' => true, 'brokerMessage' => ''], actual: $result);
	}//end testTheCredentialIsForgottenAndTheReferenceAndStateCleared()

	public function testAReferenceToAnotherCredentialIsKeptAtTheConfiguredPath(): void {
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$source = self::source([
			'registration' => ['credential' => ['writeTo' => 'auth.app'], 'state' => ['credentialId' => 'cred-1']],
			'auth'         => ['app' => ['credentialRef' => ['credentialId' => 'cred-2']]],
		]);

		[$saved] = $this->disconnect(source: $source, credentials: $credentials);

		self::assertSame(expected: ['registration' => ['credential' => ['writeTo' => 'auth.app']]], actual: $saved[1]['configuration']);
	}//end testAReferenceToAnotherCredentialIsKeptAtTheConfiguredPath()

	public function testABrokerRefusalIsReportedAndTheSourceStillDisconnects(): void {
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->method('forget')->willThrowException(new RuntimeException('The credential broker refused to remove the app credential (X).'));
		$source = self::source(['registration' => ['state' => ['credentialId' => 'cred-1']]]);

		[$saved, $result] = $this->disconnect(source: $source, credentials: $credentials);

		self::assertSame(expected: ['registration' => []], actual: $saved[1]['configuration']);
		self::assertSame(
			expected: ['disconnected' => true, 'credentialRemoved' => false, 'brokerMessage' => 'The credential broker refused to remove the app credential (X).'],
			actual: $result
		);
	}//end testABrokerRefusalIsReportedAndTheSourceStillDisconnects()

	public function testAStateWithoutAScopeForgetsAPersonalCredential(): void {
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->expects(self::once())->method('forget')->with('cred-1', 'personal');

		[, $result] = $this->disconnect(source: self::source(['registration' => ['state' => ['credentialId' => 'cred-1']]]), credentials: $credentials);

		self::assertTrue(condition: $result['credentialRemoved']);
	}//end testAStateWithoutAScopeForgetsAPersonalCredential()

	public function testWithoutAStoredCredentialNothingIsForgotten(): void {
		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->expects(self::never())->method('forget');

		[, $result] = $this->disconnect(source: self::source([]), credentials: $credentials);

		self::assertTrue(condition: $result['credentialRemoved']);
	}//end testWithoutAStoredCredentialNothingIsForgotten()
}//end class
