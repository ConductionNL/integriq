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
	 * Build the check over the given endpoints.
	 *
	 * @param array<int, array<string, mixed>>|null $endpoints The endpoint objects; null when OpenRegister cannot be asked.
	 *
	 * @param array<int, mixed>                     $rawRows   Rows handed to the check as they are, ahead of the endpoints.
	 *
	 * @return PublicEndpointSchemaCheck The check.
	 */
	private function check(?array $endpoints, array $rawRows = []): PublicEndpointSchemaCheck {
		$container = $this->createMock(ContainerInterface::class);
		if ($endpoints === null) {
			$container->method('get')->willThrowException(new RuntimeException('no OpenRegister'));
		} else {
			$rows = array_map(static fn (array $data): object => new class($data) {
				/**
				 * Hold one endpoint's data.
				 *
				 * @param array $data The endpoint data.
				 */
				public function __construct(private array $data) {
				}

				/**
				 * The endpoint data.
				 *
				 * @return array The data.
				 */
				public function getObject(): array {
					return $this->data;
				}

				/**
				 * The endpoint uuid.
				 *
				 * @return string The uuid.
				 */
				public function getUuid(): string {
					return 'uuid-' . ($this->data['n'] ?? '0');
				}
			}, $endpoints);
			$rows = array_merge($rawRows, $rows);
			$objects = new class($rows) {
				/**
				 * The scope flags of the last findAll call.
				 *
				 * @var array
				 */
				public array $flags = [];

				/**
				 * Hold the endpoint rows.
				 *
				 * @param array $rows The rows.
				 */
				public function __construct(private array $rows) {
				}

				/**
				 * List the endpoints and remember the scope flags.
				 *
				 * @param array $config        The query.
				 * @param bool  $_rbac         Whether RBAC applies.
				 * @param bool  $_multitenancy Whether multitenancy applies.
				 *
				 * @return array The result page.
				 */
				public function findAll(array $config, bool $_rbac = true, bool $_multitenancy = true): array {
					$this->flags = ['_rbac' => $_rbac, '_multitenancy' => $_multitenancy];
					return ['results' => $this->rows];
				}
			};
			$mapper = static fn (array $authorizations): object => new class($authorizations) {
				/**
				 * Hold the authorizations by id.
				 *
				 * @param array $authorizations The authorizations.
				 */
				public function __construct(private array $authorizations) {
				}

				/**
				 * Find a schema or register by id.
				 *
				 * @param string|int $id            The id.
				 * @param array|null $_extend       Unused.
				 * @param bool       $_rbac         Unused.
				 * @param bool       $_multitenancy Unused.
				 *
				 * @return object The schema or register.
				 */
				public function find(string|int $id, ?array $_extend = [], bool $_rbac = true, bool $_multitenancy = true): object {
					if (array_key_exists((string)$id, $this->authorizations) === false) {
						throw new RuntimeException('not found');
					}

					return new class($this->authorizations[(string)$id]) {
						/**
						 * Hold one authorization.
						 *
						 * @param array $authorization The authorization.
						 */
						public function __construct(private array $authorization) {
						}

						/**
						 * The authorization.
						 *
						 * @return array The authorization.
						 */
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

	/**
	 * A public endpoint on a schema with a public read rule passes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#scenario-every-public-endpoint-serves-a-schema-with-a-read-rule
	 */
	public function testAPublicEndpointOnASchemaWithAPublicReadRulePasses(): void {
		$result = $this->check(
			endpoints: [['name' => 'Raadsinformatie', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/2']]
		)->run();

		$this->assertSame(expected: SetupResult::SUCCESS, actual: $result->getSeverity());
		$this->assertSame(expected: 'Every public Integriq endpoint serves a schema with its own read rule.', actual: $result->getDescription());
	}//end testAPublicEndpointOnASchemaWithAPublicReadRulePasses()

	/**
	 * The register's read rule counts when the schema has none.
	 *
	 * @return void
	 */
	public function testTheRegistersReadRuleCountsWhenTheSchemaHasNone(): void {
		$result = $this->check(endpoints: [['name' => 'ORI', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '20/1']])->run();

		$this->assertSame(expected: SetupResult::SUCCESS, actual: $result->getSeverity());
	}//end testTheRegistersReadRuleCountsWhenTheSchemaHasNone()

	/**
	 * Each public endpoint that reads under the default is named.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#scenario-a-public-endpoint-on-a-schema-without-a-read-rule-is-named
	 */
	public function testEachPublicEndpointThatReadsUnderTheDefaultIsNamed(): void {
		$result = $this->check(endpoints: [
			['name' => 'Open', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/1'],
			['name' => 'Alleen aanmaken', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/3'],
			['endpoint' => 'api/zonder-naam', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/4'],
			['name' => 'Besloten', 'isPublic' => false, 'targetType' => 'register/schema', 'targetId' => '10/1'],
			['name' => 'Bron', 'isPublic' => true, 'targetType' => 'source', 'targetId' => 'x'],
			['name' => 'Weg', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => '10/99'],
		])->run();

		$this->assertSame(expected: SetupResult::WARNING, actual: $result->getSeverity());
		$this->assertSame(
			expected: 'These public endpoints serve a schema without a read rule of its own: Open, Alleen aanmaken, api/zonder-naam. '
				.'Give the schema or its register a read rule for the group public, or callers without a credential read nothing '
				.'once OpenRegister requires a signed-in caller.',
			actual: $result->getDescription()
		);
	}//end testEachPublicEndpointThatReadsUnderTheDefaultIsNamed()

	/**
	 * Endpoints that cannot be read warn.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#scenario-openregister-cannot-be-asked-for-the-endpoints
	 */
	public function testEndpointsThatCannotBeReadWarn(): void {
		$result = $this->check(endpoints: null)->run();

		$this->assertSame(expected: SetupResult::WARNING, actual: $result->getSeverity());
		$this->assertSame(expected: 'The Integriq endpoints could not be read.', actual: $result->getDescription());
	}//end testEndpointsThatCannotBeReadWarn()

	/**
	 * The check carries its own name in the administration overview.
	 *
	 * @return void
	 */
	public function testTheCheckIsNamed(): void {
		$this->assertSame(expected: 'Integriq: public endpoints', actual: $this->check(endpoints: [])->getName());
	}//end testTheCheckIsNamed()

	/**
	 * A row that is not an endpoint object is skipped, and a public endpoint
	 * whose target is not "<register>/<schema>" counts as having a read rule.
	 *
	 * @return void
	 */
	public function testNonObjectRowsAndMalformedTargetsAreNotNamed(): void {
		$result = $this->check(
			endpoints: [['name' => 'Kapot', 'isPublic' => true, 'targetType' => 'register/schema', 'targetId' => 'no-slash']],
			rawRows: ['not an endpoint', new \stdClass()]
		)->run();

		$this->assertSame(expected: SetupResult::SUCCESS, actual: $result->getSeverity());
		$this->assertSame(expected: 'Every public Integriq endpoint serves a schema with its own read rule.', actual: $result->getDescription());
	}//end testNonObjectRowsAndMalformedTargetsAreNotNamed()
}//end class
