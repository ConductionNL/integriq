<?php

/**
 * ObjectRightsServiceTest
 *
 * The matrix's object rights land on the configuration schemas' OpenRegister
 * authorization blocks: a changed row as its groups with admin, an untouched
 * row as the register's own posture, and a refused schema named.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-25-platform-action-rights-coverage/specs/action-authorization/spec.md#requirement-object-rights-per-configuration-schema-are-set-on-the-screen-req-arc-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ObjectRightsService;
use OCA\Integriq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for ObjectRightsService.
 */
class ObjectRightsServiceTest extends TestCase {

	/**
	 * A stand-in for OpenRegister's schema mapper holding schemas by slug.
	 *
	 * @param array<string, array<string, mixed>|null> $blocks  Slug to the schema's authorization block.
	 * @param array<int, string>                       $refuse  Slugs whose update throws.
	 *
	 * @return object The mapper, with public `schemas`, `asked` and `updated`.
	 */
	private function mapper(array $blocks, array $refuse = []): object {
		return new class ($blocks, $refuse) {
			/** @var array<string, object> */
			public array $schemas = [];

			/** @var array<int, array{0: string, 1: string}> */
			public array $asked = [];

			/** @var array<int, string> */
			public array $updated = [];

			/**
			 * @param array<string, array<string, mixed>|null> $blocks Slug to block.
			 * @param array<int, string>                       $refuse Slugs whose update throws.
			 */
			public function __construct(array $blocks, private array $refuse) {
				foreach ($blocks as $slug => $block) {
					$this->schemas[$slug] = new class ($slug, $block) {
						/**
						 * @param string     $slug          The slug.
						 * @param array|null $authorization The block.
						 */
						public function __construct(public string $slug, public ?array $authorization) {
						}

						/** @return array|null */
						public function getAuthorization(): ?array {
							return $this->authorization;
						}

						/** @param array|null $authorization The block. */
						public function setAuthorization(?array $authorization): void {
							$this->authorization = $authorization;
						}
					};
				}
			}

			/**
			 * @param string $slug        The slug.
			 * @param string $application The application.
			 *
			 * @return object|null
			 */
			public function findByApplicationAndSlug(string $slug, string $application): ?object {
				$this->asked[] = [$slug, $application];
				return ($this->schemas[$slug] ?? null);
			}

			/**
			 * @param object $schema The schema.
			 *
			 * @return object
			 */
			public function update(object $schema): object {
				if (in_array($schema->slug, $this->refuse, true) === true) {
					throw new RuntimeException('refused');
				}

				$this->updated[] = $schema->slug;
				return $schema;
			}
		};
	}//end mapper()

	/**
	 * The service over a mapper, with a logger mock.
	 *
	 * @param object               $mapper The mapper.
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return ObjectRightsService
	 */
	private function service(object $mapper, ?LoggerInterface $logger = null): ObjectRightsService {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('OCA\\OpenRegister\\Db\\SchemaMapper')->willReturn($mapper);
		return new ObjectRightsService(container: $container, logger: ($logger ?? $this->createMock(LoggerInterface::class)));
	}//end service()

	public function testAGrantedGroupLandsOnTheSchemaWithAdmin(): void {
		$mapper = $this->mapper(['mapping' => null]);

		$refused = $this->service($mapper)->apply(['object.mapping.update' => ['integratie-beheer']]);

		$this->assertSame([], $refused);
		$this->assertSame(['update' => ['admin', 'integratie-beheer']], $mapper->schemas['mapping']->authorization);
		$this->assertSame([['mapping', 'integriq']], $mapper->asked, 'the schema is looked up as this app\'s own');
	}//end testAGrantedGroupLandsOnTheSchemaWithAdmin()

	public function testAnUntouchedOpenSchemaKeepsNoBlock(): void {
		$mapper = $this->mapper(['api_product' => null]);
		$matrix = [];
		foreach (ObjectRightsService::VERBS as $verb) {
			$matrix['object.api_product.' . $verb] = ['admin', 'authenticated'];
		}

		$this->assertSame([], $this->service($mapper)->apply($matrix));
		$this->assertSame([], $mapper->updated, 'the seeded posture is what OpenRegister already enforces');
		$this->assertNull($mapper->schemas['api_product']->authorization);
	}//end testAnUntouchedOpenSchemaKeepsNoBlock()

