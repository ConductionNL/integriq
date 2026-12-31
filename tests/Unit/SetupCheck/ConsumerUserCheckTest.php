<?php
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-consumer-without-a-usable-user-is-named-to-the-administrator-req-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\SetupCheck;

use OCA\Integriq\SetupCheck\ConsumerUserCheck;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The setup check names every integriq consumer without an enabled user.
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-consumer-without-a-usable-user-is-named-to-the-administrator-req-009
 */
final class ConsumerUserCheckTest extends TestCase {

	/**
	 * @param array<int, array<string, mixed>>|null $consumers The consumer objects; null when OpenRegister cannot be asked.
	 */
	private function check(?array $consumers, array $rawRows = []): ConsumerUserCheck {
		$container = $this->createMock(ContainerInterface::class);
		if ($consumers === null) {
			$container->method('get')->willThrowException(new RuntimeException('no OpenRegister'));
		} else {
			$rows = array_map(static fn (array $data): object => new class($data) {
				public function __construct(private array $data) {
				}

				public function getObject(): array {
					return $this->data;
				}

				public function getUuid(): string {
					return 'uuid-' . ($this->data['n'] ?? '0');
				}
			}, $consumers);
			$rows = array_merge($rawRows, $rows);
			$service = new class($rows) {
				public array $config = [];

				public function __construct(private array $rows) {
				}

				public function findAll(array $config, bool $_rbac = true, bool $_multitenancy = true): array {
					$this->config = $config + ['_rbac' => $_rbac, '_multitenancy' => $_multitenancy];
					return ['results' => $this->rows];
				}
			};
			$container->method('get')->with(ConsumerUserCheck::OBJECT_SERVICE)->willReturn($service);
		}

		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $id): ?IUser {
			if ($id === 'ghost') {
				return null;
			}

			$user = $this->createMock(IUser::class);
			$user->method('isEnabled')->willReturn($id !== 'gone');
			return $user;
		});

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new ConsumerUserCheck(container: $container, userManager: $users, l10n: $l10n);
	}//end check()

	/**
	 * A consumer acting as an enabled user passes the check.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#scenario-every-consumer-has-an-enabled-user
	 */
	public function testEveryConsumerWithAnEnabledUserPasses(): void {
		$result = $this->check([['name' => 'Zaaksysteem', 'userId' => 'zs-bot']])->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertSame('Every Integriq API consumer acts as a Nextcloud user.', $result->getDescription());
	}//end testEveryConsumerWithAnEnabledUserPasses()

	public function testTheCheckSitsInTheSecurityCategory(): void {
		$this->assertSame('security', $this->check([])->getCategory());
	}//end testTheCheckSitsInTheSecurityCategory()

	public function testNoConsumersPasses(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->check([])->run()->getSeverity());
	}//end testNoConsumersPasses()

	/**
	 * Each consumer without a usable user is named in the warning.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#scenario-a-consumer-without-a-usable-user-is-named
	 */
	public function testEachConsumerWithoutAUsableUserIsNamed(): void {
		$result = $this->check([
			['name' => 'Zaaksysteem', 'userId' => 'zs-bot'],
			['name' => 'Zonder'],
			['name' => 'Leeg', 'userId' => ''],
			['name' => 'Onbekend', 'userId' => 'ghost'],
			['name' => 'Uit', 'userId' => 'gone'],
			['n' => 6],
		])->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame(
			'These API consumers have no usable Nextcloud user: Zonder, Leeg, Onbekend, Uit, uuid-6. Link an enabled user to each, or their calls read nothing once OpenRegister requires a signed-in caller.',
			$result->getDescription()
		);
	}//end testEachConsumerWithoutAUsableUserIsNamed()

	/**
	 * Consumers that cannot be read give a warning, not a pass.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#scenario-openregister-cannot-be-asked-for-the-consumers
	 */
	public function testConsumersThatCannotBeReadWarn(): void {
		$result = $this->check(null)->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame('The Integriq API consumers could not be read.', $result->getDescription());
	}//end testConsumersThatCannotBeReadWarn()

	public function testTheCheckIsNamed(): void {
		$this->assertSame('Integriq: API consumers', $this->check([])->getName());
	}//end testTheCheckIsNamed()

	public function testRowsThatAreNotConsumerObjectsAreSkipped(): void {
		$result = $this->check([['name' => 'Zaaksysteem', 'userId' => 'zs-bot']], ['not a consumer', new \stdClass()])->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}//end testRowsThatAreNotConsumerObjectsAreSkipped()
}//end class
