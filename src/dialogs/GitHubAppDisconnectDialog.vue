<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  GitHubAppDisconnectDialog: confirms disconnecting the GitHub App from the
  GitHub App connection section on the Connections tab. It names the App and
  says what stops working, so nobody disconnects it by accident. Mounted
  while open; the library's confirm dialog draws the shell and the buttons.

  @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
-->
<template>
	<CnConfirmDialog
		:dialogTitle="t('integriq', 'Disconnect the GitHub App')"
		:message="message"
		variant="error"
		:confirmLabel="t('integriq', 'Disconnect')"
		data-testid="github-app-disconnect-dialog"
		@close="$emit('close')"
		@confirm="$emit('confirm')" />
</template>

<script>
import { CnConfirmDialog } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'

/**
 * The confirmation before the GitHub App is disconnected.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
 */
export default {
	name: 'GitHubAppDisconnectDialog',

	components: {
		CnConfirmDialog,
	},

	props: {
		app: {
			type: String,
			default: '',
		},
	},

	emits: ['close', 'confirm'],

	computed: {
		/** @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010 */
		message() {
			return t(
				'integriq',
				'integriq stops using {app}. Features that use this connection stop until you connect an App again. The App itself stays on GitHub.',
				{ app: this.app || t('integriq', 'the App') },
			)
		},
	},

	methods: {
		t,
	},
}
</script>
