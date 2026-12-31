<?php

/**
 * Completing a minted app credential goes through the broker's atomic field
 * update, never a read and a rewrite of the whole document.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\AppRegistration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AppRegistration;

use OCA\Integriq\Service\AppRegistration\AppCredentialOwner;
use OCA\Integriq\Service\AppRegistration\AppRegistrationCredentials;
use OCA\Integriq\Service\BrokeredCallService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Tests for AppRegistrationCredentials::addField().
 */
final class AppRegistrationCredentialsTest extends TestCase {
	/**
	 * Build the service over a container that answers the given broker.
	 *
	 * @param object $broker The broker the container returns.
	 *
	 * @return AppRegistrationCredentials
	 */
	private static function credentialsOver(object $broker): AppRegistrationCredentials {
		$container = new class($broker) implements ContainerInterface {
			/**
			 * @param object $broker The broker.
			 */
			public function __construct(private readonly object $broker) {
			}

			/**
			 * @param string $id The service id.
			 *
			 * @return object
			 */
			public function get(string $id): object {
				TestCase::assertSame(BrokeredCallService::BROKER_CLASS, $id);
				return $this->broker;
			}

			/**
			 * @param string $id The service id.
			 *
			 * @return bool
			 */
			public function has(string $id): bool {
				return true;
			}
		};

		return new AppRegistrationCredentials(container: $container);
	}//end credentialsOver()

	/**
	 * The field is set through one atomic update, for the owner, as integriq; nothing is read or rewritten.
	 *
	 * @return void
	 */
	public function testAFieldIsSetThroughTheAtomicUpdate(): void {
		$broker = new class {
			/** @var list<array{object, object}> */
			public array $updates = [];

			/** @var int */
			public int $rewrites = 0;

			/**
			 * @param object $request The inject request.
			 * @param object $changes The field changes.
			 *
			 * @return string
			 */
			public function updateInjectableFields(object $request, object $changes): string {
				$this->updates[] = [$request, $changes];
				return 'v2';
			}

			/**
			 * @return string
			 */
			public function resolveInjectable(): string {
				$this->rewrites++;
				return '{}';
			}

			/**
			 * @return void
			 */
			public function rewriteInjectable(): void {
				$this->rewrites++;
			}
		};

		self::credentialsOver($broker)->addField(userId: 'alice', credentialId: 'cred-1', field: 'installationId', value: '42');

		self::assertSame(0, $broker->rewrites);
		self::assertCount(1, $broker->updates);
		[$request, $changes] = $broker->updates[0];
		self::assertSame('cred-1', $request->credentialId);
		self::assertSame('integriq', $request->appId);
		self::assertSame('alice', $request->actingUserId);
		self::assertSame(['installationId' => '42'], $changes->set);
		self::assertSame([], $changes->unset);
	}//end testAFieldIsSetThroughTheAtomicUpdate()

	/**
	 * A broker refusal surfaces as a RuntimeException naming the field, never the value.
	 *
	 * @return void
	 */
	public function testARefusedUpdateNamesTheFieldNotTheValue(): void {
		$broker = new class {
			/**
			 * @param object $request The inject request.
			 * @param object $changes The field changes.
			 *
			 * @return string
			 */
			public function updateInjectableFields(object $request, object $changes): string {
				throw new \RuntimeException('conflict');
			}
		};

		try {
			self::credentialsOver($broker)->addField(userId: 'alice', credentialId: 'cred-1', field: 'webhookSecret', value: 'sekrit-value');
			self::fail('A refused update must throw.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('webhookSecret', $exception->getMessage());
			self::assertStringNotContainsString('sekrit-value', $exception->getMessage());
		}
	}//end testARefusedUpdateNamesTheFieldNotTheValue()

	/**
	 * A broker without the atomic update is refused with an update hint, not a whole-document rewrite.
	 *
	 * @return void
	 */
	public function testABrokerWithoutTheAtomicUpdateIsRefused(): void {
		$broker = new class {
			/** @var int */
			public int $rewrites = 0;

			/**
			 * @return void
			 */
			public function rewriteInjectable(): void {
				$this->rewrites++;
			}
		};

		try {
			self::credentialsOver($broker)->addField(userId: 'alice', credentialId: 'cred-1', field: 'installationId', value: '42');
			self::fail('A broker without updateInjectableFields must be refused.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('Update OpenRegister', $exception->getMessage());
		}

		self::assertSame(0, $broker->rewrites);
	}//end testABrokerWithoutTheAtomicUpdateIsRefused()

	public function testForgetRemovesTheCredentialAtItsScope(): void {
		$broker = new class {
			/** @var list<array{0: string, 1: string}> */
			public array $forgotten = [];

			public function forget(string $id, string $scope): void {
				$this->forgotten[] = [$id, $scope];
			}
		};

		self::credentialsOver(broker: $broker)->forget(credentialId: 'cred-1');
		self::credentialsOver(broker: $broker)->forget(credentialId: 'cred-0', scope: 'personal');

		self::assertSame(expected: [['cred-1', 'organisation'], ['cred-0', 'personal']], actual: $broker->forgotten);
	}//end testForgetRemovesTheCredentialAtItsScope()

	/**
	 * The credential is minted at organisation scope for the registration's organisation,
	 * owned by the administrator and allowed for integriq only.
	 *
	 * @return void
	 */
	public function testTheCredentialIsMintedForTheOrganisation(): void {
		if (class_exists('OCA\OpenRegister\Service\Credential\CredentialMintOptions') === false) {
			self::markTestSkipped('OpenRegister\'s mint value objects are not loadable here.');
		}

		$broker = new class {
			/** @var list<object> */
			public array $mints = [];

			public function mintCredential(object $mint, object $options): object {
				$this->mints = [$mint, $options];
				$credential  = new \OCA\OpenRegister\Db\ObjectEntity();
				$credential->setUuid('cred-9');
				return $credential;
			}
		};

		$owner = new AppCredentialOwner(userId: 'admin', organisation: 'org-1');
		$id    = self::credentialsOver(broker: $broker)->mint(owner: $owner, name: 'github-app', provider: 'generic-private-key', fields: ['appId' => '1']);

		[$mint, $options] = $broker->mints;
		self::assertSame('cred-9', $id);
		self::assertSame(['github-app', 'generic-private-key', 'admin'], [$mint->name, $mint->provider, $mint->owner]);
		self::assertSame(['organisation', 'org-1', ['integriq']], [$options->scope, $options->organisation, $options->allowedApps]);
	}//end testTheCredentialIsMintedForTheOrganisation()

	public function testForgetReportsABrokerThatCannotOrWillNot(): void {
		$refusing = new class {
			public function forget(string $id, string $scope): void {
				throw new \LogicException('no');
			}
		};

		try {
			self::credentialsOver(broker: new \stdClass())->forget(credentialId: 'cred-1');
			self::fail('A broker without forget() must be refused.');
		} catch (\RuntimeException $exception) {
			self::assertSame(expected: 'The installed OpenRegister credential broker cannot remove a credential.', actual: $exception->getMessage());
		}

		$this->expectExceptionMessage('The credential broker refused to remove the app credential (LogicException).');
		self::credentialsOver(broker: $refusing)->forget(credentialId: 'cred-1');
	}//end testForgetReportsABrokerThatCannotOrWillNot()
}//end class
