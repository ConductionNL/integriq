<?php
/**
 * Integriq Retired Flow Run Closer.
 *
 * Integriq's own step-list flow runner is retired: every flow runs on
 * OpenRegister's engine. A `flow_run` the old runner suspended on an
 * approval step can no longer resume. This class lets such a run reflect
 * a rejection, so its status does not stay `suspended` for ever.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTime;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Log\LoggerInterface;

/**
 * Closes a `flow_run` of the retired runner when its approval is rejected.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) RegisterSave::options() is the shared
 * stateless builder every register write in integriq goes through.
 *
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */
class RetiredFlowRunCloser {

	/**
	 * OpenRegister register slug holding the retired flow runs.
	 *
	 * Frozen on the old id: OpenRegister matches registers by slug.
	 *
	 * @var string
	 */
	private const REGISTER = 'integriq';

	/**
	 * OR schema slug of a retired flow run, kept so run history stays readable.
	 *
	 * @var string
	 */
	private const SCHEMA_FLOW_RUN = 'flow_run';

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $orObjectService OpenRegister object persistence.
	 * @param LoggerInterface $logger          Logger for non-fatal diagnostics.
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Stop the flow_run a rejected (or dead-lettered) approval_request paused.
	 *
	 * @param ObjectEntity $approvalRequest The decided approval_request.
	 *
	 * @return ObjectEntity|null The closed flow_run, or null when there is none.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-approval-step-suspends-and-resumes-the-flow-run-req-005
	 */
	public function closeOnRejection(ObjectEntity $approvalRequest): ?ObjectEntity {
		$data      = $approvalRequest->getObject();
		$flowRunId = (string)($data['flowRunId'] ?? '');
		if ($flowRunId === '') {
			return null;
		}

		try {
			// Unscoped: closing the run the decision belongs to, whoever started it.
			$flowRun = $this->orObjectService->find(
				id: $flowRunId,
				options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA_FLOW_RUN),
				_rbac: false,
				_multitenancy: false
			);
		} catch (DoesNotExistException $e) {
			$this->logger->warning('RetiredFlowRunCloser: flow_run for rejected approval_request no longer exists', ['flowRunId' => $flowRunId]);
			return null;
		}

		$status = 'stopped';
		if (($data['status'] ?? 'rejected') === 'dead_letter') {
			$status = 'dead_letter';
		}

		$runData               = $flowRun->getObject();
		$runData['status']     = $status;
		$runData['finishedAt'] = (new DateTime())->format('c');

		// Unscoped, as the read above: the approver who rejects is rarely the
		// account that started the run, and flow_run is admin-only to write
		// through the object API (99-run-records-lockdown, integriq#2145).
		return $this->orObjectService->saveObject(
			object: $runData,
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_FLOW_RUN, uuid: $flowRun->getUuid()),
			_rbac: false,
			_multitenancy: false
		);

	}//end closeOnRejection()
}//end class
