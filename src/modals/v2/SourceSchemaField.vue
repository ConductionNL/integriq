<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  SourceSchemaField — one schema-driven field of the Source editor: the
  widget switch SourceFormFields used inline, as its own component so the
  main section and "Advanced" render fields the same way.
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
			<NcTextField
				:label="field.label + (field.required ? ' *' : '')"
				:modelValue="
					formData[field.key] != null ? String(formData[field.key]) : ''
				"
				:error="!!errors[field.key]"
				:type="textFieldType(field)"
				:disabled="field.readOnly"
				:placeholder="field.description"
				@update:modelValue="(value) => updateField(field.key, value)" />
			<CnFieldHelper
				:text="field.description"
				:more="field.descriptionLong"
				:error="errors[field.key]" />
		</template>

		<template v-else-if="field.widget === 'number'">
			<NcTextField
				:label="field.label + (field.required ? ' *' : '')"
				:modelValue="
					formData[field.key] != null ? String(formData[field.key]) : ''
				"
				:error="!!errors[field.key]"
				type="number"
				:disabled="field.readOnly"
				:placeholder="field.description"
				@update:modelValue="
					(value) =>
						updateField(field.key, value !== '' ? Number(value) : null)
				" />
			<CnFieldHelper
				:text="field.description"
				:more="field.descriptionLong"
				:error="errors[field.key]" />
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
			@update:modelValue="(value) => updateField(field.key, value)">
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
				:error="jsonError || errors[field.key]" />
		</div>

		<template v-else>
			<NcTextField
				:label="field.label + (field.required ? ' *' : '')"
				:modelValue="
					formData[field.key] != null ? String(formData[field.key]) : ''
				"
				:error="!!errors[field.key]"
				:disabled="field.readOnly"
				:placeholder="field.description"
				@update:modelValue="(value) => updateField(field.key, value)" />
			<CnFieldHelper
				:text="field.description"
				:more="field.descriptionLong"
				:error="errors[field.key]" />
		</template>
	</div>
</template>

<script>
import { CnFieldHelper } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { NcCheckboxRadioSwitch, NcSelect, NcTextField } from '@nextcloud/vue'

/**
 * Source transport types (the `source.type` enum). Listed explicitly so the
 * picker is stable regardless of whether the resolved field descriptor carries
 * the enum options — mirrors JobFormFields' hardcoded jobClass list.
 */
const SOURCE_TYPE_OPTIONS = [
	{ id: 'api', label: 'API (REST/JSON)' },
	{ id: 'database', label: 'Database' },
	{ id: 'file', label: 'File' },
	{ id: 'soap', label: 'SOAP' },
	{ id: 'dso', label: 'DSO' },
	{ id: 'case-system', label: 'Case system (ZGW)' },
]

export default {
	name: 'SourceSchemaField',

	components: { CnFieldHelper, NcCheckboxRadioSwitch, NcSelect, NcTextField },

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

	data() {
		return {
			/** The json editor draft (an invalid intermediate string is held here). */
			jsonDraft: undefined,
			jsonError: '',
		}
	},

	computed: {
		/**
		 * @spec exclude schema-driven field widget; it only edits the form value it is given
		 */
		typeOptions() {
			return SOURCE_TYPE_OPTIONS
		},

		/**
		 * @spec exclude schema-driven field widget; it only edits the form value it is given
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
		 * @spec exclude schema-driven field widget; it only edits the form value it is given
		 */
		textFieldType(field) {
			if (field.widget === 'email') return 'email'
			if (field.widget === 'url') return 'url'
			if (field.widget === 'date') return 'date'
			if (field.widget === 'datetime') return 'datetime-local'
			return 'text'
		},

		/**
		 * @spec exclude schema-driven field widget; it only edits the form value it is given
		 */
		onTypePick(option) {
			this.updateField('type', option?.id ?? null)
		},

		/**
		 * @spec exclude schema-driven field widget; it only edits the form value it is given
		 */
		jsonStringFor(field) {
			if (this.jsonDraft !== undefined) return this.jsonDraft
			const raw = this.formData[field.key]
			if (raw === null || raw === undefined) return ''
			if (typeof raw === 'string') return raw
			try {
				return JSON.stringify(raw, null, 2)
			} catch {
				return String(raw)
			}
		},

		/**
		 * @spec exclude schema-driven field widget; it only edits the form value it is given
		 */
		onJsonInput(field, raw) {
			this.jsonDraft = raw
			const trimmed = raw.trim()
			if (trimmed.length === 0) {
				this.jsonError = ''
				this.updateField(field.key, null)
				return
			}
			try {
				const parsed = JSON.parse(trimmed)
				this.jsonError = ''
				this.updateField(field.key, parsed)
			} catch (parseErr) {
				this.jsonError = t('integriq', 'Invalid JSON: {message}', {
					message: parseErr.message,
				})
			}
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
