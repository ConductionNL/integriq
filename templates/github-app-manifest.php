<?php

/**
 * The page that hands integriq's GitHub App manifest to GitHub.
 *
 * It posts the manifest to GitHub's "Create GitHub App" page of the chosen
 * owner, at once when scripts run, or on a click when they do not. The
 * controller's content security policy lets this one form post to
 * https://github.com; Nextcloud's own pages may only post to themselves.
 *
 * @var array $_ The template variables.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

?>
<form id="integriq-github-app-manifest" method="post" action="<?php p($_['action']); ?>">
	<input type="hidden" name="manifest" value="<?php p($_['manifest']); ?>">
	<button type="submit" aria-label="<?php p($_['continueLabel']); ?>"><?php p($_['continueLabel']); ?></button>
</form>
<script nonce="<?php p($_['cspNonce'] ?? ''); ?>">document.getElementById('integriq-github-app-manifest').submit();</script>
