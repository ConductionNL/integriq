<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: EUPL-1.2
-->

<!--
  SourceFormDialog — the `form-dialog` replacement for the Source DETAIL page.

  The detail page has no `form-fields` slot, only `form-dialog`, so without
  this its Edit button opened the generic schema form with every field of the
  source schema, deprecated ones included. This renders the same CnFormDialog
  with SourceFormFields as its content, so the list page and the detail page
  edit a source through one form.
-->
<template>
	<CnFormDialog
		v-if="show"
		ref="dialog"
		:schema="schema"
		:item="item"
		:dialogTitle="t('integriq', 'Edit source')"
		:includeFields="includeFields"
		@confirm="onConfirm"
		@close="onClose">
		<template #form="scope">
			<SourceFormFields v-bind="scope" />
		</template>
	</CnFormDialog>
</template>

<script>
import { CnFormDialog } from '@conduction/nextcloud-vue'
import { t } from '@nextcloud/l10n'
import SourceFormFields from './SourceFormFields.vue'
import { ADVANCED_FIELDS, MAIN_FIELDS } from './sourceConfiguration.js'

export default {
	name: 'SourceFormDialog',

	components: { CnFormDialog, SourceFormFields },

	props: {
		/** Slot scope: whether the page wants the form dialog open. */
		show: { type: Boolean, default: false },
		/** Slot scope: the source being edited. */
		item: { type: Object, default: null },
		/** Slot scope: the source schema. */
		schema: { type: Object, default: null },
		/** Slot scope: saves through the page's own save path; resolves to a result. */
		confirm: { type: Function, default: null },
		/** Slot scope: closes the dialog. */
		close: { type: Function, default: null },
	},

	computed: {
		/**
		 * The fields the form shows: the main and the advanced ones, plus
		 * `configuration`, which the guided sections edit.
		 *
		 * @return {string[]} Field keys.
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		includeFields() {
			return [...MAIN_FIELDS, ...ADVANCED_FIELDS, 'configuration']
		},
	},

	methods: {
		t,

		/**
		 * Save through the page and hand the result back to the dialog, which
		 * stays locked (loading) until it gets one.
		 *
		 * @param {object} formData The edited source.
		 * @return {Promise<void>} Resolves once the save has settled.
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		async onConfirm(formData) {
			let result
			try {
				result = await this.confirm?.(formData)
			} catch (err) {
				result = {
					error: err?.message || t('integriq', 'Failed to save source'),
				}
			}
			this.$refs.dialog?.setResult(result ?? { success: true })
		},

		/**
		 * Close the dialog through the page.
		 *
		 * @spec exclude dialog close passthrough
		 */
		onClose() {
			this.close?.()
		},
	},
}
</script>
