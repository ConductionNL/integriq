<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  KeyValueEditor — a list of name/value rows with add and remove, for the
  headers and query parameters of a source. Rows are kept locally so a row
  being typed (no name yet) does not disappear; the parent gets every change
  through `update:rows` and stores only rows that have a name.

  A value whose name looks like a secret (key, token, secret, password,
  authorization) is shown as a password field with a show toggle. It is still
  stored as typed: this hides it from someone looking over a shoulder, not
  from the API.
-->
<template>
	<fieldset class="cn-kv-editor">
		<legend class="cn-kv-editor__legend">
			{{ legend }}
		</legend>
		<p v-if="help" class="cn-kv-editor__help">
			{{ help }}
		</p>
		<div
			v-for="(row, index) in localRows"
			:key="index"
			class="cn-kv-editor__row">
			<NcTextField
				class="cn-kv-editor__key"
				:label="keyLabel"
				:modelValue="row.key"
				@update:modelValue="(value) => onChange(index, 'key', value)" />
			<NcPasswordField
				v-if="looksSecret(row.key)"
				class="cn-kv-editor__value"
				:label="valueLabel"
				:modelValue="row.value"
				autocomplete="off"
				@update:modelValue="(value) => onChange(index, 'value', value)" />
			<NcTextField
				v-else
				class="cn-kv-editor__value"
				:label="valueLabel"
				:modelValue="row.value"
				@update:modelValue="(value) => onChange(index, 'value', value)" />
			<NcButton
				variant="tertiary"
				:aria-label="
					t('integriq', 'Remove {name}', { name: row.key || valueLabel })
				"
				@click="onRemove(index)">
				<template #icon>
					<Delete :size="20" />
				</template>
			</NcButton>
		</div>
		<NcButton class="cn-kv-editor__add" @click="onAdd">
			<template #icon>
				<Plus :size="20" />
			</template>
			{{ addLabel }}
		</NcButton>
	</fieldset>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcPasswordField, NcTextField } from '@nextcloud/vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import Plus from 'vue-material-design-icons/Plus.vue'

/**
 * Names whose value is shown as a password field.
 *
 * @type {RegExp}
 */
const SECRET_NAME = /key|token|secret|passw|authoriz|credential/i

export default {
	name: 'KeyValueEditor',

	components: { NcButton, NcPasswordField, NcTextField, Delete, Plus },

	props: {
		/** The stored rows, `{ key, value }`. */
		rows: { type: Array, default: () => [] },
		legend: { type: String, required: true },
		help: { type: String, default: '' },
		keyLabel: { type: String, required: true },
		valueLabel: { type: String, required: true },
		addLabel: { type: String, required: true },
	},

	emits: ['update:rows'],

	data() {
		return {
			localRows: this.rows.map((row) => ({ ...row })),
		}
	},

	watch: {
		/**
		 * Take over rows changed elsewhere (another section adding a header),
		 * but never drop a row being typed that has no name yet.
		 *
		 * @param {Array} rows The stored rows.
		 * @return {void}
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		rows(rows) {
			const named = this.localRows.filter(
				(row) => String(row.key).trim() !== '',
			)
			if (JSON.stringify(named) !== JSON.stringify(rows)) {
				const unnamed = this.localRows.filter(
					(row) => String(row.key).trim() === '',
				)
				this.localRows = [...rows.map((row) => ({ ...row })), ...unnamed]
			}
		},
	},

	methods: {
		t,

		/**
		 * Whether a row's value is shown as a password field.
		 *
		 * @param {string} name The row name.
		 * @return {boolean} True for a secret-looking name.
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		looksSecret(name) {
			return SECRET_NAME.test(String(name ?? ''))
		},

		/**
		 * Change one cell.
		 *
		 * @param {number} index The row.
		 * @param {string} cell `key` or `value`.
		 * @param {string} value The new value.
		 * @return {void}
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		onChange(index, cell, value) {
			this.localRows[index] = { ...this.localRows[index], [cell]: value }
			this.emitRows()
		},

		/**
		 * Add an empty row.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		onAdd() {
			this.localRows.push({ key: '', value: '' })
		},

		/**
		 * Remove a row.
		 *
		 * @param {number} index The row.
		 * @return {void}
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		onRemove(index) {
			this.localRows.splice(index, 1)
			this.emitRows()
		},

		/**
		 * Hand the rows to the parent.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		emitRows() {
			this.$emit(
				'update:rows',
				this.localRows.map((row) => ({ ...row })),
			)
		},
	},
}
</script>

<style scoped>
.cn-kv-editor {
	display: flex;
	flex-direction: column;
	gap: 8px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, var(--border-radius));
	padding: 12px;
}

.cn-kv-editor__legend {
	font-weight: bold;
	padding: 0 4px;
}

.cn-kv-editor__help {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.cn-kv-editor__row {
	display: flex;
	gap: 8px;
	align-items: flex-end;
}

.cn-kv-editor__key {
	flex: 1 1 35%;
}

.cn-kv-editor__value {
	flex: 1 1 65%;
}

.cn-kv-editor__add {
	align-self: flex-start;
}
</style>
