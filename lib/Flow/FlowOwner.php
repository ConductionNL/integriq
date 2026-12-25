<?php

/**
 * Integriq Flow Owner.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Fail-closed identity resolution for the node types Integriq contributes
 * to OpenRegister's flow engine.
 *
 * Every outbound call and every synchronisation a flow performs executes in the
 * identity context of the FLOW RUN's owner, read from `context['triggeredBy']`.
 * When that value is absent, empty, or names a user that no longer resolves,
 * this class RAISES. It has no fallback to an administrator, to the Source's
 * creator, to a last-known user, or to no user at all — an anonymous
 * authenticated outbound call is strictly worse than a loud refusal, because it
 * is untraceable in the CallLog and unbounded by the run owner's permissions.
 *
 * There is deliberately NO owner override read from node configuration. A flow
 * document is authored by anyone who may edit flows; letting it name the
 * identity a call runs as would be an authoring-time privilege escalation.
 * `HermiqAgentNode` does exactly that (`$config['owner'] ?? $context['triggeredBy']`)
 * and is the anti-pattern this class exists to avoid, not the template.
 *
 * Agent-dispatched flow runs are currently unattributed upstream
 * (ConductionNL/openregister#2158). Until that lands, agent-triggered flows
 * using these nodes fail closed here, by design.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use Throwable;

/**
 * Resolves and applies the flow run's owner, or refuses.
 *
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/tasks.md#task-1-flow-node-scaffolding-guarded-registration-shared-helpers
 */
class FlowOwner {

	/**
	 * The run-context key carrying the run's owner.
	 *
	 * @var string
	 */
	public const CONTEXT_KEY = 'triggeredBy';

	/**
	 * Constructor.
	 *
	 * @param IUserManager $userManager Resolves a user id to a user.
	 * @param IUserSession $userSession Carries the acting identity for the call.
	 * @param IL10N $l10n Translations for the refusal messages.
	 */
	public function __construct(
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
		private readonly IL10N $l10n,
	) {

	}//end __construct()

	/**
	 * Resolve the flow run's owner, or refuse.
	 *
	 * @param array $context The run context handed to the node.
	 * @param string $nodeId The node type id, for the refusal message.
	 *
	 * @return IUser The resolved run owner.
	 *
	 * @throws FlowNodeException When the run is unattributed or the user is gone.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function resolve(array $context, string $nodeId): IUser {
		$ownerId = trim((string)($context[self::CONTEXT_KEY] ?? ''));
		if ($ownerId === '') {
			throw $this->noOwner(nodeId: $nodeId);
		}

		$user = $this->userManager->get($ownerId);
		if ($user === null) {
			throw $this->unknownOwner(nodeId: $nodeId, ownerId: $ownerId);
		}

		return $user;
	}//end resolve()

	/**
	 * The refusal of a step whose run context carries no owner.
	 *
	 * @param string $nodeId The refusing step.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function noOwner(string $nodeId): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The "%1$s" step refuses to run: this flow run is unattributed — its context carries no '
				. '"%2$s" owner. No fallback identity is used.',
				[$nodeId, self::CONTEXT_KEY]
			),
			details: ['kind' => 'unattributed', 'node' => $nodeId]
		);

	}//end noOwner()

	/**
	 * The refusal of a step whose run owner is not an existing user.
	 *
	 * @param string $nodeId  The refusing step.
	 * @param string $ownerId The owner named in the run context.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function unknownOwner(string $nodeId, string $ownerId): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The "%1$s" step refuses to run: the flow run owner "%2$s" cannot be resolved to an existing user.',
				[$nodeId, $ownerId]
			),
			details: ['kind' => 'unattributed', 'node' => $nodeId, 'owner' => $ownerId]
		);

	}//end unknownOwner()

	/**
	 * Run a callback in the resolved owner's identity context.
	 *
	 * The prior session user is captured and restored in a `finally`, so an
	 * identity never bleeds out of one flow step into the next one — the same
	 * hazard `JobService` fixed for cron passes (integriq#1006).
	 *
	 * 🔴 Volatile, not `setUser()`. This is a scoped identity for one flow step, and `setUser()`
	 * would persist it into the PHP session — where the `finally` below cannot reach it if the
	 * step dies on a fatal rather than an exception. This duplicate of OpenRegister's
	 * `ObjectService::runAs()` is retired in its own change; until then it must at least not
	 * carry the defect the canonical one no longer has. See ADR-099.
	 *
	 * @param IUser $user The identity to run as.
	 * @param callable $callback The work to perform.
	 *
	 * @return mixed Whatever the callback returned.
	 *
	 * @throws Throwable Whatever the callback threw, unchanged.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function runAs(IUser $user, callable $callback): mixed {
		$priorSessionUser = $this->userSession->getUser();

		$this->userSession->setVolatileActiveUser($user);

		try {
			return $callback();
		} finally {
			$this->userSession->setVolatileActiveUser($priorSessionUser);
		}

	}//end runAs()
}//end class
