<?php

/**
 * The node type ids of Integriq's flow nodes.
 *
 * @category Kernel
 * @package  OCA\Integriq\Kernel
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

namespace OCA\Integriq\Kernel;

/**
 * The node type ids of Integriq's flow nodes.
 *
 * Each node keeps its NODE_ID, which reads its value here, so code that
 * generates flow documents can name a node type without depending on the
 * node. The values are written into stored flow documents and stay frozen
 * on `openconnector.*`: renaming one makes every stored flow that uses it
 * reference a node type nothing answers to.
 *
 * Node types added after the rename to integriq start on `integriq.*`, and are
 * frozen there in the same way.
 *
 * @spec exclude constants only, no behaviour of their own
 */
final class FlowNodeIds {

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ApplyMappingNode}.
	 *
	 * @var string
	 */
	public const APPLY_MAPPING = 'openconnector.apply-mapping';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ApprovalRequestNode}.
	 *
	 * @var string
	 */
	public const APPROVAL_REQUEST = 'openconnector.approval-request';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\AvgBsnPolicyNode}.
	 *
	 * @var string
	 */
	public const AVG_BSN_POLICY = 'openconnector.avg-bsn-policy';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\CompositeFanoutNode}.
	 *
	 * @var string
	 */
	public const COMPOSITE_FANOUT = 'openconnector.composite-fanout';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ContractCommitNode}.
	 *
	 * @var string
	 */
	public const CONTRACT_COMMIT = 'openconnector.contract-commit';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ContractMatchNode}.
	 *
	 * @var string
	 */
	public const CONTRACT_MATCH = 'openconnector.contract';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ContractSweepNode}.
	 *
	 * @var string
	 */
	public const CONTRACT_SWEEP = 'openconnector.contract-sweep';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\DownloadNode}.
	 *
	 * @var string
	 */
	public const DOWNLOAD = 'openconnector.download';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\EventEmitNode}.
	 *
	 * @var string
	 */
	public const EVENT_EMIT = 'openconnector.event-emit';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ExtendExternalInputNode}.
	 *
	 * @var string
	 */
	public const EXTEND_EXTERNAL_INPUT = 'openconnector.extend-external-input';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\FetchFileNode}.
	 *
	 * @var string
	 */
	public const FETCH_FILE = 'openconnector.fetch-file';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\FilePartsCreateNode}.
	 *
	 * @var string
	 */
	public const FILEPARTS_CREATE = 'openconnector.fileparts-create';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\FilePartUploadNode}.
	 *
	 * @var string
	 */
	public const FILEPART_UPLOAD = 'openconnector.filepart-upload';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ReferenceNumberNode}.
	 *
	 * @var string
	 */
	public const REFERENCE_NUMBER = 'openconnector.reference-number';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ResolveReferencesNode}.
	 *
	 * @var string
	 */
	public const RESOLVE_REFERENCES = 'openconnector.resolve-references';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\IBabsAgendaItemNode}.
	 *
	 * @var string
	 */
	public const IBABS_AGENDA_ITEM = 'openconnector.ibabs-agenda-item';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\DsoAdviesverzoekNode}.
	 *
	 * @var string
	 */
	public const DSO_ADVIESVERZOEK = 'openconnector.dso-adviesverzoek';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\SelfUrlHalNode}.
	 *
	 * @var string
	 */
	public const SELFURL_HAL = 'openconnector.selfurl-hal';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\SourceCallNode}.
	 *
	 * @var string
	 */
	public const SOURCE_CALL = 'openconnector.source-call';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\SourceProbeNode}.
	 *
	 * @var string
	 */
	public const SOURCE_PROBE = 'openconnector.source-probe';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\SourcePaginateNode}.
	 *
	 * @var string
	 */
	public const SOURCE_PAGINATE = 'openconnector.source-paginate';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\SourceWebhookEnsureNode}. A new
	 * node, so it carries the app's own name rather than the frozen prefix.
	 *
	 * @var string
	 */
	public const SOURCE_WEBHOOK_ENSURE = 'integriq.source-webhook-ensure';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\SynchronizationRunNode}.
	 *
	 * @var string
	 */
	public const SYNCHRONIZATION_RUN = 'openconnector.synchronization-run';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ContentScrubNode}.
	 *
	 * @var string
	 */
	public const CONTENT_SCRUB = 'integriq.content-scrub';

	/**
	 * The node type id of {@see \OCA\Integriq\Flow\ContractMergeNode}.
	 *
	 * @var string
	 */
	public const CONTRACT_MERGE = 'integriq.contract-merge';
}//end class
