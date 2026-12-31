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
	class="integriq-outlook-pane">
	<?php
	$config = json_encode(
		[
			'sourceId' => $_['sourceId'],
			'officeJs' => $_['officeJs'],
			'strings'  => $_['strings'],
		],
		(JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
	);
	?>
	<script type="application/json"><?php print_unescaped($config); ?></script>
	<h1><?php p($_['strings']['title']); ?></h1>
	<p><?php p($_['strings']['intro']); ?></p>
	<p class="integriq-outlook-pane__status" role="status" aria-live="polite"></p>
	<div class="integriq-outlook-pane__actions"></div>
</main>
