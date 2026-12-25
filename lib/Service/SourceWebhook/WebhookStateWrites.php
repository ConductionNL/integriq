<?php

/**
 * The sources whose webhook registration state may be written now.
 *
 * @category Service
 * @package  OCA\Integriq\Service\SourceWebhook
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

namespace OCA\Integriq\Service\SourceWebhook;

/**
 * Only the registration writes a source's webhook state: it marks the source while it writes,
 * and every other write of that source keeps the stored state (WebhookStateKeeper).
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-configuration-write-keeps-the-webhook-registration-state
 */
final class WebhookStateWrites {
	/**
	 * The marked source uuids.
	 *
	 * @var array<string, true>
	 */
	private array $marked = [];

	/**
	 * Run a write of the source's state, marked for its duration.
	 *
	 * @param string   $uuid  The source uuid.
	 * @param callable $write The write.
	 *
	 * @return void
	 */
	public function during(string $uuid, callable $write): void {
		$this->marked[$uuid] = true;
		try {
			$write();
		} finally {
			unset($this->marked[$uuid]);
		}
	}//end during()

	/**
	 * Whether the source's state is being written by the registration.
	 *
	 * @param string $uuid The source uuid.
	 *
	 * @return bool
	 */
	public function allows(string $uuid): bool {
		return isset($this->marked[$uuid]) === true;
	}//end allows()
}//end class
