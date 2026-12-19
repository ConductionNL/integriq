<?php

/**
 * Tests for building the e-Boekhouden source from a brokered credential.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting;

use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourceException;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenSourceFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * REQ-ACS-004: the token comes from the broker, inject-only, and only reaches the session body.
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-credentials-stay-in-the-credential-store-req-acs-004
 */
class EBoekhoudenSourceFactoryTest extends TestCase {

	/**
	 * A container whose broker answers the given secret.
	 *
	 * @param mixed $secret What resolveInjectable answers.
	 *
	 * @return ContainerInterface
	 */
	private function container(mixed $secret): ContainerInterface {
		$broker = new class($secret) {
			/**
			 * Constructor.
			 *
			 * @param mixed $secret The answer.
			 */
			public function __construct(private mixed $secret) {
			}

			/**
			 * The stored secret.
			 *
			 * @param string $id  Credential id.
			 * @param string $app App id.
			 *
			 * @return mixed
			 */
			public function resolveInjectable(string $id, string $app): mixed {
				return $this->secret;
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		return $container;
	}//end container()

	/**
	 * The brokered token is used for the session login and nowhere else.
	 *
	 * @return void
	 */
	public function testTheBrokeredTokenOpensTheSession(): void {
		$transport = new FixtureTransport();
		$source    = (new EBoekhoudenSourceFactory($this->container('api-token-fixture'), $transport))->create('cred-1', 'adm1');

		$source->ledgerAccounts();

		self::assertSame('api-token-fixture', $transport->calls[0]['json']['accessToken']);
		foreach ($transport->dataCalls() as $call) {
			self::assertStringNotContainsString('api-token-fixture', (string) json_encode($call));
		}
	}//end testTheBrokeredTokenOpensTheSession()

	/**
	 * A missing credential id, or a host-locked credential, fails closed.
	 *
	 * @return void
	 */
	public function testMissingOrHostLockedCredentialFails(): void {
		$factory = new EBoekhoudenSourceFactory($this->container((object) []), new FixtureTransport());

		foreach (['', 'cred-1'] as $credentialId) {
			try {
				$factory->create($credentialId, 'adm1');
				self::fail('An unusable credential was accepted.');
			} catch (AccountingSourceException $e) {
				self::assertSame('login-failed', $e->reason);
			}
		}
	}//end testMissingOrHostLockedCredentialFails()
}//end class