	public function testAnUntouchedLockedSchemaKeepsAdminOnly(): void {
		$locked = ['create' => ['admin'], 'read' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']];
		$mapper = $this->mapper(['source' => $locked]);
		$matrix = [];
		foreach (ObjectRightsService::VERBS as $verb) {
			$matrix['object.source.' . $verb] = ['admin'];
		}

		$this->assertSame([], $this->service($mapper)->apply($matrix));
		$this->assertSame([], $mapper->updated);
		$this->assertSame($locked, $mapper->schemas['source']->authorization);
	}//end testAnUntouchedLockedSchemaKeepsAdminOnly()

	public function testReturningARowToItsSeedRestoresTheRegistersPosture(): void {
		$mapper = $this->mapper(['api_product' => ['update' => ['admin', 'integratie-beheer'], 'read' => ['admin', 'x']]]);

		$this->service($mapper)->apply(['object.api_product.update' => ['authenticated', 'admin']]);

		// The block still holds `read`, and OpenRegister reads a verb missing from a
		// block as admin only, so the open verb is written out rather than dropped.
		$this->assertSame(
			expected: ['read' => ['admin', 'x'], 'update' => ['admin', 'authenticated']],
			actual: $mapper->schemas['api_product']->authorization,
			message: 'the verb is open to every signed-in user again, the verbs it does not govern stay'
		);
		$this->assertSame(expected: ['api_product'], actual: $mapper->updated);
	}//end testReturningARowToItsSeedRestoresTheRegistersPosture()

	/**
	 * Granting one verb to a team keeps the other open verbs open.
	 *
	 * Found live: granting `object.mapping.update` to a group wrote `{update: [admin, group]}`
	 * alone, and every non-admin lost read access to mappings (404), the team included.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-platform-action-rights-coverage/specs/action-authorization/spec.md#requirement-object-rights-per-configuration-schema-are-set-on-the-screen-req-arc-003
	 */
	public function testGrantingOneVerbKeepsTheOtherOpenVerbsOpen(): void {
		$mapper = $this->mapper(blocks: ['api_product' => null]);
		$matrix = [];
		foreach (ObjectRightsService::VERBS as $verb) {
			$matrix['object.api_product.' . $verb] = ['admin', 'authenticated'];
		}

		$matrix['object.api_product.update'] = ['admin', 'integratie-beheer'];

		$this->service(mapper: $mapper)->apply($matrix);

		$this->assertSame(
			expected: [
				'update' => ['admin', 'integratie-beheer'],
				'create' => ['admin', 'authenticated'],
				'read' => ['admin', 'authenticated'],
				'delete' => ['admin', 'authenticated'],
			],
			actual: $mapper->schemas['api_product']->authorization
		);
	}//end testGrantingOneVerbKeepsTheOtherOpenVerbsOpen()

	/**
	 * A schema whose every verb is back at its open seed has no block at all.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-platform-action-rights-coverage/specs/action-authorization/spec.md#requirement-object-rights-per-configuration-schema-are-set-on-the-screen-req-arc-003
	 */
	public function testAllVerbsBackAtTheirOpenSeedLeaveNoBlock(): void {
		$mapper = $this->mapper(blocks: ['api_product' => ['update' => ['admin', 'integratie-beheer']]]);
		$matrix = [];
		foreach (ObjectRightsService::VERBS as $verb) {
			$matrix['object.api_product.' . $verb] = ['admin', 'authenticated'];
		}

		$this->service(mapper: $mapper)->apply($matrix);

		$this->assertSame(expected: [], actual: $mapper->schemas['api_product']->authorization);
	}//end testAllVerbsBackAtTheirOpenSeedLeaveNoBlock()

	public function testNarrowingAnOpenSchemaWritesTheGroups(): void {
		$mapper = $this->mapper(['job' => null]);

		$this->service($mapper)->apply(['object.job.delete' => ['admin']]);

		$this->assertSame(['delete' => ['admin']], $mapper->schemas['job']->authorization);
	}//end testNarrowingAnOpenSchemaWritesTheGroups()

	public function testKeysTheMatrixDoesNotGovernAreKept(): void {
		$mapper = $this->mapper(['rule' => ['read' => ['admin'], 'inheritFromPublic' => false, 'approve' => ['boss']]]);

		$this->service($mapper)->apply(['object.rule.read' => ['admin', 'ops', 'ops', '']]);

		$this->assertSame(['read' => ['admin', 'ops'], 'inheritFromPublic' => false, 'approve' => ['boss']], $mapper->schemas['rule']->authorization);
	}//end testKeysTheMatrixDoesNotGovernAreKept()

	public function testARefusedOrMissingSchemaIsNamedAndTheOthersApplied(): void {
		$mapper = $this->mapper(['mapping' => null, 'endpoint' => null], refuse: ['mapping']);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(2))->method('warning');

		$refused = $this->service($mapper, $logger)->apply(
			[
				'object.mapping.update' => ['ops'],
				'object.endpoint.update' => ['ops'],
				'object.api_product.update' => ['ops'],
			]
		);

		$this->assertSame(['mapping', 'api_product'], $refused);
		$this->assertSame(['endpoint'], $mapper->updated);
	}//end testARefusedOrMissingSchemaIsNamedAndTheOthersApplied()

	public function testRowsThatAreNotObjectRightsAreIgnored(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$service = new ObjectRightsService(container: $container, logger: $this->createMock(LoggerInterface::class));

		$this->assertSame([], $service->apply(['job.run' => ['ops'], 'object.unknown.update' => ['ops'], 'object.mapping.approve' => ['ops']]));
	}//end testRowsThatAreNotObjectRightsAreIgnored()

