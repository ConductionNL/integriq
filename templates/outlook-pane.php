<?php

/**
 * The Outlook task pane (messaging-intake-routing-rules task 6, REQ-IRE-004).
 *
 * A shell for src/outlook/pane.js: the mailbox source the pane imports
 * under, where Office.js lives, and the pane's strings, translated on the
 * server. The script does the rest.
 *
 * @var array $_ The template variables.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

script('integriq', 'integriq-outlookPane');
style('integriq', 'outlook-pane');
?>
<main id="integriq-outlook-pane"
	class="integriq-outlook-pane"
	data-source-id="<?php p($_['sourceId']); ?>"
	data-office-js="<?php p($_['officeJs']); ?>"
	data-strings="<?php p(json_encode($_['strings'], JSON_UNESCAPED_UNICODE)); ?>">
	<h1><?php p($_['strings']['title']); ?></h1>
	<p><?php p($_['strings']['intro']); ?></p>
	<p class="integriq-outlook-pane__status" role="status" aria-live="polite"></p>
	<div class="integriq-outlook-pane__actions"></div>
</main>
