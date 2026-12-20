<?php

/**
 * Edge cases of the issue-tracker sync: odd API answers, odd configuration, odd case rows.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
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

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\Integriq\Service\IssueTrackerSync\GitHubApiPager;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueAdapter;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\OpenRegisterIssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\RequestBudget;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteWriterInterface;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;

/**
 * Edge cases of the issue-tracker sync.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class IssueTrackerSyncEdgesTest extends TestCase {
	/**
	 * An HTTP client that answers every request with the given responses, in order.
	 *
	 * @param list<Response> $responses The answers.
	 *
	 * @return ClientInterface The client.
	 */
	private function client(array $responses): ClientInterface {
		$client = $this->createMock(originalClassName: ClientInterface::class);
		$client->method('request')->willReturnOnConsecutiveCalls(...$responses);

		return $client;
	}//end client()

	/**
	 * A pager on the public API origin.
	 *
	 * @param list<Response> $responses The answers.
	 *
	 * @return GitHubApiPager The pager.
	 */
	private function pager(array $responses): GitHubApiPager {
		return new GitHubApiPager(client: $this->client(responses: $responses), tokenProvider: static fn (): string => 'installation-token', apiBase: 'https://api.github.com');
	}//end pager()

	/**
	 * An empty body and a JSON scalar both read as an empty page.
	 *
	 * @return void
	 */
	public function testAnEmptyOrScalarBodyIsAnEmptyPage(): void {
		$pager = $this->pager(responses: [new Response(status: 204, body: ''), new Response(status: 200, body: '42')]);

		$this->assertSame(expected: [[], null], actual: $pager->getPage(url: 'https://api.github.com/repos/example-org/example-repo/issues'));
		$this->assertSame(expected: [[], null], actual: $pager->getPage(url: 'https://api.github.com/repos/example-org/example-repo/issues'));
	}//end testAnEmptyOrScalarBodyIsAnEmptyPage()

	/**
	 * A next link with credentials in it, or over plain http, is not followed.
	 *
	 * @return void
	 */
	public function testANextLinkWithCredentialsOrPlainHttpIsNotFollowed(): void {
		$pager = $this->pager(
			responses: [
				new Response(status: 200, headers: ['Link' => '<https://user:secret@api.github.com/repos/example-org/example-repo/issues?page=2>; rel="next"'], body: '[]'),
				new Response(status: 200, headers: ['Link' => '<http://api.github.com/repos/example-org/example-repo/issues?page=2>; rel="next"'], body: '[]'),
			]
		);

		$this->assertNull(actual: $pager->getPage(url: 'https://api.github.com/repos/example-org/example-repo/issues')[1]);
		$this->assertNull(actual: $pager->getPage(url: 'https://api.github.com/repos/example-org/example-repo/issues')[1]);
	}//end testANextLinkWithCredentialsOrPlainHttpIsNotFollowed()

	/**
	 * The adapter reads one issue by number.
	 *
	 * @return void
	 */
	public function testTheAdapterReadsOneIssue(): void {
		$rows    = json_decode(json: (string) file_get_contents(filename: __DIR__.'/../../../fixtures/github-issues/list-page-2.json'), associative: true);
		$adapter = new GitHubIssueAdapter(
			client: $this->client(responses: [new Response(status: 200, body: (string) json_encode(value: $rows[0]))]),
			tokenProvider: static fn (): string => 'installation-token',
			budget: new RequestBudget()
		);

		$issue = $adapter->get(repository: 'example-org/example-repo', number: 44);

		$this->assertSame(expected: 44, actual: $issue->number);
		$this->assertSame(expected: 'example-org/example-repo', actual: $issue->repository);
	}//end testTheAdapterReadsOneIssue()

	/**
	 * A delivery whose JSON is a scalar is refused.
	 *
	 * @return void
	 */
	public function testADeliveryThatIsAJsonScalarIsRefused(): void {
		$adapter = new GitHubIssueAdapter(client: $this->client(responses: []), tokenProvider: static fn (): string => 'installation-token');

		$this->expectException(exception: InvalidArgumentException::class);
		$adapter->parseEvent(headers: ['X-GitHub-Event' => 'issues'], body: '"just text"');
	}//end testADeliveryThatIsAJsonScalarIsRefused()

	/**
	 * A repository list that is not a list, a numeric map key and a blank map key are left out.
	 *
	 * @return void
	 */
	public function testUnusableConfigurationValuesAreLeftOut(): void {
		$config = IssueSyncConfig::fromArray(data: ['repositories' => 'example-org/example-repo', 'labelCaseTypes' => ['bug', '  ' => 'x', 'Ready' => 'type-1']]);

		$this->assertSame(expected: [], actual: $config->repositories);
		$this->assertSame(expected: ['ready' => 'type-1'], actual: $config->labelCaseTypes);
	}//end testUnusableConfigurationValuesAreLeftOut()

	/**
	 * A budget that never saw a low answer is not paused.
	 *
	 * @return void
	 */
	public function testANewBudgetIsNotPaused(): void {
		$this->assertSame(expected: 0, actual: (new RequestBudget())->pausedUntil());
	}//end testANewBudgetIsNotPaused()

	/**
	 * The case store reads a case's reference, and null for a missing case or a reference that is not text.
	 *
	 * @return void
	 */
	public function testTheCaseStoreReadsACasesReference(): void {
		$withReference = new ObjectEntity();
		$withReference->setObject(['externalReference' => 'github:example-org/example-repo#42']);
		$withoutText = new ObjectEntity();
		$withoutText->setObject(['externalReference' => ['not', 'text']]);
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturnOnConsecutiveCalls($withReference, null, $withoutText);
		$store = new OpenRegisterIssueCaseStore(objectService: $objects, notes: $this->createMock(originalClassName: NoteWriterInterface::class));

		$this->assertSame(expected: 'github:example-org/example-repo#42', actual: $store->referenceOf(caseId: 'uuid-42'));
		$this->assertNull(actual: $store->referenceOf(caseId: 'uuid-gone'));
		$this->assertNull(actual: $store->referenceOf(caseId: 'uuid-odd'));
	}//end testTheCaseStoreReadsACasesReference()
}//end class
