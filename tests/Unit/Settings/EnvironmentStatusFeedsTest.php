<?php

/**
 * The environment status feed mappings and synchronizations.
 *
 * Every mapping is executed by the REAL MappingService against recorded
 * Nextcloud answers (tests/fixtures/environment-status/: status.php, the OCS
 * app details, serverinfo and capabilities) and the result is checked against
 * the stackiq schemas it is written into: stackiq main
 * lib/Settings/register.d/client-environment-installation.json (environment)
 * and environment-health-and-backups.json (environmentCheck).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Flow\MappingOwnership;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;

/**
 * Seed, ownership and payload tests for environment-status-sources.
 */
class EnvironmentStatusFeedsTest extends TestCase {

	private const FRAGMENT = __DIR__ . '/../../../lib/Settings/register.d/environment-status-feeds.json';

	private const FIXTURES = __DIR__ . '/../../fixtures/environment-status/';

	/**
	 * Fields staff own on a stackiq environment: a feed never maps them.
	 */
	private const STAFF_ONLY = ['client', 'clientName', 'packageName', 'subscription', 'supportTier', 'hostingParty', 'supportContract', 'clientSince'];

	/**
	 * Fields a feed writes only when it creates the environment.
	 */
	private const CREATE_ONLY = ['name', 'kind', 'source', 'status'];

	/**
	 * stackiq environmentCheck.state enum.
	 */
	private const CHECK_STATE = ['ok', 'warning', 'failed', 'unknown'];

	private const ENVIRONMENT = '6f0b7c55-3c1e-4b8e-9a51-2f7f4f1c9d10';

	private MappingService $mappingService;

	/**
	 * The fragment, decoded.
	 *
	 * @var array<string, mixed>
	 */
	private array $fragment;

	/**
	 * Build the real mapping engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->fragment = json_decode((string)file_get_contents(self::FRAGMENT), true, 512, JSON_THROW_ON_ERROR);
		$this->mappingService = OpenRegisterMappingEngine::mappingService(
			$this,
			$this->createMock(CallService::class),
			$this->createMock(FileService::class),
			$this->createMock(ObjectService::class),
			$this->createMock(OrObjectService::class),
			$this->createMock(SynchronizationContractService::class),
		);

	}//end setUp()

	/**
	 * Every mapping owns every field, never maps a staff field, and leaves the
	 * create-only fields to stackiq.
	 *
	 * @return void
	 */
	public function testEveryMappingOwnsEveryFieldAndNoStaffField(): void {
		$mappings = $this->objectsOf(schema: 'mapping');
		$this->assertSame(
			['environment-instance-inventory', 'environment-selfhosted-version', 'environment-workplace-check', 'environment-certificate-check', 'environment-certificate'],
			array_keys($mappings)
		);

		foreach ($mappings as $slug => $mapping) {
			$this->assertSame([], MappingOwnership::unownedFields(definition: $mapping), $slug);
			$this->assertSame(array_keys($mapping['mapping']), array_keys($mapping['ownership']), $slug);
			$this->assertFalse($mapping['passThrough'], $slug);
			$this->assertSame($slug, $mapping['slug']);
			foreach (self::STAFF_ONLY as $field) {
				$this->assertArrayNotHasKey($field, $mapping['mapping'], $slug . ' maps staff field ' . $field);
			}

			foreach (self::CREATE_ONLY as $field) {
				if (array_key_exists($field, $mapping['ownership']) === true) {
					$this->assertSame('stackiq', $mapping['ownership'][$field], $slug . ' ' . $field);
				}
			}
		}

	}//end testEveryMappingOwnsEveryFieldAndNoStaffField()

	/**
	 * The synchronizations are dormant contract holders: no source, no schedule.
	 *
	 * @return void
	 */
	public function testSynchronizationsHoldContractsOnly(): void {
		$synchronizations = $this->objectsOf(schema: 'synchronization');
		$mappings = $this->objectsOf(schema: 'mapping');
		$this->assertSame(['environment-instance-inventory', 'environment-probe', 'environment-selfhosted-pull'], array_keys($synchronizations));

		foreach ($synchronizations as $slug => $synchronization) {
			$this->assertArrayNotHasKey('sourceId', $synchronization, $slug);
			$this->assertArrayNotHasKey('targetId', $synchronization, $slug);
			$this->assertSame('environment-status', $synchronization['configurations'][0], $slug);
			$this->assertArrayHasKey($synchronization['configurations'][1], $mappings, $slug);
		}

		$this->assertSame([], $this->objectsOf(schema: 'source'), 'sources come from the Store templates, one per instance');
		$this->assertStringNotContainsString('Centric', (string)file_get_contents(self::FRAGMENT));

	}//end testSynchronizationsHoldContractsOnly()

