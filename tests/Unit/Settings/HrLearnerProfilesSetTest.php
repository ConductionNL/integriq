<?php

/**
 * The HR feeds onto learniq's learner profiles, run through the real MappingService and lookup.
 *
 * Each mapping runs over a recorded feed (humaniq's people feed, an AFAS
 * GetConnector page) with the real MappingLookup over a stand-in learniq
 * register, and every mapped profile is validated against the LearnerProfile
 * fields copied from learniq. The synchronizations are checked for what makes
 * them safe to enable: incremental on a cursor the records carry, a record
 * without a Nextcloud user skipped, and a source that ships disabled with its
 * secret held by the credential broker.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-connectors-hr-learner-profiles/specs/hr-learner-profile-feed/spec.md#requirement-the-hr-system-writes-a-persons-department-job-title-and-manager-onto-their-learniq-profile-req-hlp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use Adbar\Dot;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use Exception;
use JWadhams\JsonLogic;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\LookupAllowlist;
use OCA\Integriq\Service\MappingLookup;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SourceMappingServiceInterface;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Twig\Loader\ArrayLoader;

/**
 * Covers lib/Settings/register.d/hr-learner-profiles.json.
 */
final class HrLearnerProfilesSetTest extends TestCase {

	/**
	 * The learniq profile that already exists for j.devries.
	 */
	private const PROFILE = [
		'id'         => 'a3e1c7b2-4d5f-4a6b-8c9d-0e1f2a3b4c5d',
		'ncUserId'   => 'j.devries',
		'tenant_id'  => '7f3c2a1b-9e8d-4c7b-a6f5-e4d3c2b1a098',
		'roles'      => ['learner', 'instructor'],
		'department' => 'Werkplaats',
		'lifecycle'  => 'active',
	];

	/**
	 * learniq's default tenant (CallerTenantResolverInterface::DEFAULT_TENANT).
	 */
	private const DEFAULT_TENANT = '00000000-0000-4000-8000-000000000000';

	/**
	 * The fragment's objects, by schema and slug.
	 *
	 * @param string $file The register.d fragment to read.
	 *
	 * @return array<string, array<string, array<string, mixed>>> The objects.
	 */
	private function seeds(string $file = 'hr-learner-profiles.json'): array {
		$path = dirname(__DIR__, 3) . '/lib/Settings/register.d/' . $file;
		$fragment = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		$seeds = [];
		foreach ($fragment['components']['objects'] as $object) {
			$self = $object['@self'];
			unset($object['@self']);
			$seeds[$self['schema']][$self['slug']] = $object;
		}

		return $seeds;
	}//end seeds()

	/**
	 * A recorded fixture under tests/fixtures/hr-learner-profile.
	 *
	 * @param string $file The fixture file.
	 *
	 * @return array<mixed> The decoded fixture.
	 */
	private function fixture(string $file): array {
		return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/hr-learner-profile/' . $file), true, 512, JSON_THROW_ON_ERROR);
	}//end fixture()

	/**
	 * The records of a feed, as the synchronization reads them.
	 *
	 * @param string $sync The synchronization slug.
	 * @param string $file The recorded feed.
	 *
	 * @return array<int, array<string, mixed>> The records.
	 */
	private function records(string $sync, string $file): array {
		$position = $this->seeds()['synchronization'][$sync]['sourceConfig']['resultsPosition'];
		$feed = $this->fixture(file: $file);
		if ($position === '_root') {
			return $feed;
		}

		return (new Dot($feed))->get($position);
	}//end records()

