<?php

/**
 * The CRM read of the Jira sync: AQ, BEHEER and BKISS into pipelinq, every 15 minutes.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

namespace OCA\Integriq\Service\JiraTempoSync;

use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Runs `CrmSync` when `crm.enabled` is set (off by default, `dryRun` honoured).
 *
 * Refuses without pipelinq's crm-sales-and-service pipelines rather than
 * creating a second copy, as the importer refuses. The `jira-crm` cursor moves
 * only after a complete read that was written, and never in a dry run.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class CrmRead {
	public const READ = 'jira-crm';

	/**
	 * Constructor.
	 *
	 * @param SyncSettings    $settings  Settings and cursors.
	 * @param SourceReader    $reader    Reads Jira and Tempo.
	 * @param ObjectUpserter  $upserter  Writes the pipelinq objects.
	 * @param NoteSink        $notes     Needed by the comment reader.
	 * @param PipelineIndex   $pipelines Finds pipelinq's pipelines.
	 * @param LoggerInterface $logger    Logs counts.
	 * @param IUserManager    $users     The instance's accounts, so an assignee is a real uid.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly SourceReader $reader,
		private readonly ObjectUpserter $upserter,
		private readonly NoteSink $notes,
		private readonly PipelineIndex $pipelines,
		private readonly LoggerInterface $logger,
		private readonly IUserManager $users,
	) {
	}//end __construct()

	/**
	 * One CRM read.
	 *
	 * @return array<string, mixed> Counts, never values.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function run(): array {
		$settings = $this->settings->settings();
		$crm      = (array)$settings['crm'];
		if ($settings['enabled'] !== true || $crm['enabled'] !== true) {
			return ['skipped' => 'disabled'];
		}

		try {
			$pipelines = $this->resolvePipelines(target: (array)$crm['pipelines']);
		} catch (RuntimeException $e) {
			$this->logger->warning('jira-tempo-sync.crm.refused', ['reason' => 'pipelines']);
			return ['skipped' => 'pipelines', 'error' => $e->getMessage()];
		}

		return $this->sync(settings: $settings, pipelines: $pipelines);
	}//end run()

	/**
	 * Read the CRM projects into pipelinq and move the cursor after a complete real write.
	 *
	 * @param array<string, mixed>                $settings  The sync settings.
	 * @param array{sales: string, service: string} $pipelines The pipeline uuids.
	 *
	 * @return array<string, mixed> Counts, never values.
	 */
	private function sync(array $settings, array $pipelines): array {
		$dryRun = ($settings['dryRun'] !== false);
		$run    = ['pipelines' => $pipelines, 'userMap' => (array)$settings['userMap'], 'cursor' => $this->settings->cursor(read: self::READ)];
		$run   += ['dryRun' => $dryRun, 'assignees' => new CrmAssignees(jiraUsers: [], instanceUsers: $this->accounts())];
		$result = (new CrmSync(reader: $this->reader, upserter: $this->upserter, notes: $this->notes))->sync(
			settings: (array)$settings['crm'] + ['timeZone' => (string)$settings['timeZone']],
			run: $run
		);
		$this->advance(result: $result, dryRun: $dryRun);
		$result = (array_diff_key($result, ['cursor' => true]) + ['dryRun' => $dryRun]);
		$this->logger->info('jira-tempo-sync.crm', $result);

		return $result;
	}//end sync()

	/**
	 * Store the new cursor after a complete real write.
	 *
	 * @param array<string, mixed> $result The CRM read's result.
	 * @param bool                 $dryRun Whether the read only counted.
	 *
	 * @return void
	 */
	private function advance(array $result, bool $dryRun): void {
		if ($dryRun === false && $result['written'] === true && $result['cursor'] !== null) {
			$this->settings->setCursor(read: self::READ, cursor: (string)$result['cursor']);
		}
	}//end advance()

	/**
	 * The instance's accounts: uid, e-mail and display name.
	 *
	 * @return list<array{uid: string, email: string, displayName: string}> The accounts.
	 */
	private function accounts(): array {
		$accounts = [];
		$this->users->callForAllUsers(
			function (IUser $user) use (&$accounts): void {
				$accounts[] = ['uid' => $user->getUID(), 'email' => (string)$user->getEMailAddress(), 'displayName' => $user->getDisplayName()];
			}
		);

		return $accounts;
	}//end accounts()

	/**
	 * The uuids of the set's Sales and Service pipelines.
	 *
	 * @param array<string, mixed> $target `register` and `schema` of the pipelines.
	 *
	 * @return array{sales: string, service: string} The uuids.
	 *
	 * @throws RuntimeException When none or several match.
	 */
	private function resolvePipelines(array $target): array {
		return ['sales' => $this->resolveOne(target: $target, title: 'Sales'), 'service' => $this->resolveOne(target: $target, title: 'Service')];
	}//end resolvePipelines()

	/**
	 * The uuid of the one pipeline with a title and the stages its mapping uses.
	 *
	 * @param array<string, mixed> $target `register` and `schema` of the pipelines.
	 * @param string               $title  `Sales` or `Service`.
	 *
	 * @return string The uuid.
	 *
	 * @throws RuntimeException When none or several match.
	 */
	private function resolveOne(array $target, string $title): string {
		$finder = new CrmPipelines();
		$stages = match ($title) {
			'Sales' => $finder->salesStages(),
			default => $finder->serviceStages(),
		};
		$found  = $this->pipelines->pipelines(register: (string)($target['register'] ?? ''), schema: (string)($target['schema'] ?? ''), title: $title);

		return $finder->resolve(pipelines: $found, wanted: ['title' => $title, 'stages' => $stages]);
	}//end resolvePipelines()
}//end class
