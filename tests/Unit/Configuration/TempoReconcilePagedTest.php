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

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * The Tempo reconcile holds one page of time entries at a time, whatever the number of entries.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
 */
final class TempoReconcilePagedTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	/**
	 * A JSON file of the package.
	 *
	 * @param string $path The path inside the package.
	 *
	 * @return array The decoded file.
	 */
	private function package(string $path): array {
		return json_decode((string)file_get_contents(self::PACKAGE . '/' . $path), true, 512, JSON_THROW_ON_ERROR);
	}//end package()

	/**
	 * The repeat step that pages the time entries.
	 *
	 * @return array The step.
	 */
	private function pages(): array {
		foreach ($this->package('flows/tempo-reconcile.json')['nodes'] as $node) {
			if ($node['type'] === 'openregister.iterate') {
				return $node;
			}
		}

		$this->fail('tempo-reconcile has no repeat step.');
	}//end pages()

	/**
	 * The body steps of the repeat step, by id.
	 *
	 * @return array<string, array> The steps.
	 */
	private function body(): array {
		return array_column($this->pages()['config']['body'], null, 'id');
	}//end body()

	/**
	 * No step reads every worklog or every time entry into one run.
	 *
	 * @return void
	 */
	public function testNothingReadsTheWholeSet(): void {
		$types = array_column($this->package('flows/tempo-reconcile.json')['nodes'], 'type');

		$this->assertNotContains('openconnector.source-paginate', $types);
		$this->assertNotContains('openregister.anti-join', $types);
		$this->assertNotContains('openregister.object-read', $types, 'Entries are read only inside the repeat step, a page at a time.');
	}//end testNothingReadsTheWholeSet()

	/**
	 * The migrated entries are read a page of at most 100 per pass.
	 *
	 * @return void
	 */
	public function testEntriesAreReadOnePageAPass(): void {
		$source = $this->pages()['config']['source'];

		$this->assertSame('openregister.object-read', $source['type']);
		$this->assertTrue($source['config']['paged']);
		$this->assertFalse($source['config']['fanOut']);
		$this->assertLessThanOrEqual(100, $source['config']['limit']);
		$this->assertSame(['origin' => 'migration'], $source['config']['filters']);
		$this->assertSame('index', $this->pages()['config']['paging']);
		$this->assertSame('fail', $this->pages()['config']['onLimit']);
	}//end testEntriesAreReadOnePageAPass()

	/**
	 * Each page asks Tempo once, by worklog id, stops the run on a failed ask, and skips a page with nothing to ask.
	 *
	 * @return void
	 */
	public function testEachPageAsksTempoOnce(): void {
		$body  = $this->body();
		$order = array_keys($body);

		$this->assertSame('tempo-cloud', $body['page-held']['config']['source']);
		$this->assertSame('/worklogs/tempo-to-jira', $body['page-held']['config']['endpoint']);
		$this->assertSame('POST', $body['page-held']['config']['method']);
		$this->assertSame('stop', $body['page-held']['config']['onError']);
		$this->assertLessThan(array_search('page-held', $order, true), array_search('page-has-refs', $order, true));
		$this->assertLessThan(array_search('each-entry', $order, true), array_search('page-held', $order, true));
	}//end testEachPageAsksTempoOnce()

	/**
	 * Only changed entries are written, and only their source status.
	 *
	 * @return void
	 */
	public function testOnlyChangedEntriesAreMarked(): void {
		$body  = $this->body();
		$order = array_keys($body);
		$mark  = $body['mark'];

		$this->assertSame('openregister.object-write', $mark['type']);
		$this->assertSame('update', $mark['config']['operation']);
		$this->assertFalse($mark['config']['replace']);
		$this->assertSame('mark', $mark['config']['payloadFrom']);
		$this->assertSame(['sourceStatus'], array_keys($this->package('mappings/tempo-time-entry-mark.json')['mapping']));
		$this->assertLessThan(array_search('mark', $order, true), array_search('changed', $order, true));
	}//end testOnlyChangedEntriesAreMarked()

	/**
	 * The import writes the worklog id every entry is asked about by.
	 *
	 * @return void
	 */
	public function testTheImportWritesTheWorklogId(): void {
		$mapping = $this->package('mappings/tempo-worklog-to-time-entry.json');

		$this->assertSame("{{ worklog.tempoWorklogId ?? '' }}", $mapping['mapping']['sourceRef']);
	}//end testTheImportWritesTheWorklogId()

	/**
	 * 50,000 synthetic entries: bounded passes of one page, gone ones marked, present ones untouched.
	 *
	 * Every seventh worklog is gone from Tempo; every eleventh entry was marked gone before and is
	 * held again; every thirteenth entry has no worklog id yet. The repeat step is played as the
	 * engine plays it: the read at `pass * limit`, the page ask, one Tempo answer, then each entry.
	 *
	 * @return void
	 */
	public function testFiftyThousandEntriesAreReconciledAPageAtATime(): void {
		$service = OpenRegisterMappingEngine::mappingService($this);
		$entries = $this->syntheticEntries(count: 50000);
		$limit   = $this->pages()['config']['source']['config']['limit'];
		$tally   = ['passes' => 0, 'asks' => 0, 'largest' => 0, 'written' => []];

		for ($pass = 0; $pass < $this->pages()['config']['maxIterations']; $pass++) {
			$page = array_slice($entries, $pass * $limit, $limit);
			if ($page === []) {
				break;
			}

			$tally['passes']++;
			$tally['largest'] = max($tally['largest'], count($page));
			$this->reconcilePage(service: $service, page: $page, tally: $tally);
		}

		$this->assertSame(500, $tally['passes']);
		$this->assertSame(100, $tally['largest']);
		$this->assertSame(500, $tally['asks']);
		$this->assertSame($this->expectedWrites(entries: $entries), $tally['written']);
	}//end testFiftyThousandEntriesAreReconciledAPageAtATime()

	/**
	 * One pass of the repeat step: ask Tempo about the page, then decide per entry.
	 *
	 * @param MappingService $service The mapping engine.
	 * @param array          $page    The entries of this pass.
	 * @param array          $tally   The counts, updated in place.
	 *
	 * @return void
	 */
	private function reconcilePage(MappingService $service, array $page, array &$tally): void {
		$ask = $service->executeMapping($this->recipe(slug: 'tempo-reconcile-page-ask'), ['entries' => $page]);
		if ($ask['refCount'] <= 0) {
			return;
		}

		$tally['asks']++;
		$this->assertLessThanOrEqual(100, count($ask['ask']['tempoWorklogIds']));
		$held = ['body' => $this->tempoAnswer(ids: $ask['ask']['tempoWorklogIds'])];
		foreach ($page as $entry) {
			$check = $service->executeMapping($this->recipe(slug: 'tempo-time-entry-held'), ['entry' => $entry, 'held' => $held]);
			if ($check['changed'] === true) {
				$mark = $service->executeMapping($this->recipe(slug: 'tempo-time-entry-mark'), ['check' => $check]);
				$tally['written'][$check['entryUuid']] = $mark;
			}
		}
	}//end reconcilePage()

	/**
	 * A package mapping in the shape executeMapping() takes.
	 *
	 * @param string $slug The mapping slug.
	 *
	 * @return array The recipe.
	 */
	private function recipe(string $slug): array {
		static $recipes = [];

		return $recipes[$slug] ??= $this->package('mappings/' . $slug . '.json');
	}//end recipe()

	/**
	 * Tempo's answer to an id lookup: the asked worklogs it still holds.
	 *
	 * @param array $ids The asked Tempo worklog ids.
	 *
	 * @return array The answer body.
	 */
	private function tempoAnswer(array $ids): array {
		$held = array_values(array_filter($ids, static fn (int $id): bool => $id % 7 !== 0));

		return [
			'count'   => count($held),
			'results' => array_map(static fn (int $id): array => ['tempoWorklogId' => $id, 'jiraWorklogId' => $id + 900000], $held),
		];
	}//end tempoAnswer()

	/**
	 * Synthetic stored time entries.
	 *
	 * @param int $count How many.
	 *
	 * @return array The entries.
	 */
	private function syntheticEntries(int $count): array {
		$entries = [];
		for ($id = 1; $id <= $count; $id++) {
			$entries[] = [
				'uuid'         => sprintf('00000000-0000-4000-8000-%012d', $id),
				'origin'       => 'migration',
				'hours'        => 1.5,
				'sourceRef'    => $id % 13 === 0 ? null : (string)$id,
				'sourceStatus' => $id % 11 === 0 ? 'removed-in-tempo' : 'active',
			];
		}

		return $entries;
	}//end syntheticEntries()

	/**
	 * The writes the reconcile must make, and no others.
	 *
	 * @param array $entries The stored entries.
	 *
	 * @return array<string, array> The patch per entry uuid.
	 */
	private function expectedWrites(array $entries): array {
		$writes = [];
		foreach ($entries as $entry) {
			$status = (int)$entry['sourceRef'] % 7 === 0 ? 'removed-in-tempo' : 'active';
			if ($entry['sourceRef'] !== null && $status !== $entry['sourceStatus']) {
				$writes[$entry['uuid']] = ['sourceStatus' => $status];
			}
		}

		return $writes;
	}//end expectedWrites()
}//end class
