<?php

/**
 * SessionPresence: whether a request carries a user session.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Tells a background call from a signed-in request, for the code that asks OpenRegister's broker sessionless.
 *
 * A session that cannot be read counts as present, so a sessionless broker call
 * is never made on behalf of someone who may be signed in.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
 */
final class SessionPresence {

	/**
	 * Why a sessionless broker call is not made: the request carries a user session.
	 *
	 * @var string
	 */
	public const REASON = 'a user session is present';

	/**
	 * Whether the container's user session has a user, or cannot be read.
	 *
	 * @param ContainerInterface|null $container The container that serves the user session.
	 *
	 * @return bool True when a session is present or unknown.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function presentIn(?ContainerInterface $container): bool {
		try {
			$session = $container?->get(IUserSession::class);
		} catch (Throwable) {
			return true;
		}

		return ($session instanceof IUserSession) === false || $session->getUser() !== null;
	}//end presentIn()
}//end class
