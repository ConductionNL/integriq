<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  GitHubAppDisconnectDialog: confirms disconnecting the GitHub App from the
  GitHub App connection section on the Connections tab. It names the App and
  says what stops working, so nobody disconnects it by accident.

  @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
-->
<template>
	<CnDialog
		:open="open"
		:name="t('integriq', 'Disconnect the GitHub App')"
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

		<template #actions>
			<NcButton :disabled="busy" @click="$emit('close')">
				{{ t('integriq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="error"
				:disabled="busy"
				data-testid="github-app-disconnect-confirm"
				@click="$emit('confirm')">
				{{
					busy
						? t('integriq', 'Disconnecting…')
						: t('integriq', 'Disconnect')
				}}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { NcButton } from '@nextcloud/vue'

/**
 * The confirmation before the GitHub App is disconnected.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
 */
export default {
	name: 'GitHubAppDisconnectDialog',

	components: {
		CnDialog,
		NcButton,
	},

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

	methods: {
		t,
		/**
		 * Close when the dialog asks to close.
		 *
		 * @param {boolean} open Whether the dialog stays open.
		 * @return {void}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
		 */
		onOpenChanged(open) {
			if (!open) {
				this.$emit('close')
			}
		},
	},
}
</script>
