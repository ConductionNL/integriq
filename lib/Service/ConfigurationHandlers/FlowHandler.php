<?php

/**
 * Flow configuration handler.
 *
 * Exports the OpenRegister flows that belong to a configuration, previews
 * their import, and imports them again, so a configuration export is complete.
 *
 * @category Service
 * @package  OCA\Integriq\Service\ConfigurationHandlers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\ConfigurationHandlers;

use InvalidArgumentException;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * A flow belongs to a configuration by membership: OpenRegister stores the
 * configuration's id on the flow (`configuration`). The export selects the
 * flows by that field; nothing is inferred from what the nodes reference.
 *
 * Each flow travels in OpenRegister's portable form: its identity (uuid,
 * slug, app, configuration) and its definition, never its owner,
 * organisation, shares, run state or webhook address tokens. Node references
 * to the configuration's sources, mappings, rules, endpoints and
 * synchronizations are written as slugs on export and resolved to the
 * importing instance's ids on import, like every other component.
 *
 * Export, preview and import all go through OpenRegister's FlowPortability,
 * as the acting user, so its matching (uuid, then app and slug) and lifecycle
 * apply: a new flow arrives as a disabled draft, and a changed graph on a
 * published flow becomes a new draft version an administrator publishes.
 * occ is not a supported path for flows: it has no user and no organisation.
 *
 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md
 */
class FlowHandler {

	public const PORTABILITY_CLASS = 'OCA\\OpenRegister\\Service\\Flow\\FlowPortability';

