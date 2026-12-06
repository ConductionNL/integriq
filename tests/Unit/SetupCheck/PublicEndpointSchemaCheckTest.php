<?php
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\SetupCheck;

use OCA\Integriq\SetupCheck\PublicEndpointSchemaCheck;
use OCP\IL10N;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The setup check names every public endpoint whose target schema reads under OpenRegister's default.
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
 */
final class PublicEndpointSchemaCheckTest extends TestCase {

	/**
	 * Schema id => authorization; register id => authorization.
	 */
	private const SCHEMAS = [
		'1' => [],
		'2' => ['read' => ['public']],
		'3' => ['create' => ['admin']],
		'4' => [],
	];

	private const REGISTERS = [
		'10' => [],
		'20' => ['read' => ['authenticated', 'public']],
	];

	/**
	 * @param array<int, array<string, mixed>>|null $endpoints The endpoint objects; null when OpenRegister cannot be asked.
	 */
	private function check(?array $endpoints): PublicEndpointSchemaCheck {
		$container = $this->createMock(ContainerInterface::class);
		if ($endpoints === null) {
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
			}, $endpoints);
			$objects = new class($rows) {
				public array $flags = [];

				public function __construct(private array $rows) {
				}

				public function findAll(array $config, bool $_rbac = true, bool $_multitenancy = true): array {
					$this->flags = ['_rbac' => $_rbac, '_multitenancy' => $_multitenancy];
					return ['results' => $this->rows];
				}
			};
			$mapper = static fn (array $authorizations): object => new class($authorizations) {
				public function __construct(private array $authorizations) {
				}

				public function find(string|int $id, ?array $_extend = [], bool $_rbac = true, bool $_multitenancy = true): object {
					if (array_key_exists((string)$id, $this->authorizations) === false) {
						throw new RuntimeException('not found');
					}

					return new class($this->authorizations[(string)$id]) {
						public function __construct(private array $authorization) {
						}

						public function getAuthorization(): array {
							return $this->authorization;
						}
					};
				}
			};
			$services = [
				PublicEndpointSchemaCheck::OBJECT_SERVICE => $objects,
				PublicEndpointSchemaCheck::SCHEMA_MAPPER => $mapper(self::SCHEMAS),
				PublicEndpointSchemaCheck::REGISTER_MAPPER => $mapper(self::REGISTERS),
			];
			$container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);
		}

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new PublicEndpointSchemaCheck(container: $container, l10n: $l10n);
	}//end check()

	public function testAPublicEndpointOnASchemaWithAPublicReadRulePasses(): void {
		$result = $this->check([['name' => 'Raadsinformatie', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/2']])->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertSame('Every public Integriq endpoint serves a schema with its own read rule.', $result->getDescription());
	}//end testAPublicEndpointOnASchemaWithAPublicReadRulePasses()

	public function testTheRegistersReadRuleCountsWhenTheSchemaHasNone(): void {
		$this->assertSame(
			SetupResult::SUCCESS,
			$this->check([['name' => 'ORI', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '20/1']])->run()->getSeverity()
		);
	}//end testTheRegistersReadRuleCountsWhenTheSchemaHasNone()

	public function testEachPublicEndpointThatReadsUnderTheDefaultIsNamed(): void {
		$result = $this->check([
			['name' => 'Open', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/1'],
			['name' => 'Alleen aanmaken', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/3'],
			['endpoint' => 'api/zonder-naam', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/4'],
			['name' => 'Besloten', 'isPublic' => false, 'targetType' => 'register/schema', 'targetId' => '10/1'],
			['name' => 'Bron', 'isPublic' => true, 'targetType' => 'source', 'targetId' => 'x'],
			['name' => 'Weg', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/99'],
		])->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame(
			'These public endpoints serve a schema without a read rule of its own: Open, Alleen aanmaken, api/zonder-naam. Give the schema or its register a read rule for the group public, or callers without a credential read nothing once OpenRegister requires a signed-in caller.',
			$result->getDescription()
		);
	}//end testEachPublicEndpointThatReadsUnderTheDefaultIsNamed()

	public function testEndpointsThatCannotBeReadWarn(): void {
		$result = $this->check(null)->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame('The Integriq endpoints could not be read.', $result->getDescription());
	}//end testEndpointsThatCannotBeReadWarn()
}//end class