	public function testWithoutOpenRegisterEverySchemaWithRowsIsNamed(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no openregister'));
		$service = new ObjectRightsService(container: $container, logger: $this->createMock(LoggerInterface::class));

		$this->assertSame(['source', 'mapping'], $service->apply(['object.mapping.read' => ['x'], 'object.source.read' => ['x']]));
	}//end testWithoutOpenRegisterEverySchemaWithRowsIsNamed()

	/**
	 * Every seeded object right equals what the merged register declares.
	 *
	 * The register is the base descriptor with every register.d fragment merged
	 * in sorted order, so a lockdown fragment (99-source-lockdown,
	 * 99-engine-config-lockdown) moves the expected seed with it. A schema with
	 * no block is open to every signed-in user.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
	 * @spec openspec/specs/action-authorization/spec.md#scenario-applying-the-seed-changes-nothing
	 */
	public function testTheSeedHoldsTheRegistersPostureForEveryObjectRight(): void {
		$root     = dirname(__DIR__, 3);
		$seed     = json_decode((string) file_get_contents($root . '/lib/actions.seed.json'), true, 512, JSON_THROW_ON_ERROR);
		$register = json_decode((string) file_get_contents($root . '/lib/Settings/integriq_register.json'), true, 512, JSON_THROW_ON_ERROR);
		$merge    = new \ReflectionMethod(\OCA\Integriq\Repair\InitializeRegister::class, 'deepMergeConfig');
		$fragments = glob($root . '/lib/Settings/register.d/*.json');
		sort($fragments);
		foreach ($fragments as $fragment) {
			$register = $merge->invoke(null, $register, json_decode((string) file_get_contents($fragment), true, 512, JSON_THROW_ON_ERROR));
		}

		foreach (ObjectRightsService::SCHEMAS as $slug) {
			$block = (array) ($register['components']['schemas'][$slug]['authorization'] ?? []);
			foreach (ObjectRightsService::VERBS as $verb) {
				$groups = ($block[$verb] ?? []);
				if ($block === []) {
					$groups = ['authenticated'];
				}

				$expected = array_values(array_unique(array_merge(['admin'], $groups)));
				$this->assertSame($expected, ($seed['actions']['object.' . $slug . '.' . $verb] ?? null), 'object.' . $slug . '.' . $verb);
				$this->assertSame('Configuration objects', $seed['areas']['object.' . $slug . '.' . $verb]);
			}
		}
	}//end testTheSeedHoldsTheRegistersPostureForEveryObjectRight()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * The seeded defaults, read through the private reader.
	 *
	 * @return array<string, array<int, string>>
	 */
	private function seedDefaults(): array {
		return (new \ReflectionMethod(ObjectRightsService::class, 'seedDefaults'))
			->invoke($this->service(mapper: new \stdClass()));
	}//end seedDefaults()

	/**
	 * The seed file's contents as the reader sees them.
	 *
	 * @param string|false $contents What file_get_contents() returns for the seed.
	 *
	 * @return void
	 */
	private function seedReads(string|false $contents): void {
		FunctionShadow::override(
			'file_get_contents',
			static fn (array $args, callable $real): string|false => str_ends_with((string)$args[0], '/actions.seed.json') ? $contents : $real(...$args)
		);
	}//end seedReads()

	/**
	 * The shipped seed gives object.* defaults only.
	 *
	 * @return void
	 */
	public function testTheShippedSeedGivesObjectDefaults(): void {
		$defaults = $this->seedDefaults();

		$this->assertNotSame([], $defaults);
		foreach (array_keys($defaults) as $action) {
			$this->assertStringStartsWith('object.', $action);
		}
	}//end testTheShippedSeedGivesObjectDefaults()

	/**
	 * Without a seed file there are no defaults.
	 *
	 * @return void
	 */
	public function testAMissingSeedGivesNoDefaults(): void {
		FunctionShadow::override(
			'is_file',
			static fn (array $args, callable $real): bool => str_ends_with((string)$args[0], '/actions.seed.json') ? false : $real(...$args)
		);

		$this->assertSame([], $this->seedDefaults());
	}//end testAMissingSeedGivesNoDefaults()

	/**
	 * An unreadable, malformed, scalar or action-less seed gives no defaults; only object.* lists survive.
	 *
	 * @return void
	 */
	public function testAnUnusableSeedGivesNoDefaults(): void {
		foreach ([false, '{not json', '"a string"', '{"actions":"none"}'] as $contents) {
			$this->seedReads(contents: $contents);
			$this->assertSame([], $this->seedDefaults(), var_export($contents, true));
		}

		$this->seedReads(contents: '{"actions":{"object.read":["staff"],"schema.read":["x"],"object.update":"x","0":["y"]}}');
		$this->assertSame(['object.read' => ['staff']], $this->seedDefaults());
	}//end testAnUnusableSeedGivesNoDefaults()
}//end class