	/**
	 * The node config keys that reference a configuration entity, and the entity type each names.
	 *
	 * @var array<string, string>
	 */
	public const REFERENCE_KEYS = [
		'synchronization' => 'synchronization',
		'synchronizationId' => 'synchronization',
		'source' => 'source',
		'sourceId' => 'source',
		'mapping' => 'mapping',
		'mappingId' => 'mapping',
		'rule' => 'rule',
		'endpoint' => 'endpoint',
	];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container   Resolves OpenRegister's flow portability when OpenRegister is installed.
	 * @param IUserSession|null  $userSession The session of the administrator importing, who becomes the run-as user of a trigger that names none.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?IUserSession $userSession=null,
	) {
	}//end __construct()

	/**
	 * The portable flows of a configuration, keyed by slug, with node references as slugs.
	 *
	 * @param string                               $configurationId The configuration whose member flows to export.
	 * @param array<string, array<string, string>> $idToSlug        Per entity type, the configuration's ids mapped to their slugs.
	 *
	 * @return array<string, array<string, mixed>>
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-member-flows
	 */
	public function export(string $configurationId, array $idToSlug): array {
		$portability = $this->portability();
		if ($portability === null || trim($configurationId) === '') {
			return [];
		}

		$document = (array)$portability->export([], $configurationId);
		$exported = [];
		foreach ((array)($document['flows'] ?? []) as $flow) {
			$flow = (array)$flow;
			$flow['nodes'] = self::referencesAsSlugs(nodes: (array)($flow['nodes'] ?? []), idToSlug: $idToSlug);
			$exported[(string)($flow['slug'] ?? $flow['uuid'] ?? count($exported))] = $flow;
		}

		ksort($exported, SORT_STRING);

		return $exported;
	}//end export()

	/**
	 * What an import of the flows would do, per slug, writing nothing.
	 *
	 * @param array<string, array<string, mixed>>  $definitions   The flows, keyed by slug.
	 * @param array<string, array<string, string>> $slugToId      Per entity type, slugs mapped to this instance's ids.
	 * @param string|null                          $configuration The configuration the flows become members of, when they name none.
	 *
	 * @return array<string, array<string, mixed>> OpenRegister's report per flow, keyed by slug.
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-the-import-preview-shows-what-happens-to-each-flow
	 */
	public function preview(array $definitions, array $slugToId, ?string $configuration=null): array {
		$portability = $this->portability();
		if ($definitions === [] || $portability === null) {
			return [];
		}

		[$slugs, $flows] = $this->portableFlows(definitions: $definitions, slugToId: $slugToId, configuration: $configuration);

		return $this->bySlug(slugs: $slugs, report: (array)$portability->preview(['flows' => $flows]));
	}//end preview()

	/**
	 * Create or update the flows of an imported configuration.
	 *
	 * A flow OpenRegister refuses is reported as failed; the others are still imported.
	 *
	 * @param array<string, array<string, mixed>>  $definitions   The flows, keyed by slug.
	 * @param array<string, array<string, string>> $slugToId      Per entity type, slugs mapped to this instance's ids.
	 * @param string|null                          $configuration The configuration the flows become members of, when they name none.
	 *
	 * @return array<string, array<string, mixed>> OpenRegister's report per flow, keyed by slug: action, uuid, draft outcome.
	 *
	 * @throws InvalidArgumentException When OpenRegister's flow engine is missing.
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-an-import-onto-a-published-flow-becomes-a-new-draft-version
	 */
	public function import(array $definitions, array $slugToId, ?string $configuration=null): array {
		if ($definitions === []) {
			return [];
		}

		$portability = $this->portability();
		if ($portability === null) {
			throw new InvalidArgumentException('The configuration carries flows, but OpenRegister\'s flow engine is not available.');
		}

		[$slugs, $flows] = $this->portableFlows(definitions: $definitions, slugToId: $slugToId, configuration: $configuration);

		return $this->bySlug(slugs: $slugs, report: (array)$portability->import(['flows' => $flows]));
	}//end import()

	/**
	 * The definitions as OpenRegister's portable flows, in order, with the slug each was keyed by.
	 *
	 * A definition without a slug (an export from before flows had one) takes
	 * the key it was filed under, which is the same slug OpenRegister derives
	 * from its name. A definition without a configuration takes the one given.
	 *
	 * @param array<string, array<string, mixed>>  $definitions   The flows, keyed by slug.
	 * @param array<string, array<string, string>> $slugToId      Per entity type, slugs mapped to this instance's ids.
	 * @param string|null                          $configuration The fallback configuration.
	 *
	 * @return array{0: list<string>, 1: list<array<string, mixed>>}
	 */
	private function portableFlows(array $definitions, array $slugToId, ?string $configuration): array {
		$slugs = [];
		$flows = [];
		foreach ($definitions as $slug => $definition) {
			if (is_array($definition) === false) {
				continue;
			}

			$definition['nodes'] = $this->translateNodes(nodes: (array)($definition['nodes'] ?? []), lookup: $slugToId);
			if (trim((string)($definition['slug'] ?? '')) === '') {
				$definition['slug'] = (string)$slug;
			}

			if (trim((string)($definition['configuration'] ?? '')) === '' && trim((string)$configuration) !== '') {
				$definition['configuration'] = trim((string)$configuration);
			}

			$slugs[] = (string)$slug;
			$flows[] = $definition;
		}

		return [$slugs, $flows];
	}//end portableFlows()

	/**
	 * OpenRegister's per-flow report keyed by the slug each flow was filed under.
	 *
	 * @param list<string>         $slugs  The slugs, in document order.
	 * @param array<string, mixed> $report OpenRegister's report (`flows` in document order).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function bySlug(array $slugs, array $report): array {
		$keyed = [];
		foreach ((array)($report['flows'] ?? []) as $position => $flow) {
			$keyed[($slugs[$position] ?? (string)$position)] = (array)$flow;
		}

		return $keyed;
	}//end bySlug()

	/**
	 * The stored nodes with each entity reference written as its slug, for an export.
	 *
	 * Separate from translateNodes(), which takes the nodes of an uploaded
	 * document: what an export writes to files never passes through a function
	 * that also carries request data.
	 *
	 * @param array<int, mixed>                    $nodes    The flow's nodes, as OpenRegister stores them.
	 * @param array<string, array<string, string>> $idToSlug Per entity type, ids mapped to slugs.
	 *
	 * @return array<int, mixed>
	 */
	private static function referencesAsSlugs(array $nodes, array $idToSlug): array {
		$written = [];
		foreach ($nodes as $position => $node) {
			if (is_array($node) === true && is_array($node['config'] ?? null) === true) {
				foreach (self::REFERENCE_KEYS as $key => $type) {
					$reference = ($node['config'][$key] ?? null);
					if (is_scalar($reference) === true && isset($idToSlug[$type][(string)$reference]) === true) {
						$node['config'][$key] = $idToSlug[$type][(string)$reference];
					}
				}
			}

			$written[$position] = $node;
		}

		return $written;
	}//end referencesAsSlugs()

	/**
	 * The nodes of an imported document with each entity reference looked up from slug to this instance's id.
	 *
	 * A reference the lookup does not know is kept as it is.
	 *
	 * @param array<int, mixed>                    $nodes  The flow's nodes.
	 * @param array<string, array<string, string>> $lookup Per entity type, slugs mapped to ids.
	 *
	 * @return array<int, mixed>
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-an-import-onto-a-published-flow-becomes-a-new-draft-version
	 */
	public function translateNodes(array $nodes, array $lookup): array {
		foreach ($nodes as $position => $node) {
			if (is_array($node) === false || is_array($node['config'] ?? null) === false) {
				continue;
			}

			foreach (self::REFERENCE_KEYS as $key => $type) {
				$reference = ($node['config'][$key] ?? null);
				if (is_scalar($reference) === true && isset($lookup[$type][(string)$reference]) === true) {
					$node['config'][$key] = $lookup[$type][(string)$reference];
				}
			}

			$nodes[$position] = $node;
		}

		return $this->fillRunAs(nodes: $nodes);
	}//end translateNodes()

	/**
	 * The nodes with an empty `runAs` set to the user importing, so the flow can be published.
	 *
	 * A package ships `runAs` empty to stay instance-neutral, and OpenRegister
	 * refuses to publish a trigger without one. The importing administrator is
	 * the default (decision 27 Dec 2026, integriq#5461). A `runAs` the package
	 * already names is never replaced, and an import with no signed-in user
	 * (a command line import) leaves it empty for the administrator to set.
	 *
	 * @param array<int, mixed> $nodes The flow's nodes.
	 *
	 * @return array<int, mixed>
	 *
	 * @spec openspec/changes/flows-run-as-importing-admin/specs/configuration-export-import/spec.md
	 */
	public function fillRunAs(array $nodes): array {
		$uid = $this->importingUid();
		if ($uid === '') {
			return $nodes;
		}

		foreach ($nodes as $position => $node) {
			if (self::hasEmptyRunAs(node: $node) === true) {
				$node['config']['runAs'] = $uid;
				$nodes[$position]        = $node;
			}
		}

		return $nodes;
	}//end fillRunAs()

	/**
	 * Whether a node declares a `runAs` and leaves it empty.
	 *
	 * @param mixed $node A flow node.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/flows-run-as-importing-admin/specs/configuration-export-import/spec.md
	 */
	private static function hasEmptyRunAs(mixed $node): bool {
		if (is_array($node) === false || is_array($node['config'] ?? null) === false) {
			return false;
		}

		return array_key_exists('runAs', $node['config']) === true && trim((string)$node['config']['runAs']) === '';
	}//end hasEmptyRunAs()

	/**
	 * The user id of the signed-in importer, or '' when no one is signed in.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/flows-run-as-importing-admin/specs/configuration-export-import/spec.md
	 */
	private function importingUid(): string {
		$user = $this->userSession?->getUser();
		if ($user === null) {
			return '';
		}

		return trim($user->getUID());
	}//end importingUid()

	/**
	 * OpenRegister's flow portability, or null when OpenRegister (or a version with it) is not installed.
	 *
	 * @return object|null
	 */
	private function portability(): ?object {
		try {
			$service = $this->container->get(self::PORTABILITY_CLASS);
		} catch (Throwable) {
			return null;
		}

		if (is_object($service) === false) {
			return null;
		}

		return $service;
	}//end portability()
}//end class