	/**
	 * The real lookup over a stand-in learniq register holding one profile.
	 *
	 * @param bool $allowed Whether learniq/learner-profile is on the allowlist.
	 *
	 * @return MappingLookup
	 */
	private function lookup(bool $allowed): MappingLookup {
		$entries = [];
		if ($allowed === true) {
			$entries = ['learniq/learner-profile' => ['addedBy' => 'admin', 'addedAt' => '2026-11-29T00:00:00+00:00']];
		}

		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn((string)json_encode($entries));
		$allowlist = new LookupAllowlist(appConfig: $appConfig, logger: $this->createMock(originalClassName: LoggerInterface::class));

		$or = $this->createMock(originalClassName: ORObjectService::class);
		$or->method('findAll')->willReturnCallback(
			static function (array $config = []): array {
				$filters = $config['filters'];
				$schema = $filters['schema'];
				unset($filters['register'], $filters['schema']);
				$results = [];
				$rows = [];
				if ($schema === 'learner-profile') {
					$rows = [self::PROFILE];
				}

				foreach ($rows as $row) {
					if (array_intersect_assoc($filters, array_filter($row, 'is_scalar')) === $filters) {
						$entity = new ObjectEntity();
						$entity->setObject($row);
						$results[] = $entity;
					}
				}

				return ['results' => array_slice($results, 0, $config['limit'])];
			}
		);
		$objects = $this->createMock(originalClassName: SourceMappingServiceInterface::class);
		$objects->method('getOpenRegisters')->willReturn($or);

		return new MappingLookup(allowlist: $allowlist, objectService: $objects, logger: $this->createMock(originalClassName: LoggerInterface::class));
	}//end lookup()

	/**
	 * Map one record with the real MappingService and lookup.
	 *
	 * @param string               $slug    The mapping slug.
	 * @param array<string, mixed> $input   The record.
	 * @param bool                 $allowed Whether the lookup allowlist holds learniq/learner-profile.
	 *
	 * @return array<string, mixed> The mapped profile.
	 */
	private function map(string $slug, array $input, bool $allowed = true): array {
		$service = OpenRegisterMappingEngine::mappingService(
			test: $this,
			callService: $this->createMock(originalClassName: CallService::class),
			fileService: $this->createMock(originalClassName: FileService::class),
			objectService: $this->createMock(originalClassName: ObjectService::class),
			orObjectService: $this->createMock(originalClassName: ORObjectService::class),
			synchronizationContractService: $this->createMock(originalClassName: SynchronizationContractService::class),
			lookup: $this->lookup(allowed: $allowed),
		);

		return $service->executeMapping(mapping: $this->seeds()['mapping'][$slug], input: $input);
	}//end map()

	/**
	 * A humaniq employee with a profile updates that profile: same id and tenant, HR fields from the feed, roles kept.
	 *
	 * @spec openspec/specs/hr-learner-profile-feed/spec.md#scenario-a-humaniq-employee-changes-department
	 * @spec openspec/specs/hr-learner-profile-feed/spec.md#scenario-a-teachers-roles-survive-the-feed
	 *
	 * @return void
	 */
	public function testAHumaniqEmployeeUpdatesTheProfileHeAlreadyHas(): void {
		$person = $this->records(sync: 'hr-humaniq-to-learniq-profiles', file: 'humaniq-people.json')[0];
		$mapped = $this->map(slug: 'humaniq-person-to-learniq-profile', input: $person);

		$this->assertNotEmpty(actual: $mapped['hrSyncedAt']);
		unset($mapped['hrSyncedAt']);
		$this->assertSame(
			expected: [
				'id'         => self::PROFILE['id'],
				'ncUserId'   => 'j.devries',
				'tenant_id'  => self::PROFILE['tenant_id'],
				'roles'      => ['learner', 'instructor'],
				'lifecycle'  => 'active',
				'department' => 'Operations/Infra',
				'jobTitle'   => 'Monteur',
				'managerId'  => 'm.bakker',
				'hrSource'   => 'humaniq',
			],
			actual: $mapped
		);
	}//end testAHumaniqEmployeeUpdatesTheProfileHeAlreadyHas()

