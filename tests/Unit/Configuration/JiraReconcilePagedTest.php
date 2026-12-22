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

use PHPUnit\Framework\TestCase;

/**
 * The Jira reconcile holds one page of cases at a time, whatever the number of cases.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
 */
final class JiraReconcilePagedTest extends TestCase {

	private const FLOW = __DIR__ . '/../../../configurations/atlassian-jira-tempo/flows/jira-reconcile.json';

	/**
	 * The flow as shipped.
	 *
	 * @return array The flow.
	 */
	private function flow(): array {
		return json_decode((string)file_get_contents(self::FLOW), true, 512, JSON_THROW_ON_ERROR);
	}//end flow()

	/**
	 * The repeat step that pages the cases.
	 *
	 * @return array The step.
	 */
	private function pages(): array {
		foreach ($this->flow()['nodes'] as $node) {
			if ($node['type'] === 'openregister.iterate') {
				return $node;
			}
		}

		$this->fail('jira-reconcile has no repeat step.');
	}//end pages()

	/**
	 * No step reads every issue or every case into one run.
	 *
	 * @return void
	 */
	public function testNothingReadsTheWholeSet(): void {
		$types = array_column($this->flow()['nodes'], 'type');

		$this->assertNotContains('openconnector.source-paginate', $types);
		$this->assertNotContains('openregister.anti-join', $types);
		$this->assertNotContains('openregister.object-read', $types, 'Cases are read only inside the repeat step, a page at a time.');
	}//end testNothingReadsTheWholeSet()

	/**
	 * The cases are read a page of at most 100 per pass: the bulk fetch's own maximum.
	 *
	 * @return void
	 */
	public function testCasesAreReadOnePageAPass(): void {
		$source = $this->pages()['config']['source'];

		$this->assertSame('openregister.object-read', $source['type']);
		$this->assertTrue($source['config']['paged']);
		$this->assertFalse($source['config']['fanOut']);
		$this->assertLessThanOrEqual(100, $source['config']['limit']);
		$this->assertSame('index', $this->pages()['config']['paging']);
	}//end testCasesAreReadOnePageAPass()

	/**
	 * Each page asks Jira once, stops the run on a failed ask, and skips a page with nothing to ask.
	 *
	 * @return void
	 */
	public function testEachPageAsksJiraOnce(): void {
		$body = array_column($this->pages()['config']['body'], null, 'id');

		$this->assertSame('/rest/api/3/issue/bulkfetch', $body['page-held']['config']['endpoint']);
		$this->assertSame('stop', $body['page-held']['config']['onError']);
		$order = array_keys($body);
		$this->assertLessThan(array_search('page-held', $order, true), array_search('page-has-keys', $order, true));
		$this->assertLessThan(array_search('each-case', $order, true), array_search('page-held', $order, true));
	}//end testEachPageAsksJiraOnce()

	/**
	 * Only gone, not yet marked cases are written, and only their tracker status.
	 *
	 * @return void
	 */
	public function testOnlyGoneCasesAreMarked(): void {
		$body = $this->pages()['config']['body'];
		$ids  = array_column($body, 'id');
		$mark = end($body);

		$this->assertSame('openregister.object-write', $mark['type']);
		$this->assertFalse($mark['config']['replace']);
		$this->assertSame('removal', $mark['config']['payloadFrom']);
		$this->assertLessThan(array_search('mark', $ids, true), array_search('gone', $ids, true));
		$this->assertLessThan(array_search('mark', $ids, true), array_search('not-marked', $ids, true));
	}//end testOnlyGoneCasesAreMarked()
}//end class
