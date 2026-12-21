<?php

/**
 * The page that hands a provider app manifest to the provider.
 *
 * It posts the manifest to the provider's create page, at once when scripts
 * run, or on a click when they do not. The controller's content security
 * policy lets this one form post to the provider's origin; Nextcloud's own
 * pages may only post to themselves.
 *
 * @var array $_ The template variables.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

?>
<form id="integriq-app-registration" method="post" action="<?php p($_['action']); ?>">
	<input type="hidden" name="<?php p($_['field']); ?>" value="<?php p($_['manifest']); ?>">
	<button type="submit" aria-label="<?php p($_['continueLabel']); ?>"><?php p($_['continueLabel']); ?></button>
</form>
<script nonce="<?php p($_['cspNonce'] ?? ''); ?>">document.getElementById('integriq-app-registration').submit();</script>
