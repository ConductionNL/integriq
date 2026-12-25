<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\Security\SecretRedactorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shipped configuration packages are complete, consistent and free of organisation values.
 *
 * Each package joins through the directory codec the import uses. Every flow step names a
 * node type the engines know, every edge joins two steps of its flow, a step with more than
 * one incoming edge is a merge, and every mapping, synchronization, source and sub-flow a
 * step names ships in the same package. No organisation value (a case type uuid, a custom
 * field id, a Tempo account) is in a package: those belong in an organisation overlay.
 *
 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-the-packages-ship-complete-and-without-organisation-values-req-jts-034
 */
final class ConfigurationPackagesTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../configurations/';

	/**
	 * The node types the packages may use: OpenRegister's flow nodes, integriq's, and the dossiq status step
	 * that moves a case the github-issues package syncs (`dossiq.setStatus`, REQ-ITS-033).
	 *
	 * @var list<string>
	 */
	private const NODE_TYPES = [
		'openregister.trigger-schedule', 'openregister.trigger-manual', 'openregister.trigger-webhook', 'openregister.trigger-object',
		'openregister.sub-flow', 'openregister.explode', 'openregister.set-fields', 'openregister.filter', 'openregister.route',
		'openregister.object-read', 'openregister.object-write', 'openregister.flow-state', 'openregister.end', 'openregister.merge',
		'openregister.batch', 'openregister.aggregate', 'openregister.anti-join', 'openregister.object-note', 'openregister.object-follow',
		'openregister.iterate', 'openregister.join',
		'openconnector.source-paginate', 'openconnector.source-call', 'openconnector.source-probe', 'openconnector.apply-mapping',
		'openconnector.contract', 'openconnector.contract-commit', 'openconnector.contract-sweep',
		'openconnector.fetch-file',
		'integriq.content-scrub', 'integriq.contract-merge', 'integriq.source-webhook-ensure',
		'dossiq.setStatus',
	];

	/**
	 * Values an organisation sets in its overlay, never in a package.
	 *
	 * @var list<string>
	 */
	private const ORGANISATION_PATTERNS = [
		'uuid'         => '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/',
		'custom field' => '/customfield_[0-9]+|cf\[[0-9]+\]/',
		'Tempo account attribute' => '/_Acount_|_WBSO_/',
	];

	/**
	 * The packages.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function packages(): array {
		return ['atlassian-jira-tempo' => ['atlassian-jira-tempo'], 'github-issues' => ['github-issues']];
	}//end packages()

	/**
	 * The package joined by the codec, as the import reads it.
	 *
	 * @param string $package The package directory.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function joined(string $package): array {
		$files = [];
		$root  = self::ROOT . $package . '/';
		foreach (array_merge([$root . ConfigurationDirectoryCodec::INDEX_FILE], glob($root . '*/*.json')) as $path) {
			$files[substr($path, strlen($root))] = (string)file_get_contents($path);
		}

		$codec = new ConfigurationDirectoryCodec(sensitiveFields: $this->createMock(SecretRedactorInterface::class));

		return $codec->join(files: $files)['components'];
	}//end joined()

	/**
	 * Every file of the package directory is listed in the index, and the index joins.
	 *
	 * @param string $package The package.
	 *
	 * @return void
	 */
	#[DataProvider('packages')]
	public function testIndexListsEveryFile(string $package): void {
		$root   = self::ROOT . $package . '/';
		$index  = json_decode((string)file_get_contents($root . ConfigurationDirectoryCodec::INDEX_FILE), true, 512, JSON_THROW_ON_ERROR);
		$listed = array_merge(...array_values($index['files']));
		$onDisk = array_map(static fn (string $path): string => substr($path, strlen($root)), glob($root . '*/*.json'));
		sort($listed);
		sort($onDisk);

		$this->assertSame($package, $index['configuration']);
		$this->assertSame($onDisk, $listed);
		$this->assertNotEmpty($this->joined(package: $package)['flows']);
	}//end testIndexListsEveryFile()

	/**
	 * Every flow is a well-formed graph of known steps whose references ship with it.
	 *
	 * @param string $package The package.
	 *
	 * @return void
	 */
	#[DataProvider('packages')]
	public function testFlowsAreCompleteGraphs(string $package): void {
		$components = $this->joined(package: $package);
		$known      = [
			'mapping'         => array_keys($components['mappings']),
			'synchronization' => array_keys($components['synchronizations']),
			'source'          => array_merge(array_keys($components['sources']), ['github-app']),
			'flow'            => array_keys($components['flows']),
			'rule'            => array_keys($components['rules'] ?? []),
		];
		foreach ($components['flows'] as $slug => $flow) {
			$this->assertSame($slug, $flow['name'], 'A flow is imported by app and name, so its name is its slug.');
			$this->assertFalse($flow['enabled'], $slug . ' ships disabled.');
			$ids = array_column($flow['nodes'], 'id');
			$this->assertSame(array_unique($ids), $ids, $slug . ' has duplicate step ids.');

			$incoming = [];
			foreach ($flow['edges'] as $edge) {
				$this->assertContains($edge['from'], $ids, $slug . ': edge ' . $edge['id']);
				$this->assertContains($edge['to'], $ids, $slug . ': edge ' . $edge['id']);
				$incoming[$edge['to']] = (($incoming[$edge['to']] ?? 0) + 1);
			}

			foreach ($flow['nodes'] as $node) {
				$where = $slug . '.' . $node['id'];
				$this->assertContains($node['type'], self::NODE_TYPES, $where);
				if (($incoming[$node['id']] ?? 0) > 1) {
					$this->assertContains($node['type'], ['openregister.merge', 'openregister.join'], $where . ' joins branches; only a merge or join step may.');
				}

				$this->assertReferences(config: $node['config'], known: $known, where: $where);
				if ($node['type'] === 'openregister.iterate') {
					$this->assertNestedSteps(config: $node['config'], known: $known, where: $where);
				}
			}
		}//end foreach
	}//end testFlowsAreCompleteGraphs()

	/**
	 * A step's references to mappings, synchronizations, sources and sub-flows resolve in the package.
	 *
	 * @param array<string, mixed>        $config The step configuration.
	 * @param array<string, list<string>> $known  The package's slugs per kind.
	 * @param string                      $where  The step, for the message.
	 *
	 * @return void
	 */
	/**
	 * The steps a repeat step runs (its page source and its body) use known node types and references.
	 *
	 * @param array  $config The repeat step's configuration.
	 * @param array  $known  The package's components by kind.
	 * @param string $where  The step, for the failure message.
	 *
	 * @return void
	 */
	private function assertNestedSteps(array $config, array $known, string $where): void {
		$steps = array_merge(isset($config['source']) === true ? [$config['source']] : [], (array)($config['body'] ?? []));
		foreach ($steps as $step) {
			$this->assertContains($step['type'], self::NODE_TYPES, $where . '.' . ($step['id'] ?? '?'));
			$this->assertReferences(config: (array)($step['config'] ?? []), known: $known, where: $where . '.' . ($step['id'] ?? '?'));
		}
	}//end assertNestedSteps()

	private function assertReferences(array $config, array $known, string $where): void {
		foreach (['mapping' => 'mapping', 'synchronization' => 'synchronization', 'source' => 'source', 'flow' => 'flow', 'rule' => 'rule'] as $key => $kind) {
			$reference = ($config[$key] ?? null);
			if (is_string($reference) === false || $reference === '' || str_contains($reference, '{{') === true) {
				continue;
			}

			$this->assertContains($reference, $known[$kind], $where . ' names ' . $kind . ' ' . $reference);
		}
	}//end assertReferences()

	/**
	 * Every synchronization names a source and a mapping of its package.
	 *
	 * @param string $package The package.
	 *
	 * @return void
	 */
	#[DataProvider('packages')]
	public function testSynchronizationsResolve(string $package): void {
		$components = $this->joined(package: $package);
		foreach ($components['synchronizations'] as $slug => $synchronization) {
			$this->assertArrayHasKey($synchronization['sourceId'], $components['sources'], $slug);
			$mapping = (string)($synchronization['sourceTargetMapping'] ?? '');
			if ($mapping !== '') {
				$this->assertArrayHasKey($mapping, $components['mappings'], $slug);
			}
		}
	}//end testSynchronizationsResolve()

	/**
	 * No package file holds a value only one organisation has.
	 *
	 * @param string $package The package.
	 *
	 * @return void
	 */
	#[DataProvider('packages')]
	public function testNoOrganisationValues(string $package): void {
		foreach (glob(self::ROOT . $package . '/*/*.json') as $path) {
			$content = (string)file_get_contents($path);
			foreach (self::ORGANISATION_PATTERNS as $what => $pattern) {
				$this->assertDoesNotMatchRegularExpression($pattern, $content, basename($path) . ' holds a ' . $what . '; it belongs in an overlay.');
			}
		}
	}//end testNoOrganisationValues()

	/**
	 * Every mapping value is text or a list of casts, never a nested array OpenRegister's engine cannot look up.
	 *
	 * @param string $package The package.
	 *
	 * @return void
	 */
	#[DataProvider('packages')]
	public function testMappingValuesAreText(string $package): void {
		foreach ($this->joined(package: $package)['mappings'] as $slug => $mapping) {
			foreach ($mapping['mapping'] as $key => $value) {
				$this->assertIsString($value, $slug . '.' . $key);
			}
		}
	}//end testMappingValuesAreText()

	/**
	 * Branches that share their tail meet at one join step instead of carrying the tail twice:
	 * the approved and the scrubbed case in github-case-publish, the embedded and the fetched
	 * comments in jira-issue-children.
	 *
	 * @return void
	 */
	public function testSharedTailsMeetAtAJoinStep(): void {
		$joins = [
			'github-issues/flows/github-case-publish.json'         => ['publish-join', ['approved-pick', 'blocked-route'], 'contract'],
			'atlassian-jira-tempo/flows/jira-issue-children.json' => ['notes-join', ['embedded', 'fetched'], 'note-map'],
		];
		foreach ($joins as $flow => [$join, $from, $to]) {
			self::assertSame('openregister.join', array_column(self::flowFile(path: $flow)['nodes'], 'type', 'id')[$join] ?? null, $flow);
			$edges = self::flowFile(path: $flow)['edges'];
			$into  = array_values(array_map(static fn (array $edge): string => $edge['from'], array_filter($edges, static fn (array $edge): bool => $edge['to'] === $join)));
			sort($into);
			self::assertSame($from, $into, $flow.': both branches reach the join');
			$out = array_values(array_filter($edges, static fn (array $edge): bool => $edge['from'] === $join));
			self::assertSame([$to], array_column($out, 'to'), $flow.': the shared tail starts after the join');
		}

		$ids = array_column(self::flowFile(path: 'github-issues/flows/github-case-publish.json')['nodes'], 'id');
		self::assertSame([], array_values(array_filter($ids, static fn (string $id): bool => str_starts_with($id, 'approved-') === true && $id !== 'approved-route' && $id !== 'approved-pick')));
	}//end testSharedTailsMeetAtAJoinStep()

	/**
	 * A package flow file, decoded.
	 *
	 * @param string $path The path under configurations/.
	 *
	 * @return array<string, mixed>
	 */
	private static function flowFile(string $path): array {
		return json_decode((string) file_get_contents(__DIR__.'/../../../configurations/'.$path), true, 512, JSON_THROW_ON_ERROR);
	}//end flowFile()
}//end class