	/**
	 * A new instance is created planned, without a client, with its versions,
	 * apps and users; a second run carries only the fields the source owns.
	 *
	 * @return void
	 */
	public function testInstanceInventoryCreatesPlannedAndUpdatesOnlySourceFields(): void {
		$result = $this->map(slug: 'environment-instance-inventory', input: $this->instanceInput());

		$this->assertSame('src-zuiddrecht', $result['sourceRef']);
		$this->assertSame('zuiddrecht.conduction.cloud', $result['host']);
		$this->assertSame('zuiddrecht.conduction.cloud', $result['name']);
		$this->assertSame('instance', $result['kind']);
		$this->assertSame('instance', $result['source']);
		$this->assertSame('planned', $result['status']);
		$this->assertSame('31.0.4', $result['nextcloudVersion']);
		$this->assertArrayNotHasKey('nextcloudEdition', $result, 'an empty edition is left out');
		$this->assertSame(212, $result['usersTotal']);
		$this->assertSame(187, $result['usersActive30d']);
		$this->assertSame('instance', $result['reportSource']);
		$this->assertNotFalse(strtotime($result['lastReportedAt']));
		$this->assertArrayNotHasKey('client', $result);
		$this->assertArrayNotHasKey('storageUsedBytes', $result);
		$this->assertSame(
			[
				['appId' => 'dossiq', 'name' => 'Dossiq', 'installedVersion' => '1.4.2', 'enabled' => true],
				['appId' => 'openregister', 'name' => 'OpenRegister', 'installedVersion' => '0.2.10', 'enabled' => true],
				['appId' => 'files', 'name' => 'files', 'installedVersion' => '', 'enabled' => true],
			],
			$result['apps']
		);

		$definition = $this->objectsOf(schema: 'mapping')['environment-instance-inventory'];
		$update = MappingOwnership::keepWriterFields(mapped: $result, ownership: $definition['ownership'], mode: 'inbound');
		foreach (self::CREATE_ONLY as $field) {
			$this->assertArrayNotHasKey($field, $update, 'an update never writes ' . $field);
		}

		$this->assertSame('31.0.4', $update['nextcloudVersion']);
		$this->assertSame('src-zuiddrecht', $update['sourceRef']);

	}//end testInstanceInventoryCreatesPlannedAndUpdatesOnlySourceFields()

	/**
	 * An instance without the 30-day figure leaves usersActive30d out instead of
	 * writing a 24-hour count under a 30-day name.
	 *
	 * @return void
	 */
	public function testInstanceInventoryLeavesOutActiveUsersWhenNotReported(): void {
		$input = $this->instanceInput();
		unset($input['serverinfo']['activeUsers']['last1month']);

		$result = $this->map(slug: 'environment-instance-inventory', input: $input);

		$this->assertArrayNotHasKey('usersActive30d', $result);
		$this->assertSame(212, $result['usersTotal']);

	}//end testInstanceInventoryLeavesOutActiveUsersWhenNotReported()

	/**
	 * The self-hosted pull writes the version only, never apps.
	 *
	 * @return void
	 */
	public function testSelfHostedPullWritesVersionOnly(): void {
		$result = $this->map(
			slug: 'environment-selfhosted-version',
			input: [
				'_source' => ['id' => 'src-veldhuis', 'location' => 'https://cloud.veldhuis.nl:443/'],
				'status' => $this->fixture(name: 'status.json'),
				'capabilities' => $this->fixture(name: 'capabilities.json'),
			]
		);

		$this->assertSame('src-veldhuis', $result['sourceRef']);
		$this->assertSame('cloud.veldhuis.nl', $result['host']);
		$this->assertSame('self-hosted', $result['kind']);
		$this->assertSame('planned', $result['status']);
		$this->assertSame('31.0.4', $result['nextcloudVersion']);
		$this->assertSame('status-pull', $result['reportSource']);
		$this->assertArrayNotHasKey('apps', $result);
		$this->assertArrayNotHasKey('client', $result);

	}//end testSelfHostedPullWritesVersionOnly()

