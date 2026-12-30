<?php

/**
 * PackageProjectFilterTest: the shipped jira-cloud hook filter quotes its keys and is empty without projects.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\SourceWebhook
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

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\SourceWebhook\RegistrationRules;
use OCA\Integriq\Service\SourceWebhook\WebhookRun;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Renders the package's own create body, so a change to the shipped template is tested.
 *
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-project-filter-quotes-its-keys-and-is-left-out-without-projects
 */
#[CoversNothing]
final class PackageProjectFilterTest extends TestCase {

	/**
	 * The jira-cloud source's webhook configuration as shipped.
	 *
	 * @return array<string, mixed>
	 */
	private static function webhook(): array {
		$path   = __DIR__.'/../../../../configurations/atlassian-jira-tempo/sources/jira-cloud.json';
		$source = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

		return $source['configuration']['webhook'];
	}//end webhook()

	/**
	 * The rendered filter for a project list.
	 *
	 * @param array<int, string> $projects The project keys.
	 *
	 * @return string
	 */
	private static function filter(array $projects): string {
		$body = (new WebhookTemplates())->render(
			request: self::webhook()['registration']['create']['body'],
			context: ['variables' => ['projects' => $projects], 'hookUrl' => 'https://cloud.example/hook', 'secret' => 's']
		);

		return $body['filters']['issue-related-events-section'];
	}//end filter()

	/**
	 * Every key is quoted, so a reserved JQL word such as GO is still a key.
	 *
	 * @return void
	 */
	public function testEveryKeyIsQuoted(): void {
		self::assertSame(expected: 'project in ("GO", "ABC")', actual: self::filter(projects: ['GO', 'ABC']));
		self::assertSame(expected: 'project in ("GO")', actual: self::filter(projects: ['GO']));
	}//end testEveryKeyIsQuoted()

	/**
	 * Without projects the hook has no project filter, never `project in ()`.
	 *
	 * @return void
	 */
	public function testAnEmptyProjectListLeavesTheFilterOut(): void {
		self::assertSame(expected: '', actual: self::filter(projects: []));
	}//end testAnEmptyProjectListLeavesTheFilterOut()

	/**
	 * An empty project list is not a missing variable: the hook covers every project.
	 *
	 * @return void
	 */
	public function testAnEmptyProjectListIsNotRefused(): void {
		$run = new WebhookRun(source: new ObjectEntity(), webhook: self::webhook());

		self::assertSame(expected: '', actual: (new RegistrationRules())->missingVariable(run: $run, variables: ['projects' => []]));
	}//end testAnEmptyProjectListIsNotRefused()
}//end class
