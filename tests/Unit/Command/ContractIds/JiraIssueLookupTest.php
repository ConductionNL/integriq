<?php

/**
 * Unit tests for JiraIssueLookup: the id and site of an issue by its key.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\ContractIds;

use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Command\ContractIds\JiraIssueLookup;
use OCA\Integriq\Service\SourceWebhook\SourceRequests;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * One read of the issue on the jira-cloud source; nothing without the source, a key or an answer.
 *
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */
final class JiraIssueLookupTest extends TestCase {

	/**
	 * Jira's answer gives the id and the site; a refused read gives nothing.
	 *
	 * @return void
	 */
	public function testTheIssueGivesItsIdAndSite(): void {
		$source      = $this->createMock(ObjectEntity::class);
		$connections = $this->createMock(ConnectionStoreInterface::class);
		$connections->expects($this->once())->method('findSourceBySlug')->with('jira-cloud')->willReturn($source);
		$requests = $this->createMock(SourceRequests::class);
		$requests->method('send')->willReturnCallback(
			static fn (ObjectEntity $src, array $request): array => match ($request['path']) {
				'/rest/api/3/issue/AQ-7?fields=id' => ['status' => 200, 'body' => ['id' => '10042', 'key' => 'AQ-7', 'self' => 'https://example.atlassian.net/rest/api/3/issue/10042'], 'error' => ''],
				default => ['status' => 404, 'body' => ['errorMessages' => ['Issue does not exist']], 'error' => 'The source answered HTTP 404.'],
			}
		);
		$lookup = new JiraIssueLookup(connections: $connections, requests: $requests);

		$this->assertSame(['id' => '10042', 'site' => 'https://example.atlassian.net'], $lookup->find(key: 'AQ-7'));
		$this->assertNull($lookup->find(key: 'AQ-8'));
		$this->assertNull($lookup->find(key: 'not a key/../x'));
	}//end testTheIssueGivesItsIdAndSite()

	/**
	 * Without the source nothing is asked.
	 *
	 * @return void
	 */
	public function testWithoutTheSourceNothingIsAsked(): void {
		$connections = $this->createMock(ConnectionStoreInterface::class);
		$connections->method('findSourceBySlug')->willReturn(null);
		$requests = $this->createMock(SourceRequests::class);
		$requests->expects($this->never())->method('send');

		$this->assertNull((new JiraIssueLookup(connections: $connections, requests: $requests))->find(key: 'AQ-7'));
		$this->assertSame('', JiraIssueLookup::siteOf(self: 'not an address'));
	}//end testWithoutTheSourceNothingIsAsked()
}//end class