	/**
	 * The workplace check: up is ok with its latency, maintenance a warning, a 503
	 * or no answer failed.
	 *
	 * @return void
	 */
	public function testWorkplaceCheckStates(): void {
		$up = $this->map(slug: 'environment-workplace-check', input: $this->probeInput(probe: ['up' => true, 'status' => 200, 'latencyMs' => 212, 'body' => ['maintenance' => false]]));
		$this->assertSame(self::ENVIRONMENT, $up['environment']);
		$this->assertSame('workplace', $up['service']);
		$this->assertSame('ok', $up['state']);
		$this->assertSame('212 ms', $up['text']);
		$this->assertSame(212, $up['latencyMs']);
		$this->assertSame(5, $up['expectedIntervalMinutes']);
		$this->assertSame('2026-12-13T08:30:00+00:00', $up['checkedAt']);

		$maintenance = $this->map(slug: 'environment-workplace-check', input: $this->probeInput(probe: ['up' => true, 'status' => 200, 'latencyMs' => 80, 'body' => ['maintenance' => true]]));
		$this->assertSame('warning', $maintenance['state']);

		$down = $this->map(slug: 'environment-workplace-check', input: $this->probeInput(probe: ['up' => false, 'status' => 503, 'latencyMs' => null, 'error' => 'Service Unavailable']));
		$this->assertSame('failed', $down['state']);
		$this->assertSame('HTTP 503', $down['text']);
		$this->assertArrayNotHasKey('latencyMs', $down);

		$gone = $this->map(slug: 'environment-workplace-check', input: $this->probeInput(probe: ['up' => false, 'status' => null, 'latencyMs' => null, 'error' => 'Could not resolve host']));
		$this->assertSame('failed', $gone['state']);
		$this->assertSame('Could not resolve host', $gone['text']);

		foreach ([$up, $maintenance, $down, $gone] as $check) {
			$this->assertContains($check['state'], self::CHECK_STATE);
		}

	}//end testWorkplaceCheckStates()

	/**
	 * The certificate check: far ahead ok, within 14 days a warning, expired
	 * failed, unread unknown; the environment keeps its last date when unread.
	 *
	 * @return void
	 */
	public function testCertificateCheckAndDate(): void {
		$cases = [
			'+90 days' => 'ok',
			'+10 days' => 'warning',
			'-2 days' => 'failed',
		];
		foreach ($cases as $offset => $state) {
			$end = (new \DateTimeImmutable($offset))->format(DATE_ATOM);
			$check = $this->map(slug: 'environment-certificate-check', input: $this->probeInput(probe: ['certificateValidUntil' => $end]));
			$this->assertSame('certificate', $check['service']);
			$this->assertSame($state, $check['state'], $offset);
			$this->assertSame(substr($end, 0, 10), $check['text']);

			$environment = $this->map(slug: 'environment-certificate', input: $this->probeInput(probe: ['certificateValidUntil' => $end]));
			$this->assertSame(['id' => self::ENVIRONMENT, 'certificateValidUntil' => substr($end, 0, 10)], $environment);
		}

		$unread = $this->map(slug: 'environment-certificate-check', input: $this->probeInput(probe: ['certificateValidUntil' => null]));
		$this->assertSame('unknown', $unread['state']);
		$this->assertArrayNotHasKey('text', $unread);

		$environment = $this->map(slug: 'environment-certificate', input: $this->probeInput(probe: ['certificateValidUntil' => null]));
		$this->assertSame(['id' => self::ENVIRONMENT], $environment);

	}//end testCertificateCheckAndDate()

	/**
	 * The input stackiq's inventory flow assembles for one instance.
	 *
	 * @return array<string, mixed> The input.
	 */
	private function instanceInput(): array {
		return [
			'_source' => ['id' => 'src-zuiddrecht', 'location' => 'https://Zuiddrecht.conduction.cloud'],
			'status' => $this->fixture(name: 'status.json'),
			'apps' => $this->fixture(name: 'apps.json'),
			'serverinfo' => $this->fixture(name: 'serverinfo.json'),
		];

	}//end instanceInput()

	/**
	 * One item after the source-probe step.
	 *
	 * @param array<string, mixed> $probe The probe result.
	 *
	 * @return array<string, mixed> The input.
	 */
	private function probeInput(array $probe): array {
		return [
			'_environment' => ['id' => self::ENVIRONMENT],
			'probe' => $probe + ['checkedAt' => '2026-12-13T08:30:00+00:00'],
		];

	}//end probeInput()

	/**
	 * Run one seeded mapping through the real mapping engine.
	 *
	 * @param string $slug The mapping slug.
	 * @param array $input The mapping input.
	 *
	 * @return array The mapped result.
	 */
	private function map(string $slug, array $input): array {
		$mapping = $this->objectsOf(schema: 'mapping')[$slug];

		return $this->mappingService->executeMapping(mapping: $mapping, input: $input);

	}//end map()

	/**
	 * The seeded objects of one schema, keyed by slug, in file order.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return array<string, array<string, mixed>> The objects.
	 */
	private function objectsOf(string $schema): array {
		$objects = [];
		foreach ($this->fragment['components']['objects'] as $object) {
			if ($object['@self']['schema'] === $schema) {
				$objects[$object['@self']['slug']] = $object;
			}
		}

		return $objects;

	}//end objectsOf()

	/**
	 * A recorded answer.
	 *
	 * @param string $name The fixture file name.
	 *
	 * @return array The decoded answer.
	 */
	private function fixture(string $name): array {
		return json_decode((string)file_get_contents(self::FIXTURES . $name), true, 512, JSON_THROW_ON_ERROR);

	}//end fixture()
}//end class
