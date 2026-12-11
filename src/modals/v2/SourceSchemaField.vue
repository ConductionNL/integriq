<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  SourceSchemaField: one schema-driven field of the Source editor. The widget
  switch SourceFormFields used inline, as its own component so the main
  section and "Advanced settings" render fields the same way.
-->
<template>
	<div class="cn-source-form-fields__field">
		<!-- Source `type` select (enum). Precedes the widget branches so a
		     schema-declared widget='text' cannot short-circuit it. -->
		<div
			v-if="field.key === 'type'"
			class="cn-source-form-fields__select-wrapper">
			<label
				:for="'cn-source-form-' + field.key"
				class="cn-source-form-fields__label">
				{{ field.label || t('integriq', 'Type')
				}}{{ field.required ? ' *' : '' }}
			</label>
			<NcSelect
				:inputId="'cn-source-form-' + field.key"
				:aria-label-combobox="field.label || t('integriq', 'Type')"
				:modelValue="selectedTypeOption"
				:options="typeOptions"
				:clearable="!field.required"
				:placeholder="t('integriq', 'Pick a source type')"
				@update:modelValue="onTypePick" />
			<CnFieldHelper
				:text="
					field.description
					|| t('integriq', 'The transport used to reach this source.')
				"
				:more="field.descriptionLong" />
		</div>

		<template
			v-else-if="
				field.widget === 'text'
				|| field.widget === 'email'
				|| field.widget === 'url'
				|| field.widget === 'date'
				|| field.widget === 'datetime'
			">
			<SchemaTextField
				:field="field"
				:value="formData[field.key]"
				:error="errors[field.key]"
				:type="textFieldType(field)"
				:placeholder="field.description"
				@update="updateField(field.key, $event)" />
		</template>

		<template v-else-if="field.widget === 'number'">
			<SchemaTextField
				:field="field"
				:value="formData[field.key]"
				:error="errors[field.key]"
				type="number"
				:placeholder="field.description"
				@update="
					updateField(field.key, $event !== '' ? Number($event) : null)
				" />
		</template>

		<div
			v-else-if="field.widget === 'textarea'"
			class="cn-source-form-fields__textarea-wrapper">
			<label
				:for="'cn-source-form-' + field.key"
				class="cn-source-form-fields__label">
				{{ field.label }}{{ field.required ? ' *' : '' }}
			</label>
			<textarea
				:id="'cn-source-form-' + field.key"
				class="cn-source-form-fields__textarea"
				:value="formData[field.key] || ''"
				:disabled="field.readOnly"
				:placeholder="field.description"
				rows="3"
				@input="updateField(field.key, $event.target.value)" />
			<CnFieldHelper
				:text="field.description"
				:more="field.descriptionLong"
				:error="errors[field.key]" />
		</div>

		<NcCheckboxRadioSwitch
			v-else-if="field.widget === 'checkbox'"
			:modelValue="!!formData[field.key]"
			:disabled="field.readOnly"
			type="switch"
			@update:modelValue="updateField(field.key, $event)">
			{{ field.label }}{{ field.required ? ' *' : '' }}
		</NcCheckboxRadioSwitch>

		<div
			v-else-if="field.widget === 'json'"
			class="cn-source-form-fields__textarea-wrapper">
			<label
				:for="'cn-source-form-' + field.key"
				class="cn-source-form-fields__label">
				{{ field.label }}{{ field.required ? ' *' : '' }}
			</label>
			<textarea
				:id="'cn-source-form-' + field.key"
				class="cn-source-form-fields__textarea cn-source-form-fields__textarea--code"
				:value="jsonStringFor(field)"
				:disabled="field.readOnly"
				spellcheck="false"
				rows="5"
				@input="onJsonInput(field, $event.target.value)" />
			<CnFieldHelper
				:text="field.description"
				:more="field.descriptionLong"
				:error="jsonErrors[field.key] || errors[field.key]" />
		</div>

		<template v-else>
			<SchemaTextField
				:field="field"
				:value="formData[field.key]"
				:error="errors[field.key]"
				:placeholder="field.description"
				@update="updateField(field.key, $event)" />
		</template>
	</div>
