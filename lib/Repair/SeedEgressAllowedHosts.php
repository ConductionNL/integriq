<?php

/**
 * Integriq repair step: allow the hosts existing sources already call (integriq#1004).
 *
 * Since integriq#1004 every outbound call goes through the EgressGuard: plain
 * http, loopback, private and reserved addresses are refused unless the host is
 * on the `egress_allowed_hosts` app config list. A source an administrator set
 * up before that, pointing at an internal service, would stop working on
 * upgrade. This step lists the host of every such source once, so those keep
 * working, and the guard applies to every source added afterwards.
 *
 * It runs once: the `egress_allowed_hosts_seeded` flag stops a later upgrade
 * from allowing hosts of sources created since. Link-local and cloud metadata
 * targets stay refused even when listed. Never fatal; logs hosts, never URLs.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Exception\EgressRefusedException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Security\EgressGuard;
use OCA\Integriq\Service\Security\EgressGuardInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Adds the hosts existing sources call to the egress allowlist, once.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
 */
class SeedEgressAllowedHosts implements IRepairStep {

	/**
	 * App config flag set once the seeding ran.
	 *
	 * @var string
	 */
	public const SEEDED_KEY = 'egress_allowed_hosts_seeded';

	/**
	 * The most sources one run reads.
	 *
	 * @var integer
	 */
	private const MAX_SOURCES = 10000;

	/**
	 * Source types answered in-process; they send nothing.
	 *
	 * @var array<int,string>
	 */
	private const IN_PROCESS_TYPES = ['feed', 'case-system'];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface        $container Resolves OpenRegister lazily, so the step is a no-op without it.
	 * @param IAppConfig                $appConfig Holds the allowlist and the seeded flag.
	 * @param LoggerInterface           $logger    Logs hosts, never URLs.
	 * @param EgressGuardInterface|null $guard     Judges a location; built over $appConfig when null.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private ?EgressGuardInterface $guard = null,
	) {
		$this->guard = ($guard ?? new EgressGuard(appConfig: $appConfig));
	}//end __construct()

	/**
	 * The repair step's name.
	 *
	 * @return string
	 *
	 * @spec exclude Framework IRepairStep metadata accessor; no domain behavior.
	 */
	public function getName(): string {
		return 'Allow the hosts existing sources call on the outbound egress allowlist';
	}//end getName()

	/**
	 * List the host of every existing source the guard would now refuse, once.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	public function run(IOutput $output): void {
		if ($this->appConfig->getValueString(AppIdentity::APP_ID, self::SEEDED_KEY, '') === '1') {
			return;
		}

		try {
			$objectService = $this->container->get(OrObjectService::class);
		} catch (Throwable $exception) {
			$output->info('Integriq: OpenRegister not available; the egress allowlist is seeded on a later run.');
			return;
		}

		$sources = $this->sources(objectService: $objectService);
		if ($sources === null) {
			return;
		}

		$hosts = $this->hostsToAllow(sources: $sources);
		$current = $this->appConfig->getValueString(AppIdentity::APP_ID, EgressGuard::ALLOWED_HOSTS_KEY, '');
		$merged = self::mergedList(current: $current, hosts: $hosts);
		if ($merged !== $current) {
			$this->appConfig->setValueString(AppIdentity::APP_ID, EgressGuard::ALLOWED_HOSTS_KEY, $merged);
			$output->info('Integriq: allowed ' . count($hosts) . ' host(s) existing sources call: ' . implode(', ', $hosts) . '.');
			$this->logger->info('Integriq seeded the egress allowlist from existing sources', ['hosts' => $hosts]);
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::SEEDED_KEY, '1');
	}//end run()

	/**
	 * The hosts of the given sources that the guard refuses today, in order, once each.
	 *
	 * Pure apart from the guard, so the rules are testable without OpenRegister.
	 *
	 * @param array<int,array<string,mixed>> $sources The raw source objects.
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	public function hostsToAllow(array $sources): array {
		$hosts = [];
		foreach ($sources as $source) {
			$location = ($source['location'] ?? null);
			if (is_string($location) === false
				|| in_array(($source['type'] ?? null), self::IN_PROCESS_TYPES, true) === true
				|| preg_match('#^https?://#i', $location) !== 1
			) {
				continue;
			}

			$host = strtolower(trim((string)parse_url($location, PHP_URL_HOST), '[]'));
			if ($host === '' || in_array($host, $hosts, true) === true) {
				continue;
			}

			try {
				$this->guard->assertAllowed(url: $location);
			} catch (EgressRefusedException) {
				$hosts[] = $host;
			}
		}

		return $hosts;
	}//end hostsToAllow()

	/**
	 * The comma-separated allowlist with the hosts appended that it lacks.
	 *
	 * @param string            $current The current list.
	 * @param array<int,string> $hosts   The hosts to add.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	public static function mergedList(string $current, array $hosts): string {
		$entries = [];
		foreach (explode(',', $current) as $entry) {
			$entry = strtolower(trim($entry));
			if ($entry !== '') {
				$entries[] = $entry;
			}
		}

		$added = false;
		foreach ($hosts as $host) {
			if (in_array($host, $entries, true) === false) {
				$entries[] = $host;
				$added = true;
			}
		}

		if ($added === false) {
			return $current;
		}

		return implode(',', $entries);
	}//end mergedList()

	/**
	 * Every source as a raw array, or null when they cannot be listed.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 *
	 * @return array<int,array<string,mixed>>|null
	 */
	private function sources(OrObjectService $objectService): ?array {
		try {
			$found = $objectService->findAll(
				config: [
					'filters' => ['register' => 'integriq', 'schema' => 'source'],
					'limit' => self::MAX_SOURCES,
				],
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Integriq: could not list the sources to seed the egress allowlist',
				['exceptionClass' => get_class($exception)]
			);

			return null;
		}

		if (is_array($found['results'] ?? null) === true) {
			$found = $found['results'];
		}

		$sources = [];
		foreach ($found as $source) {
			if ($source instanceof ObjectEntity) {
				$source = $source->getObject();
			}

			if (is_array($source) === true) {
				$sources[] = $source;
			}
		}

		return $sources;
	}//end sources()
}//end class