	/**
	 * A person with no profile gets a new one: no id, learniq's default tenant, role learner; empty HR fields are left out.
	 *
	 * @return void
	 */
	public function testAPersonWithoutAProfileGetsANewLearnerProfile(): void {
		$person = $this->records(sync: 'hr-humaniq-to-learniq-profiles', file: 'humaniq-people.json')[1];
		$mapped = $this->map(slug: 'humaniq-person-to-learniq-profile', input: $person);

		$this->assertArrayNotHasKey(key: 'id', array: $mapped);
		$this->assertArrayNotHasKey(key: 'department', array: $mapped);
		$this->assertArrayNotHasKey(key: 'managerId', array: $mapped);
		$this->assertSame(expected: self::DEFAULT_TENANT, actual: $mapped['tenant_id']);
		$this->assertSame(expected: ['learner'], actual: $mapped['roles']);
		$this->assertSame(expected: 'Planner', actual: $mapped['jobTitle']);
		$this->assertSame(expected: 's.kok', actual: $mapped['ncUserId']);
	}//end testAPersonWithoutAProfileGetsANewLearnerProfile()

	/**
	 * A new hire from AFAS becomes a learner profile with the AFAS department, job title and manager.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/hr-learner-profile-feed/spec.md#scenario-a-new-hire-from-afas-gets-a-profile
	 */
	public function testANewHireFromAfasGetsAProfile(): void {
		$row = $this->records(sync: 'hr-afas-to-learniq-profiles', file: 'afas-medewerkers.json')[0];
		$mapped = $this->map(slug: 'afas-employee-to-learniq-profile', input: $row);

		$this->assertArrayNotHasKey(key: 'id', array: $mapped);
		unset($mapped['hrSyncedAt']);
		$this->assertSame(
			expected: [
				'ncUserId'   => 's.yilmaz',
				'tenant_id'  => self::DEFAULT_TENANT,
				'roles'      => ['learner'],
				'department' => 'Kantoor',
				'jobTitle'   => 'Planner',
				'managerId'  => 'm.bakker',
				'hrSource'   => 'afas',
			],
			actual: $mapped
		);
	}//end testANewHireFromAfasGetsAProfile()

	/**
	 * Every mapped profile is one learniq's LearnerProfile accepts.
	 *
	 * @return void
	 */
	public function testEveryMappedProfileIsOneLearniqAccepts(): void {
		$contract = $this->fixture(file: 'learner-profile.schema.json');
		$checked = 0;
		$feeds = [
			'humaniq-person-to-learniq-profile' => $this->records(sync: 'hr-humaniq-to-learniq-profiles', file: 'humaniq-people.json'),
			'afas-employee-to-learniq-profile'  => $this->records(sync: 'hr-afas-to-learniq-profiles', file: 'afas-medewerkers.json'),
		];
		$conditions = [
			'humaniq-person-to-learniq-profile' => $this->seeds()['synchronization']['hr-humaniq-to-learniq-profiles']['conditions'],
			'afas-employee-to-learniq-profile'  => $this->seeds()['synchronization']['hr-afas-to-learniq-profiles']['conditions'],
		];
		foreach ($feeds as $slug => $records) {
			foreach ($records as $record) {
				if ($this->holds(conditions: $conditions[$slug], record: $record) === false) {
					continue;
				}

				$mapped = $this->map(slug: $slug, input: $record);
				unset($mapped['id']);
				$this->assertSame(expected: [], actual: RegisterSchemaValidator::errorsAgainst(schema: $contract, object: $mapped), message: $slug);
				$this->assertMatchesRegularExpression(pattern: '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', string: $mapped['hrSyncedAt']);
				$checked++;
			}
		}

		$this->assertSame(expected: 3, actual: $checked);
	}//end testEveryMappedProfileIsOneLearniqAccepts()