</template>

<script>
import { CnFieldHelper } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { NcCheckboxRadioSwitch, NcSelect } from '@nextcloud/vue'
import SchemaTextField from './SchemaTextField.vue'
import jsonFieldDrafts from '../../mixins/jsonFieldDrafts.js'

/**
 * Source transport types (the `source.type` enum). Listed explicitly so the
 * picker is stable regardless of whether the resolved field descriptor carries
 * the enum options, like JobFormFields' hardcoded jobClass list. `file` is not
 * offered: the engine reads nothing from it (#2216); a source that already has
 * it still shows it through selectedTypeOption's passthrough.
 */
const SOURCE_TYPE_OPTIONS = [
	{ id: 'api', label: 'API (REST/JSON)' },
	{ id: 'database', label: 'Database' },
	{ id: 'soap', label: 'SOAP' },
	{ id: 'dso', label: 'DSO' },
	{ id: 'case-system', label: 'Case system (ZGW)' },
	{ id: 'sms', label: 'SMS' },
	{ id: 'cti', label: 'Telephony (CTI)' },
	{ id: 'digitalPost', label: 'Digital post' },
]

export default {
	name: 'SourceSchemaField',

	components: { CnFieldHelper, NcCheckboxRadioSwitch, NcSelect, SchemaTextField },

	mixins: [jsonFieldDrafts],

	props: {
		/** The resolved field descriptor from CnFormDialog. */
		field: { type: Object, required: true },
		/** Reactive form data object owned by CnFormDialog. */
		formData: { type: Object, default: () => ({}) },
		/** Per-field error map from CnFormDialog. */
		errors: { type: Object, default: () => ({}) },
		/** Mutator forwarded from CnFormDialog: (key, value). */
		updateField: { type: Function, required: true },
	},

	computed: {
		/**
		 * Source-type options for the `type` select.
		 *
		 * @return {object[]} The select options.
		 * @spec exclude static enum options for the type select, presentation only
		 */
		typeOptions() {
			return SOURCE_TYPE_OPTIONS
		},

		/**
		 * The currently-selected `type` option (or a synthetic passthrough).
		 *
		 * @return {object|null} The selected option.
		 * @spec exclude trivial select-value projection, presentation only
		 */
		selectedTypeOption() {
			const current = this.formData?.type
			if (!current) return null
			return (
				this.typeOptions.find((option) => option.id === current) ?? {
					id: current,
					label: current,
				}
			)
		},
	},

	methods: {
		t,

		/**
		 * Map a schema widget to an <input type>.
		 *
		 * @param {object} field The field descriptor.
		 * @return {string} The input type.
		 * @spec exclude presentation-only widget to input-type map
		 */
		textFieldType(field) {
			if (field.widget === 'email') return 'email'
			if (field.widget === 'url') return 'url'
			if (field.widget === 'date') return 'date'
			if (field.widget === 'datetime') return 'datetime-local'
			return 'text'
		},

		/**
		 * Write the picked source `type`.
		 *
		 * @param {object} option The picked option.
		 * @return {void}
		 * @spec exclude trivial select write-back, presentation only
		 */
		onTypePick(option) {
			this.updateField('type', option?.id ?? null)
		},
	},
}
</script>

<style scoped>
.cn-source-form-fields__field {
	display: flex;
	flex-direction: column;
}

.cn-source-form-fields__label {
	font-weight: bold;
	margin-bottom: 4px;
}

.cn-source-form-fields__textarea-wrapper,
.cn-source-form-fields__select-wrapper {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.cn-source-form-fields__textarea {
	width: 100%;
	padding: 8px;
	font-family: var(--font-face, sans-serif);
	font-size: 14px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	resize: vertical;
}

.cn-source-form-fields__textarea--code {
	font-family: var(--font-face-monospace, monospace);
	font-size: 13px;
}
</style>
