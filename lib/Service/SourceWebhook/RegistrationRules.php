<?php

/**
 * The package rules a webhook registration checks: required variables and explained refusals.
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
 * Reads `registration.requires` and `registration.refusals` of a source's webhook.
 *
 * Both are configuration, so a provider's reasons (a permission the token lacks, a
 * project list the filter needs) stay in its package.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-registration-with-an-empty-required-variable-is-refused
 */
final class RegistrationRules {

	/**
	 * The first variable `registration.requires` names that is empty, or ''.
	 *
	 * @param WebhookRun           $run       The registration being ensured.
	 * @param array<string, mixed> $variables The variables the create renders with.
	 *
	 * @return string The variable's name.
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-registration-with-an-empty-required-variable-is-refused
	 */
	public function missingVariable(WebhookRun $run, array $variables): string {
		foreach ($run->request(name: 'requires') as $name) {
			$value = ($variables[(string) $name] ?? null);
			if ($value === null || $value === '' || $value === []) {
				return (string) $name;
			}
		}

		return '';
	}//end missingVariable()

	/**
	 * What the package says a refused registration means, for one HTTP status, or ''.
	 *
	 * @param WebhookRun $run    The registration being ensured.
	 * @param int        $status The provider's HTTP status.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-refused-registration-explains-itself-from-configuration
	 */
	public function refusalFor(WebhookRun $run, int $status): string {
		$hint = ($run->request(name: 'refusals')[(string) $status] ?? '');
		if (is_string($hint) === false) {
			return '';
		}

		return $hint;
	}//end refusalFor()
}//end class
