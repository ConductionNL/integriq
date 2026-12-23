<?php

/**
 * OpenRegister's flow catalogue could not be read.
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

use RuntimeException;

/**
 * Thrown by a {@see WebhookFlows} when it cannot tell whether a flow exists, for
 * example because the catalogue service does not resolve. It is never "absent":
 * the registration reports it and leaves the stored registration alone.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class WebhookFlowsUnreadable extends RuntimeException {
}//end class
