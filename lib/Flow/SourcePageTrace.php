<?php

/**
 * Records one source page read as a sub-step of the flow step that read it.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-every-source-page-is-a-sub-step-of-its-step-req-spp-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\OpenRegister\Service\Flow\FlowStepReport;
use OCA\OpenRegister\Service\Flow\FlowSubStep;
use Throwable;

/**
 * One page read, timed from construction until it is finished.
 *
 * When the installed OpenRegister has no sub-steps, or the engine handed no
 * step report, nothing is recorded and the read goes on.
 */
final class SourcePageTrace {

	/**
	 * The step report, or null when there is nothing to record into.
	 *
	 * @var FlowStepReport|null
	 */
	private ?FlowStepReport $report = null;

	/**
	 * The page's sub-step, or null.
	 *
	 * @var FlowSubStep|null
	 */
	private ?FlowSubStep $page = null;

	/**
	 * Start timing a page read.
	 *
	 * @param array<string, mixed> $context The node context.
	 * @param int                  $number  The page number in this read, from 1.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-every-source-page-is-a-sub-step-of-its-step-req-spp-003
	 */
	public function __construct(array $context, int $number) {
		$report = ($context[FlowStepReport::CONTEXT_KEY] ?? null);
		if (($report instanceof FlowStepReport) === false
			|| class_exists(FlowSubStep::class) === false
			|| method_exists($report, 'subStep') === false
		) {
			return;
		}

		$this->report = $report;
		$this->page = new FlowSubStep(name: sprintf('Source page %d', $number));
	}//end __construct()

	/**
	 * Record the page as the read answered it: its number, endpoint, object count and failure.
	 *
	 * @param array<string, mixed> $answer The page answer of SynchronizationService::fetchSourcePage().
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-every-source-page-is-a-sub-step-of-its-step-req-spp-003
	 */
	public function read(array $answer): void {
		if ($this->report === null || $this->page === null) {
			return;
		}

		$this->page
			->input(input: ['page' => (int)($answer['page'] ?? 0), 'endpoint' => (string)($answer['endpoint'] ?? '')])
			->output(output: ['more' => (($answer['next'] ?? null) !== null)])
			->count(key: 'objects', value: count((array)($answer['objects'] ?? [])));

		$this->page->succeeded();
		if (($answer['failureReason'] ?? null) !== null) {
			$this->page->failed(error: sprintf('The read stopped after this page: %s.', (string)$answer['failureReason']));
		}

		if (($answer['failed'] ?? false) === true) {
			$this->page->failed(error: sprintf('The source answered this page with status %s.', (string)($answer['status'] ?? 'none')));
		}

		$this->report->subStep(step: $this->page);
	}//end read()

	/**
	 * Record the page as failed by an error the read threw.
	 *
	 * @param Throwable $error The error.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-every-source-page-is-a-sub-step-of-its-step-req-spp-003
	 */
	public function threw(Throwable $error): void {
		if ($this->report === null || $this->page === null) {
			return;
		}

		$this->report->subStep(step: $this->page->failed(error: $error->getMessage()));
	}//end threw()
}//end class
