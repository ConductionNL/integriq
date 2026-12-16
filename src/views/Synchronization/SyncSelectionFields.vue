<!--
  SPDX-FileCopyrightText: 2026 Conduction B.V.
  SPDX-License-Identifier: EUPL-1.2

  SyncSelectionFields: the selection a synchronization imports (collection,
  language, text filter), for a synchronization that declares where those sit
  on its source's items in `sourceConfig.selectionFields`. What is typed here
  is stored as the synchronization's `conditions` (selectionConditions.js), so
  the selection stays with this install when a connector set is shared.
-->
<template>
	<fieldset class="cn-sync-selection" data-testid="sync-selection">
		<legend class="cn-sync-selection__title">
			{{ t('integriq', 'Selection') }}
		</legend>
		<p class="cn-sync-selection__hint">
			{{
				t(
					'integriq',
					'Only items that match every filled field are imported. Leave a field empty to import everything for it.',
				)
			}}
		</p>
		<NcTextField
			v-for="field in fields"
			:key="field.kind"
			:label="labelOf(field.kind)"
			:helperText="hintOf(field.kind)"
			:modelValue="values[field.kind] || ''"
			:data-testid="'sync-selection-' + field.kind"
			@update:modelValue="(text) => onInput(field.kind, text)" />
	</fieldset>
</template>

<script>
import { NcTextField } from '@nextcloud/vue'

export default {
	name: 'SyncSelectionFields',

	components: { NcTextField },

	props: {
		/** The declared fields (selectionFieldsOf), in form order. */
		fields: {
			type: Array,
			required: true,
		},

		/** What is typed, by field kind. */
		values: {
			type: Object,
			default: () => ({}),
		},
	},

	emits: ['update:values'],

	methods: {
		/**
		 * @param {string} kind The field kind.
		 * @return {string} Its label.
		 */
		labelOf(kind) {
			if (kind === 'collection') return this.t('integriq', 'Collections')
			if (kind === 'language') return this.t('integriq', 'Languages')
			return this.t('integriq', 'Text filter')
		},

		/**
		 * @param {string} kind The field kind.
		 * @return {string} Its hint.
		 */
		hintOf(kind) {
			if (kind === 'collection')
				return this.t(
					'integriq',
					'One or more collection names, separated by commas',
				)
			if (kind === 'language')
				return this.t(
					'integriq',
					'One or more language codes, such as nl, en',
				)
			return this.t(
				'integriq',
				'Text in the title or description; capitals count',
			)
		},

		/**
		 * @param {string} kind  The field kind.
		 * @param {string} value What is typed now.
		 */
		onInput(kind, value) {
			this.$emit('update:values', { ...this.values, [kind]: value })
		},
	},
}
</script>

<style scoped>
.cn-sync-selection {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin: 0 0 16px;
	padding: 0;
	border: none;
}

.cn-sync-selection__title {
	font-weight: bold;
	padding: 0;
}

.cn-sync-selection__hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
}
</style>
