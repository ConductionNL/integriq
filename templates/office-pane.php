<?php

/**
 * The Word and Excel task pane (office-document-intake-pane, REQ-ODI-001).
 *
 * A shell for src/office/pane.js: the pane's strings, translated on the
 * server. It shares the Outlook pane's stylesheet
 * and class names; the script does the rest.
 *
 * @var array $_ The template variables.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

script('integriq', 'integriq-officePane');
style('integriq', 'outlook-pane');
?>
<main id="integriq-office-pane"
	class="integriq-outlook-pane">
	<?php
	$config = json_encode(
		['strings' => $_['strings']],
		(JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
	);
	?>
	<script type="application/json"><?php print_unescaped($config); ?></script>
	<h1><?php p($_['strings']['title']); ?></h1>
	<p><?php p($_['strings']['intro']); ?></p>
	<label class="integriq-outlook-pane__field">
		<span><?php p($_['strings']['titleLabel']); ?></span>
		<input type="text" class="integriq-office-pane__title" maxlength="255">
	</label>
	<p class="integriq-outlook-pane__status" role="status" aria-live="polite"></p>
	<div class="integriq-outlook-pane__actions"></div>
</main>