	/**
	 * A record without a Nextcloud user is skipped by the synchronization's condition, in both feeds.
	 *
	 * @spec openspec/specs/hr-learner-profile-feed/spec.md#scenario-the-feed-holds-someone-without-a-nextcloud-user
	 *
	 * @return void
	 */
	public function testARecordWithoutANextcloudUserIsSkipped(): void {
		$humaniq = $this->seeds()['synchronization']['hr-humaniq-to-learniq-profiles']['conditions'];
		$people = $this->records(sync: 'hr-humaniq-to-learniq-profiles', file: 'humaniq-people.json');
		$this->assertTrue(condition: $this->holds(conditions: $humaniq, record: $people[0]));
		$this->assertFalse(condition: $this->holds(conditions: $humaniq, record: $people[2]));

		$afas = $this->seeds()['synchronization']['hr-afas-to-learniq-profiles']['conditions'];
		$rows = $this->records(sync: 'hr-afas-to-learniq-profiles', file: 'afas-medewerkers.json');
		$this->assertTrue(condition: $this->holds(conditions: $afas, record: $rows[0]));
		$this->assertFalse(condition: $this->holds(conditions: $afas, record: $rows[1]));
	}//end testARecordWithoutANextcloudUserIsSkipped()

	/**
	 * Both synchronizations hold their conditions in the shape the synchronization schema types: a list of
	 * JsonLogic groups. A bare JsonLogic object fails the schema, so the register import left both
	 * synchronizations out of an install (found live, connectors-hr-learner-profiles task 3).
	 *
	 * @spec openspec/changes/archive/2026-11-29-connectors-hr-learner-profiles/tasks.md
	 *
	 * @return void
	 */
	public function testTheConditionsAreTheListTheSchemaTypes(): void {
		$register = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/lib/Settings/integriq_register.json'), true);
		$property = $register['components']['schemas']['synchronization']['properties']['conditions'];
		$this->assertSame(expected: 'array', actual: $property['type']);

		foreach (['hr-humaniq-to-learniq-profiles', 'hr-afas-to-learniq-profiles'] as $slug) {
			$conditions = $this->seeds()['synchronization'][$slug]['conditions'];
			$this->assertTrue(condition: array_is_list($conditions), message: $slug.': conditions is a list');
			$this->assertSame(
				expected: [],
				actual: RegisterSchemaValidator::errorsAgainst(
					schema: ['type' => 'object', 'properties' => ['conditions' => $property]],
					object: ['conditions' => $conditions]
				),
				message: $slug
			);
		}
	}//end testTheConditionsAreTheListTheSchemaTypes()

	/**
	 * Whether a record passes a synchronization's conditions, decided by the engine itself.
	 *
	 * @param mixed                $conditions The synchronization's conditions.
	 * @param array<string, mixed> $record     The source record.
	 *
	 * @return bool
	 */
	private function holds(mixed $conditions, array $record): bool {
		$method = new \ReflectionMethod(SynchronizationService::class, 'conditionsHold');
		return $method->invoke(null, $conditions, $record);
	}//end holds()

	/**
	 * Without learniq/learner-profile on the lookup allowlist the mapping refuses instead of writing a second profile.
	 *
	 * @spec openspec/changes/archive/2026-11-29-connectors-hr-learner-profiles/specs/hr-learner-profile-feed/spec.md#requirement-the-hr-templates-ship-dormant-and-need-the-lookup-allowlist-req-hlp-003
	 *
	 * @spec openspec/specs/hr-learner-profile-feed/spec.md#scenario-the-allowlist-is-not-set
	 *
	 * @return void
	 */
	public function testWithoutTheAllowlistTheMappingRefuses(): void {
		$person = $this->records(sync: 'hr-humaniq-to-learniq-profiles', file: 'humaniq-people.json')[0];

		$this->expectException(exception: Exception::class);
		$this->expectExceptionMessage(message: 'lookup allowlist');
		$this->map(slug: 'humaniq-person-to-learniq-profile', input: $person, allowed: false);
	}//end testWithoutTheAllowlistTheMappingRefuses()

