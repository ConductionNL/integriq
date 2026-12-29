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

use OCA\Integriq\Service\IssueTrackerSync\CaseContext;
use OCA\Integriq\Service\IssueTrackerSync\CasePublisher;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncState;
use OCA\Integriq\Service\IssueTrackerSync\IssueTrackerAdapter;
use OCA\Integriq\Service\IssueTrackerSync\OutboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\OutboundTarget;
use OCA\Integriq\Service\IssueTrackerSync\PublishCaseMapper;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;

/**
 * The mappings of `configurations/github-issues` give what the IssueTrackerSync classes give.
 *
 * Each case runs the hand-written class and the package mapping on the same synthetic
 * input through OpenRegister's real mapping engine. The settings are synthetic and are
 * handed to the old classes as an IssueSyncConfig and to the mappings as `settings`.
 * This test goes with the classes once the parity gate passes (WP7).
 *
 * @spec openspec/specs/issue-tracker-sync/spec.md#requirement-the-github-package-writes-what-the-hand-written-issue-sync-writes-req-its-021
 */
final class GitHubIssuesPackageParityTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

	private const FIXTURES = __DIR__ . '/../../fixtures/github-issues';

	/**
	 * The engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * A package mapping by slug.
	 *
	 * @param string $slug The mapping slug.
	 *
	 * @return array<string, mixed>
	 */
	private static function mapping(string $slug): array {
		$path = self::PACKAGE . '/mappings/' . $slug . '.json';
		self::assertFileExists($path);

		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end mapping()

	/**
	 * A delivery fixture.
	 *
	 * @param string $name The file name.
	 *
	 * @return array<string, mixed>
	 */
	private static function delivery(string $name): array {
		return json_decode((string)file_get_contents(self::FIXTURES . '/' . $name), true, 512, JSON_THROW_ON_ERROR);
	}//end delivery()

	/**
	 * The synthetic sync configuration the old classes read.
	 *
	 * @return IssueSyncConfig
	 */
	private static function config(): IssueSyncConfig {
		return IssueSyncConfig::fromArray(
			data: [
				'repositories'        => ['Example-Org/Example-Repo'],
				'labelCaseTypes'      => ['Bug' => 'ct-bug', 'wens' => 'ct-wish'],
				'defaultCaseType'     => 'ct-default',
				'userMap'             => ['Hubot' => 'hubot-nc', 'octocat' => 'octo-nc'],
				'propertyDefinitions' => ['issueNummer' => 'd-9', 'publicatieStatus' => 'd-pub'],
				'statusMap'           => ['s-done' => ['state' => 'closed', 'state_reason' => 'completed'], 's-open' => ['state' => 'open'], 's-bad' => ['state' => 'gone']],
				'privateOwner'        => 'private-org',
				'dryRun'              => true,
			]
		);
	}//end config()

	/**
	 * The same configuration as the package's settings.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$config   = self::config();
		$settings = $this->engine->executeMapping(self::mapping('github-issues-settings'), ['trigger' => true]);

		return array_replace(
			$settings,
			[
				'adapter'             => $config->adapter,
				'repositories'        => $config->repositories,
				'labelCaseTypes'      => $config->labelCaseTypes,
				'defaultCaseType'     => (string)$config->defaultCaseType,
				'userMap'             => $config->userMap,
				'propertyDefinitions' => $config->propertyDefinitions,
				'statusMap'           => $config->statusMap,
				'privateOwner'        => (string)$config->privateOwner,
				'botLogins'           => ['integriq-bot[bot]'],
			]
		);
	}//end settings()

	/**
	 * Every delivery that carries an issue, with and without a stored case.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>|null}>
	 */
	public static function deliveries(): array {
		$stored = [
			'caseType'   => 'ct-kept',
			'title'      => 'Stored',
			'properties' => [
				['name' => 'eigen', 'value' => 'own value'],
				['name' => 'labels', 'value' => '["old"]'],
			],
		];
		$cases  = [];
		foreach (['issues.opened.json', 'issues.edited.json', 'issues.closed.json', 'issues.labeled.json', 'issue_comment.created.json'] as $name) {
			$cases[$name . ' new']    = [$name, null];
			$cases[$name . ' stored'] = [$name, $stored];
		}

		return $cases;
	}//end deliveries()

	/**
	 * The case fields of an issue equal IssueCaseMapper's, except where the package deliberately writes more.
	 *
	 * The package writes the labels as tags and the first mapped assignee as `assignee`, so the
	 * `labels` and `toegewezen` properties of the hand-written class are no longer written, and it
	 * adds the dates and the result of the issue. The package writes no `externalReference`: it
	 * finds the case through the issue's contract, while the hand-written class still finds its
	 * cases by that field.
	 *
	 * @param string                    $name   The delivery fixture.
	 * @param array<string, mixed>|null $stored The stored case, or null.
	 *
	 * @return void
	 */
	#[DataProvider('deliveries')]
	public function testCaseFields(string $name, ?array $stored): void {
		$payload  = self::delivery($name);
		$config   = self::config();
		$issue    = (new GitHubIssueMapper())->toIssue(repository: $payload['repository']['full_name'], row: $payload['issue']);
		$caseType = (string)($stored['caseType'] ?? $config->caseTypeFor(labels: $issue->labels));
		$old      = (new IssueCaseMapper())->caseFor(issue: $issue, context: new CaseContext(config: $config, caseType: $caseType, current: ($stored['properties'] ?? [])));

		$item          = ['issue' => $payload['issue'], 'repositoryName' => $payload['repository']['full_name'], 'stored' => $stored, 'settings' => $this->settings()];
		$item['facts'] = $this->engine->executeMapping(self::mapping('github-issue-facts'), $item);
		$new           = $this->engine->executeMapping(self::mapping('github-issue-to-case'), $item);

		$expected               = $old['fields'];
		unset($expected['externalReference']);
		$expected['properties'] = array_values(array_filter($expected['properties'], static fn (array $e): bool => in_array($e['name'], ['labels', 'toegewezen'], true) === false));
		$added                  = ['assignee', 'tags', 'startDate', 'endDate', 'plannedEndDate', 'result'];
		$this->assertEquals($expected, array_diff_key($new, array_flip($added)));
		$this->assertSame($issue->labels, $new['tags']);
		$mapped = array_values(array_filter(array_map(static fn (string $login): ?string => $config->userFor(login: $login), $issue->assignees)));
		$this->assertSame((string)($mapped[0] ?? ''), $new['assignee']);
		$this->assertSame($old['unmapped'], $item['facts']['unmapped']);
		$this->assertTrue($item['facts']['inScope']);
	}//end testCaseFields()

	/**
	 * A repository out of scope and a pull request are recognised.
	 *
	 * @return void
	 */
	public function testScopeAndPullRequests(): void {
		$payload = self::delivery('issues.opened.json');
		$issue   = $payload['issue'] + ['pull_request' => ['url' => 'x']];
		$facts   = $this->engine->executeMapping(
			self::mapping('github-issue-facts'),
			['issue' => $issue, 'repositoryName' => 'other-org/other', 'settings' => $this->settings()]
		);

		$this->assertFalse($facts['inScope']);
		$this->assertTrue($facts['pullRequest']);
		$this->assertSame('github:other-org/other#' . $issue['number'], $facts['reference']);
	}//end testScopeAndPullRequests()

	/**
	 * A comment becomes the note the inbound sync files, its text without the link back, and the bot's own comment is recognised.
	 *
	 * @return void
	 */
	public function testCommentNote(): void {
		$payload  = self::delivery('issue_comment.created.json');
		$event    = (new GitHubIssueMapper())->parseEvent(
			headers: ['X-GitHub-Event' => 'issue_comment', 'X-GitHub-Delivery' => 'd-1'],
			body: (string)json_encode($payload)
		);
		$note = $this->engine->executeMapping(self::mapping('github-comment-to-note'), $payload + ['settings' => $this->settings()]);

		$this->assertSame((string)$event->comment, $note['message']);
		$this->assertSame((string)$event->commentUrl, $note['url']);
		$this->assertSame(self::config()->userFor(login: $event->sender), $note['author'] ?? null);
		$this->assertFalse($note['own']);

		$payload['sender']['login']          = 'Integriq-Bot[bot]';
		$payload['comment']['user']['login'] = 'Integriq-Bot[bot]';
		$own = $this->engine->executeMapping(self::mapping('github-comment-to-note'), $payload + ['settings' => $this->settings()]);
		$this->assertTrue($own['own']);
	}//end testCommentNote()

	/**
	 * Changes a case write carries.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function changes(): array {
		return [
			'title only'           => [['title' => 'New title']],
			'description'          => [['description' => 'New body']],
			'labels'               => [['labels' => '["bug","wens",3]']],
			'status mapped'        => [['status' => 's-done']],
			'status with no state' => [['status' => 's-open', 'title' => 'T']],
			'status unmapped'      => [['status' => 's-unknown']],
			'bad state'            => [['status' => 's-bad']],
			'everything'           => [['title' => 'A', 'description' => 'B', 'labels' => '[]', 'status' => 's-done']],
		];
	}//end changes()

	/**
	 * The issue patch of a case change equals OutboundIssueSync's write.
	 *
	 * @param array<string, mixed> $changed The changed case fields.
	 *
	 * @return void
	 */
	#[DataProvider('changes')]
	public function testIssuePatch(array $changed): void {
		$state  = (new ReflectionClass(IssueSyncState::class))->newInstanceWithoutConstructor();
		$target = new OutboundTarget(adapter: $this->createMock(IssueTrackerAdapter::class), config: self::config());
		$old    = (new OutboundIssueSync(logger: new NullLogger(), state: $state))->writeBack(
			target: $target,
			change: ['repository' => 'example-org/example-repo', 'number' => 42, 'changed' => $changed]
		);

		$new = $this->engine->executeMapping(
			self::mapping('case-to-github-issue-patch'),
			['changed' => $changed, 'case' => ['externalReference' => 'github:example-org/example-repo#42'], 'settings' => $this->settings()]
		);

		$this->assertSame($old, $new['patch']);
		$this->assertSame(['repository' => 'example-org/example-repo', 'number' => 42, 'reference' => 'github:example-org/example-repo#42'], $new['target']);
	}//end testIssuePatch()

	/**
	 * A case linked out of scope or not at all has no target.
	 *
	 * @return void
	 */
	public function testCommentTarget(): void {
		foreach (['github:other/repo#1' => null, 'jira:example-org/example-repo#1' => null, '' => null, 'github:example-org/example-repo#0' => null] as $reference => $expected) {
			$new = $this->engine->executeMapping(
				self::mapping('note-to-github-comment'),
				['note' => ['message' => "  hello \n"], 'case' => ['externalReference' => $reference], 'settings' => $this->settings()]
			);
			$this->assertSame($expected, $new['target'], $reference);
			$this->assertSame('hello', $new['body']);
		}
	}//end testCommentTarget()

	/**
	 * Cases to publish.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: list<array<string, string>>}>
	 */
	public static function publishable(): array {
		$values = static fn (array $values, array $extra=[]): array => $extra + [
			'id'          => 'case-1',
			'title'       => 'Case title',
			'description' => "  Body text \n",
			'tags'        => ['publicatie:klaar', 'other'],
			'properties'  => array_map(static fn (string $name, mixed $value): array => ['name' => $name, 'value' => $value], array_keys($values), array_values($values)),
		];
		$notes  = [['author' => 'Ruth', 'at' => '2026-12-01', 'text' => ' first '], ['author' => 'Bob', 'at' => '2026-12-02', 'text' => 'second']];

		return [
			'ready public'      => [$values(['publishTarget' => 'example-org/example-repo', 'publicatieStatus' => 'klaar', 'externeSleutel' => 'EX-1', 'labels' => '["bug"]']), $notes],
			'ready private'     => [$values(['publishTarget' => 'private:example-repo', 'publicatieStatus' => 'klaar', 'labels' => ['a', 'b']]), []],
			'not ready'         => [$values(['publishTarget' => 'example-org/example-repo', 'publicatieStatus' => 'nog-niet']), []],
			'no target'         => [$values(['publicatieStatus' => 'klaar']), []],
			'archived'          => [$values(['publishTarget' => 'Archive', 'publicatieStatus' => 'klaar']), []],
			'linked'            => [$values(['publishTarget' => 'example-org/example-repo', 'publicatieStatus' => 'klaar'], ['externalReference' => 'github:x/y#1']), []],
			'other tracker'     => [$values(['publishTarget' => 'example-org/example-repo', 'publicatieStatus' => 'klaar', 'externeSleutel' => 'EX-2'], ['originSystem' => 'jira-cloud', 'originIdentifier' => 'EX-2']), []],
			'other tracker, approved' => [$values(['publishTarget' => 'example-org/example-repo', 'publicatieStatus' => 'klaar', 'publicatieGoedgekeurd' => true, 'publicatieVoorstel' => '{"title":"T2","body":"B2"}'], ['originSystem' => 'jira-cloud']), []],
			'bad target'        => [$values(['publishTarget' => 'not a repo', 'publicatieStatus' => 'klaar']), []],
			'out of scope'      => [$values(['publishTarget' => 'other-org/repo', 'publicatieStatus' => 'klaar']), []],
			'approved proposal' => [$values(['publishTarget' => 'example-org/example-repo', 'publicatieStatus' => 'klaar', 'publicatieGoedgekeurd' => true, 'publicatieVoorstel' => '{"title":"T2","body":"B2"}']), []],
		];
	}//end publishable()

	/**
	 * A publish candidate equals PublishCaseMapper's and CasePublisher's reading of the case; its labels are the case's tags without the publication tags.
	 *
	 * @param array<string, mixed>        $case  The stored case.
	 * @param list<array<string, string>> $notes The public notes.
	 *
	 * @return void
	 */
	#[DataProvider('publishable')]
	public function testPublishCandidate(array $case, array $notes): void {
		$config     = self::config();
		$candidate  = (new PublishCaseMapper())->candidateOf(case: $case, notes: $notes);
		$repository = $candidate->repository(privateOwner: $config->privateOwner);
		$reason     = $candidate->skipReason();
		if ($reason === null) {
			$reason = (new ReflectionMethod(CasePublisher::class, 'targetReason'))->invoke(null, $config, $repository);
		}

		$new = $this->engine->executeMapping(self::mapping('case-to-github-issue'), ['case' => $case, 'notes' => $notes, 'settings' => $this->settings()]);

		$this->assertSame((string)$reason, ($new['skipReason'] ?? ''));
		$this->assertSame(CasePublisher::body(candidate: $candidate), $new['body']);
		$this->assertSame(array_values(array_filter($case['tags'], static fn (string $tag): bool => str_starts_with($tag, 'publicatie:') === false)), $new['labels']);
		$this->assertSame((string)$repository, $new['repository']);
		$this->assertSame($candidate->approved !== null, $new['approved']);
		if ($candidate->approved !== null) {
			$this->assertSame($candidate->approved, $new['proposal']);
		}
	}//end testPublishCandidate()

	/**
	 * The case fields a publish outcome writes equal PublishCaseMapper's, but for the `externalReference` the package leaves to the contract.
	 *
	 * @return void
	 */
	public function testPublishOutcomeFields(): void {
		$case     = self::publishable()['ready public'][0];
		$settings = $this->settings();
		$mapper   = new PublishCaseMapper(definitions: $settings['propertyDefinitions']);
		$created  = $this->engine->executeMapping(
			self::mapping('github-created-issue'),
			['created' => ['number' => 7, 'html_url' => 'https://github.com/example-org/example-repo/issues/7'], 'candidate' => ['repository' => 'Example-Org/example-repo'], 'settings' => $settings]
		);
		$review   = $this->engine->executeMapping(
			self::mapping('github-review-outcome'),
			['candidate' => ['title' => 'T [redacted]', 'body' => 'B [redacted]']]
		);

		foreach (['published' => $created, 'needs review' => $review] as $label => $outcome) {
			$old = $mapper->fieldsFor(case: $case, outcome: $outcome);
			unset($old['externalReference']);
			$new = $this->engine->executeMapping(self::mapping('github-publish-outcome'), ['case' => $case, 'outcome' => $outcome, 'settings' => $settings]);
			$this->assertEquals($old, $new, $label);
		}

		$this->assertSame('github:example-org/example-repo#7', $created['reference']);
	}//end testPublishOutcomeFields()
}//end class
