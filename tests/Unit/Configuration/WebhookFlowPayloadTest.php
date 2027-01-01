<?php

/**
 * Runs the routing and mapping of the shipped webhook flows on the deliveries Jira, Tempo and GitHub send.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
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

namespace OCA\Integriq\Tests\Unit\Configuration;

use JWadhams\JsonLogic;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A webhook trigger makes the delivery's JSON the run's item and puts the request (method, path,
 * query, headers, body) at `context.request`. The fixtures in tests/fixtures/webhooks have the
 * shape of real deliveries (recorded 22 Dec 2026) with every value replaced.
 *
 * @spec openspec/changes/fix-webhook-flows-payload-shape/specs/source-webhooks/spec.md#requirement-a-webhook-flow-reads-the-delivery-at-the-items-root
 */
final class WebhookFlowPayloadTest extends TestCase {
	private const CONFIGURATIONS = __DIR__ . '/../../../configurations';

	private const FIXTURES = __DIR__ . '/../../fixtures/webhooks';

	/**
	 * The mapping engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the mapping engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * A JSON file.
	 *
	 * @param string $path The path.
	 *
	 * @return array<string, mixed>
	 */
	private static function json(string $path): array {
		return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end json()

	/**
	 * One node's config of a shipped flow.
	 *
	 * @param string $flow The flow file, relative to configurations/.
	 * @param string $node The node id.
	 *
	 * @return array<string, mixed>
	 */
	private static function config(string $flow, string $node): array {
		foreach (self::json(self::CONFIGURATIONS . '/' . $flow)['nodes'] as $candidate) {
			if ($candidate['id'] === $node) {
				return $candidate['config'];
			}
		}

		self::fail('No node ' . $node . ' in ' . $flow);
	}//end config()

	/**
	 * The expression document a route or filter step evaluates: the item as `json`, the run context as `context`.
	 *
	 * @param array<string, mixed>  $item    The item.
	 * @param array<string, string> $headers The request headers, lower-cased.
	 *
	 * @return array<string, mixed>
	 */
	private static function document(array $item, array $headers = []): array {
		return ['json' => $item, 'context' => ['request' => ['method' => 'POST', 'headers' => $headers, 'body' => $item]]];
	}//end document()

	/**
	 * The outputs of a route step the item goes to.
	 *
	 * @param array<string, mixed> $route    The route config.
	 * @param array<string, mixed> $document The expression document.
	 *
	 * @return list<string>
	 */
	private static function routed(array $route, array $document): array {
		$outputs = [];
		foreach ($route['rules'] as $rule) {
			if (JsonLogic::truthy(JsonLogic::apply($rule['condition'], $document)) === true) {
				$outputs[] = $rule['output'];
			}
		}

		if ($outputs === [] && isset($route['default']) === true) {
			$outputs[] = $route['default'];
		}

		return $outputs;
	}//end routed()

	/**
	 * A step template with its `{{path}}` placeholders filled from the item.
	 *
	 * @param string               $template The template.
	 * @param array<string, mixed> $item     The item.
	 *
	 * @return string
	 */
	private static function render(string $template, array $item): string {
		return (string) preg_replace_callback(
			'/\{\{\s*([A-Za-z0-9_.]+)\s*\}\}/',
			static function (array $match) use ($item): string {
				$value = $item;
				foreach (explode('.', $match[1]) as $segment) {
					$value = (is_array($value) === true) ? ($value[$segment] ?? '') : '';
				}

				return (string) $value;
			},
			$template
		);
	}//end render()

	/**
	 * Each Jira event, and where jira-webhook routes it.
	 *
	 * @return array<string, array{string, list<string>}>
	 */
	public static function jiraEvents(): array {
		return [
			'an issue update reads the issue back' => ['jira-issue-updated.json', ['issue-read']],
			'a comment reads its issue back'       => ['jira-comment-created.json', ['issue-read']],
			'a deleted issue marks its case'       => ['jira-issue-deleted.json', ['deleted-uuid']],
			'a worklog ends the run'               => ['jira-worklog-updated.json', []],
			'a link ends the run'                  => ['jira-issuelink-created.json', []],
		];
	}//end jiraEvents()

	/**
	 * jira-webhook routes every event, and never builds a JQL with an empty id.
	 *
	 * @param string       $fixture  The delivery.
	 * @param list<string> $expected The outputs.
	 *
	 * @return void
	 */
	#[DataProvider('jiraEvents')]
	public function testJiraEventsAreRoutedOnTheDelivery(string $fixture, array $expected): void {
		$flow = 'atlassian-jira-tempo/flows/jira-webhook.json';
		$item = self::json(self::FIXTURES . '/' . $fixture);

		$this->assertSame($expected, self::routed(route: self::config(flow: $flow, node: 'event-route'), document: self::document(item: $item)));

		if ($expected === ['issue-read']) {
			$jql = self::render(template: self::config(flow: $flow, node: 'issue-read')['query']['jql'], item: $item);
			$this->assertSame('id = 10042', $jql);
		}
	}//end testJiraEventsAreRoutedOnTheDelivery()

	/**
	 * A deleted issue's case uuid comes from the delivery's issue id, the uuid the poll gives the case.
	 *
	 * @return void
	 */
	public function testADeletedIssueFindsItsCase(): void {
		$config = self::config(flow: 'atlassian-jira-tempo/flows/jira-webhook.json', node: 'deleted-uuid');
		$this->assertArrayNotHasKey('input', $config);

		$row = $this->engine->executeMapping(
			self::json(self::CONFIGURATIONS . '/atlassian-jira-tempo/mappings/jira-issue-listed.json'),
			self::json(self::FIXTURES . '/jira-issue-deleted.json')
		);
		$this->assertNotSame('', (string) ($row['caseUuid'] ?? ''));
	}//end testADeletedIssueFindsItsCase()

	/**
	 * After the read-back, the delivery's own fields are removed so the upsert sees the poll's item shape.
	 *
	 * @return void
	 */
	public function testTheJiraDeliveryIsTidiedBeforeTheUpsert(): void {
		$remove = self::config(flow: 'atlassian-jira-tempo/flows/jira-webhook.json', node: 'tidy')['remove'];
		foreach (array_keys(self::json(self::FIXTURES . '/jira-comment-created.json')) as $key) {
			if ($key !== 'issue') {
				$this->assertContains($key, $remove);
			}
		}

		$this->assertNotContains('issue', $remove);
	}//end testTheJiraDeliveryIsTidiedBeforeTheUpsert()

	/**
	 * The Jira registration leaves worklogs to Tempo's own webhook.
	 *
	 * @return void
	 */
	public function testTheJiraWebhookDoesNotSubscribeToWorklogs(): void {
		$source = self::json(self::CONFIGURATIONS . '/atlassian-jira-tempo/sources/jira-cloud.json');
		$events = $source['configuration']['webhook']['registration']['create']['body']['events'];

		$this->assertContains('comment_created', $events);
		$this->assertSame([], array_values(array_filter($events, static fn (string $event): bool => str_starts_with($event, 'worklog_'))));
	}//end testTheJiraWebhookDoesNotSubscribeToWorklogs()

	/**
	 * tempo-webhook reads back a created or updated worklog by its id and lets a deletion pass.
	 *
	 * @return void
	 */
	public function testTempoReadsBackAChangedWorklog(): void {
		$flow   = 'atlassian-jira-tempo/flows/tempo-webhook.json';
		$filter = self::config(flow: $flow, node: 'changed')['condition'];
		$item   = self::json(self::FIXTURES . '/tempo-worklog-updated.json');

		$this->assertTrue(JsonLogic::truthy(JsonLogic::apply($filter, self::document(item: $item))));
		$this->assertSame('/worklogs/9001', self::render(template: self::config(flow: $flow, node: 'worklog-read')['endpoint'], item: $item));
		$this->assertFalse(JsonLogic::truthy(JsonLogic::apply($filter, self::document(item: self::json(self::FIXTURES . '/tempo-worklog-deleted.json')))));
		$this->assertSame(['payload', 'eventType', 'eventId'], self::config(flow: $flow, node: 'tidy')['remove']);
	}//end testTempoReadsBackAChangedWorklog()

	/**
	 * Each GitHub event header, and where github-webhook routes it.
	 *
	 * @return array<string, array{string, string, list<string>}>
	 */
	public static function gitHubEvents(): array {
		return [
			'a comment becomes a note' => ['github-issue-comment.json', 'issue_comment', ['note-map']],
			'an issue edit'            => ['github-issues-edited.json', 'issues', ['issue-pick']],
			'a push is not handled'    => ['github-issues-edited.json', 'push', []],
		];
	}//end gitHubEvents()

	/**
	 * github-webhook routes on the X-GitHub-Event header, which is in the request, not in the item.
	 *
	 * @param string       $fixture  The delivery.
	 * @param string       $event    The X-GitHub-Event header.
	 * @param list<string> $expected The outputs.
	 *
	 * @return void
	 */
	#[DataProvider('gitHubEvents')]
	public function testGitHubEventsAreRoutedOnTheHeader(string $fixture, string $event, array $expected): void {
		$flow     = 'github-issues/flows/github-webhook.json';
		$item     = self::json(self::FIXTURES . '/' . $fixture);
		$document = self::document(item: $item, headers: ['x-github-event' => $event]);

		$this->assertSame($expected, self::routed(route: self::config(flow: $flow, node: 'event-route'), document: $document));

		$pick = self::config(flow: $flow, node: 'issue-pick')['compute'];
		$this->assertSame(900001, JsonLogic::apply($pick['issue'], $document)['id']);
		$this->assertSame('example-org/example-repo', JsonLogic::apply($pick['repositoryName'], $document));
	}//end testGitHubEventsAreRoutedOnTheHeader()

	/**
	 * A GitHub comment becomes one note keyed by the comment id, with its text; the link back travels beside the text.
	 *
	 * @return void
	 */
	public function testAGitHubCommentMapsToOneNote(): void {
		$item = self::json(self::FIXTURES . '/github-issue-comment.json') + ['settings' => ['userMap' => [], 'botLogins' => ['example-bot']]];
		$note = $this->engine->executeMapping(self::json(self::CONFIGURATIONS . '/github-issues/mappings/github-comment-to-note.json'), $item);

		$this->assertSame('700001', (string) $note['externalId']);
		$this->assertTrue($note['hasText']);
		$this->assertFalse($note['own']);
		$this->assertStringContainsString('An example comment', $note['message']);
		$this->assertStringNotContainsString('issuecomment-700001', $note['message']);
		$this->assertStringContainsString('issuecomment-700001', $note['url']);
	}//end testAGitHubCommentMapsToOneNote()

	/**
	 * The comment's own item survives the inbound sub-flow, so the case is read back and the note can be filed on it.
	 *
	 * The waited sub-flow hands back no item for a delivery without a poll batch, which left the note step
	 * with nothing to run on (integriq#5385).
	 *
	 * @return void
	 */
	public function testACommentReadsItsCaseBackAfterTheInboundSubFlow(): void {
		$flow = 'github-issues/flows/github-webhook.json';
		$this->assertTrue(self::config(flow: $flow, node: 'comment-inbound')['keepItems']);

		$edges = [];
		foreach (self::json(self::CONFIGURATIONS . '/' . $flow)['edges'] as $edge) {
			$edges[$edge['from']][] = $edge['to'];
		}

		$path = ['comment-inbound', 'comment-facts', 'case-linked', 'case-stored', 'case-uuid', 'has-case', 'note'];
		for ($step = 1; $step < count($path); $step++) {
			$this->assertSame([$path[$step]], ($edges[$path[$step - 1]] ?? []), $path[$step - 1] . ' leads to ' . $path[$step]);
		}

		$item  = self::json(self::FIXTURES . '/github-issue-comment.json');
		$item += ['repositoryName' => $item['repository']['full_name'], 'settings' => ['adapter' => 'github']];
		$facts = $this->engine->executeMapping(
			['mapping' => ['reference' => self::json(self::CONFIGURATIONS . '/github-issues/mappings/github-issue-facts.json')['mapping']['reference']]],
			$item
		);
		$this->assertSame('github:example-org/example-repo#12', $facts['reference']);

		$stored = self::config(flow: $flow, node: 'case-stored');
		$this->assertSame('github:example-org/example-repo#12', self::render(template: $stored['filters']['externalReference'], item: ['facts' => $facts]));
		$this->assertSame('caseStored', $stored['output']);
		$this->assertSame('caseLinked', self::config(flow: $flow, node: 'case-linked')['output']);

		$compute = self::config(flow: $flow, node: 'case-uuid')['compute']['caseUuid'];
		$this->assertSame('linked-uuid', JsonLogic::apply($compute, ['json' => ['caseLinked' => [['uuid' => 'linked-uuid']], 'caseStored' => [['uuid' => 'stored-uuid']]]]));
		$this->assertSame('stored-uuid', JsonLogic::apply($compute, ['json' => ['caseLinked' => [], 'caseStored' => [['uuid' => 'stored-uuid']]]]));
		$this->assertSame('', JsonLogic::apply($compute, ['json' => ['caseLinked' => [], 'caseStored' => []]]));
	}//end testACommentReadsItsCaseBackAfterTheInboundSubFlow()
}//end class