	/**
	 * Both synchronizations are incremental on a cursor their records carry and write learniq's learner profiles.
	 *
	 * @return void
	 */
	public function testBothSynchronizationsAreIncrementalAndWriteLearnerProfiles(): void {
		$humaniq = $this->seeds()['synchronization']['hr-humaniq-to-learniq-profiles'];
		$this->assertSame(expected: 'humaniq-learning-people', actual: $humaniq['sourceId']);
		$this->assertSame(expected: '{{ cursor }}', actual: $humaniq['sourceConfig']['query']['modifiedSince']);
		$person = $this->records(sync: 'hr-humaniq-to-learniq-profiles', file: 'humaniq-people.json')[0];
		$this->assertArrayHasKey(key: $humaniq['sourceConfig']['cursorField'], array: $person);

		$afas = $this->seeds()['synchronization']['hr-afas-to-learniq-profiles'];
		$this->assertSame(expected: 'afas-profit-hr', actual: $afas['sourceId']);
		$this->assertSame(expected: '{{ cursor }}', actual: $afas['sourceConfig']['query']['filtervalues']);
		$this->assertSame(expected: $afas['sourceConfig']['cursorField'], actual: $afas['sourceConfig']['query']['filterfieldids']);
		$this->assertSame(expected: 'offset', actual: $afas['sourceConfig']['paginationMode']);
		$this->assertSame(expected: 'skip', actual: $afas['sourceConfig']['paginationQuery']);
		$row = $this->records(sync: 'hr-afas-to-learniq-profiles', file: 'afas-medewerkers.json')[0];
		$this->assertArrayHasKey(key: $afas['sourceConfig']['cursorField'], array: $row);

		foreach ([$humaniq, $afas] as $sync) {
			$this->assertSame(expected: 'incremental', actual: $sync['syncMode']);
			$this->assertSame(expected: 'learniq/learner-profile', actual: $sync['targetId']);
			$this->assertSame(expected: 'register/schema', actual: $sync['targetType']);
			$this->assertArrayNotHasKey(key: 'events', array: $sync['sourceConfig'], message: 'learniq re-assigns training on the profile events');
		}
	}//end testBothSynchronizationsAreIncrementalAndWriteLearnerProfiles()

	/**
	 * The AFAS source ships disabled with its token held by the credential broker, and no secret in the file.
	 *
	 * @spec openspec/changes/archive/2026-11-29-connectors-hr-learner-profiles/specs/hr-learner-profile-feed/spec.md#requirement-the-hr-templates-ship-dormant-and-need-the-lookup-allowlist-req-hlp-003
	 *
	 * @spec openspec/specs/hr-learner-profile-feed/spec.md#scenario-a-fresh-install
	 *
	 * @return void
	 */
	public function testTheAfasSourceIsDormantAndBrokered(): void {
		$source = $this->seeds()['source']['afas-profit-hr'];

		$this->assertFalse(condition: $source['isEnabled']);
		$configuration = $source['configuration'];
		$this->assertSame(expected: ['credentialRef' => ['credentialName' => 'afas-profit-hr-token']], actual: $configuration['authentication']['token']);
		$this->assertSame(expected: 'AfasToken {{ source.configuration.authentication.token }}', actual: $configuration['headers']['Authorization']);
		$this->assertSame(expected: '', actual: $source['location']);

		$this->assertFalse(condition: $this->seeds(file: 'studytube-lms-source.json')['source']['humaniq-learning-people']['isEnabled']);
		$synchronizations = $this->seeds()['synchronization'];
		$this->assertSame(expected: 'humaniq-learning-people', actual: $synchronizations['hr-humaniq-to-learniq-profiles']['sourceId']);
		$this->assertSame(expected: 'afas-profit-hr', actual: $synchronizations['hr-afas-to-learniq-profiles']['sourceId']);
	}//end testTheAfasSourceIsDormantAndBrokered()
}//end class
