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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The mappings of `configurations/github-issues` give what the IssueTrackerSync classes gave.
 *
 * Each case runs the package mapping through OpenRegister's real mapping engine and
 * compares it with what the hand-written class answered on the same synthetic input,
 * recorded in tests/fixtures/parity/github-issues-old-outputs.json before the classes
 * could be deleted (WP7). The recorded `config` is also the mappings' `settings`.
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
	 * What the retired IssueTrackerSync classes answered on these fixtures, recorded
	 * before they were deleted.
	 *
	 * @return array<string, mixed>
	 */
	private static function recorded(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/parity/github-issues-old-outputs.json'), true, 512, JSON_THROW_ON_ERROR);
	}//end recorded()

	/**
	 * The same configuration as the package's settings.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings = $this->engine->executeMapping(self::mapping('github-issues-settings'), ['trigger' => true]);

		return array_replace($settings, self::recorded()['config'], ['botLogins' => ['integriq-bot[bot]']]);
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
	 * The case fields of an issue equal what IssueCaseMapper gave, except where the package deliberately writes more.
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
		$payload = self::delivery($name);
		$old     = self::recorded()['caseFields'][(string)$this->dataName()];

		$item          = ['issue' => $payload['issue'], 'repositoryName' => $payload['repository']['full_name'], 'stored' => $stored, 'settings' => $this->settings()];
		$item['facts'] = $this->engine->executeMapping(self::mapping('github-issue-facts'), $item);
		$new           = $this->engine->executeMapping(self::mapping('github-issue-to-case'), $item);

		$expected               = $old['fields'];
		unset($expected['externalReference']);
		$expected['properties'] = array_values(array_filter($expected['properties'], static fn (array $e): bool => in_array($e['name'], ['labels', 'toegewezen'], true) === false));
		$added                  = ['assignee', 'tags', 'startDate', 'endDate', 'plannedEndDate', 'result'];
		$this->assertEquals($expected, array_diff_key($new, array_flip($added)));
		$this->assertSame($old['tags'], $new['tags']);
		$this->assertSame($old['assignee'], $new['assignee']);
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
		$expected = self::recorded()['commentNote'];

		$note = $this->engine->executeMapping(self::mapping('github-comment-to-note'), $payload + ['settings' => $this->settings()]);

		$this->assertSame($expected['message'], $note['message']);
		$this->assertSame($expected['url'], $note['url']);
		$this->assertSame($expected['author'], $note['author'] ?? null);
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
	 * The issue patch of a case change equals what OutboundIssueSync wrote.
	 *
	 * @param array<string, mixed> $changed The changed case fields.
	 *
	 * @return void
	 */
	#[DataProvider('changes')]
	public function testIssuePatch(array $changed): void {
		$old = self::recorded()['issuePatch'][(string)$this->dataName()];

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
	 * A publish candidate equals what PublishCaseMapper and CasePublisher read from the case; its labels are the case's tags without the publication tags.
	 *
	 * @param array<string, mixed>        $case  The stored case.
	 * @param list<array<string, string>> $notes The public notes.
	 *
	 * @return void
	 */
	#[DataProvider('publishable')]
	public function testPublishCandidate(array $case, array $notes): void {
		$old = self::recorded()['publishCandidate'][(string)$this->dataName()];

		$new = $this->engine->executeMapping(self::mapping('case-to-github-issue'), ['case' => $case, 'notes' => $notes, 'settings' => $this->settings()]);

		$this->assertSame($old['skipReason'], ($new['skipReason'] ?? ''));
		$this->assertSame($old['body'], $new['body']);
		$this->assertSame($old['labels'], $new['labels']);
		$this->assertSame($old['repository'], $new['repository']);
		$this->assertSame($old['approved'], $new['approved']);
		if ($old['approved'] === true) {
			$this->assertSame($old['proposal'], $new['proposal']);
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
		$created  = $this->engine->executeMapping(
			self::mapping('github-created-issue'),
			['created' => ['number' => 7, 'html_url' => 'https://github.com/example-org/example-repo/issues/7'], 'candidate' => ['repository' => 'Example-Org/example-repo'], 'settings' => $settings]
		);
		$review   = $this->engine->executeMapping(
			self::mapping('github-review-outcome'),
			['candidate' => ['title' => 'T [redacted]', 'body' => 'B [redacted]']]
		);

		foreach (['published' => $created, 'needs review' => $review] as $label => $outcome) {
			$old = self::recorded()['publishOutcome'][$label];
			$new = $this->engine->executeMapping(self::mapping('github-publish-outcome'), ['case' => $case, 'outcome' => $outcome, 'settings' => $settings]);
			$this->assertEquals($old, $new, $label);
		}

		$this->assertSame('github:example-org/example-repo#7', $created['reference']);
	}//end testPublishOutcomeFields()
}//end class
