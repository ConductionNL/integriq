<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  GitHubAppDisconnectDialog: confirms disconnecting the GitHub App from the
  GitHub App connection section on the Connections tab. It names the App and
  says what stops working, so nobody disconnects it by accident.

  @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
-->
<template>
	<NcDialog
		:open="open"
		:name="t('integriq', 'Disconnect the GitHub App')"
		:buttons="buttons"
		size="small"
		data-testid="github-app-disconnect-dialog"
		@update:open="onOpenChanged">
		<p data-testid="github-app-disconnect-text">
			{{
				t(
					'integriq',
					'integriq stops using {app}. Features that use this connection stop until you connect an App again. The App itself stays on GitHub.',
					{ app: app || t('integriq', 'the App') },
				)
			}}
		</p>
	</NcDialog>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcDialog } from '@nextcloud/vue'
import closableDialog from '../mixins/closableDialog.js'

/**
 * The confirmation before the GitHub App is disconnected.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
 */
export default {
	name: 'GitHubAppDisconnectDialog',

	components: {
		NcDialog,
	},

	mixins: [closableDialog],

	props: {
		open: {
			type: Boolean,
			default: false,
		},

		app: {
			type: String,
			default: '',
		},

		busy: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['close', 'confirm'],

	computed: {
		/** @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010 */
		buttons() {
			const confirmLabel = this.busy
				? t('integriq', 'Disconnecting…')
				: t('integriq', 'Disconnect')
			return [
				{
					label: t('integriq', 'Cancel'),
					disabled: this.busy,
					callback: () => this.close(),
				},
				{
					label: confirmLabel,
					variant: 'error',
					disabled: this.busy,
					callback: () => {
						this.$emit('confirm')
						return false
					},
				},
			]
		},
	},

	methods: {
		t,
	},
}
</script>
