<?php

/**
 * Tests for the admin API behind "Publish to GitHub".
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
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

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\IssueTrackerPublishController;
use OCA\Integriq\Service\IssueTrackerSync\CasePublisher;
use OCA\Integriq\Service\IssueTrackerSync\CasePublishRunner;
use OCA\Integriq\Service\IssueTrackerSync\GitHubAdapterFactory;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\Integriq\Service\IssueTrackerSync\PublishCaseMapper;
use OCA\Integriq\Service\OutboundContentGuard\OutboundContentGuard;
use OCA\Integriq\Tests\Unit\Service\IssueTrackerSync\SyncStateDoubles;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Input checks, the admin gate and the answer shape.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class IssueTrackerPublishControllerTest extends TestCase {
	use SyncStateDoubles;

	/**
	 * A controller over a runner with no App connection configured.
	 *
	 * @return IssueTrackerPublishController
	 */
	private function controller(): IssueTrackerPublishController {
		$logger    = $this->createMock(originalClassName: LoggerInterface::class);
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('{}');
		$runner = new CasePublishRunner(
			settings: new IssueSyncSettings(appConfig: $appConfig),
			adapters: new GitHubAdapterFactory(credentials: new GitHubAppCredentialReader(container: $this->createMock(originalClassName: ContainerInterface::class)), logger: $logger),
			publisher: new CasePublisher(guard: $this->createMock(originalClassName: OutboundContentGuard::class), state: $this->syncState(), logger: $logger),
			mapper: new PublishCaseMapper(),
			store: $this->createMock(originalClassName: IssueCaseStore::class),
			objectService: $this->createMock(originalClassName: ObjectService::class),
			notes: $this->createMock(originalClassName: NoteReaderInterface::class)
		);

		return new IssueTrackerPublishController(appName: 'integriq', request: $this->createMock(originalClassName: IRequest::class), runner: $runner);
	}//end controller()

	/**
	 * A bad list answers 400.
	 *
	 * @return void
	 */
	public function testABadListIsRefused(): void {
		foreach ([null, 'c-1', ['a' => 'c-1'], [1], [''], array_fill(0, (IssueTrackerPublishController::MAX_CASES + 1), 'c')] as $caseIds) {
			$this->assertSame(expected: 400, actual: $this->controller()->publish(caseIds: $caseIds)->getStatus(), message: json_encode($caseIds));
		}
	}//end testABadListIsRefused()

	/**
	 * A good list answers 200 with the outcomes (none without an App connection).
	 *
	 * @return void
	 */
	public function testAGoodListAnswersTheOutcomes(): void {
		$response = $this->controller()->publish(caseIds: ['c-1', 'c-2']);

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: ['outcomes' => []], actual: $response->getData());
	}//end testAGoodListAnswersTheOutcomes()

	/**
	 * Publishing is for administrators only.
	 *
	 * @return void
	 */
	public function testPublishingIsAdminOnly(): void {
		$attributes = (new ReflectionMethod(IssueTrackerPublishController::class, 'publish'))->getAttributes(AuthorizedAdminSetting::class);

		$this->assertCount(expectedCount: 1, haystack: $attributes);
	}//end testPublishingIsAdminOnly()
}//end class
