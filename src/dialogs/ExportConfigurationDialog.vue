<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  ExportConfigurationDialog — export a configuration group to a redacted
  JSON file from the UI (connector-catalog-ui REQ-006), mounted once in
  ModalHost and opened via the Catalog page's "Export configuration"
  header action.

  Configuration groups are OpenRegister-native rows (lib/Db/Configuration
  in OR, served by /apps/openregister/api/configurations — NOT an object
  register/schema), so the picker lists them from that endpoint and the
  download hits integriq's POST /api/configurations/{id}/export,
  which wraps the existing ConfigurationService::exportConfiguration()
  (slug translation + REQ-005 credential redaction, unchanged).

  "Everything that writes into one register" lists OpenRegister's registers
  and downloads GET /api/registers/{id}/export: the endpoints and
  synchronizations that target the register, with the sources, mappings,
  rules and jobs they use, through the same redacting handlers (#2174 row
  plt-export).
-->
<template>
	<CnDialog
		:open="open"
		:name="t('integriq', 'Export configuration')"
		size="normal"
		data-testid="export-configuration-dialog"
		@update:open="onOpenChanged">
		<div class="oc-export-dialog">
			<div
				class="oc-export-dialog__scope"
				role="radiogroup"
				:aria-label="t('integriq', 'What to export')">
				<NcCheckboxRadioSwitch
					:modelValue="scope"
					value="configuration"
					name="oc-export-scope"
					type="radio"
					data-testid="export-scope-configuration"
					@update:modelValue="onScope">
					{{ t('integriq', 'A configuration group') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					:modelValue="scope"
					value="register"
					name="oc-export-scope"
					type="radio"
					data-testid="export-scope-register"
					@update:modelValue="onScope">
					{{ t('integriq', 'Everything that writes into one register') }}
				</NcCheckboxRadioSwitch>
			</div>

			<p v-if="scope === 'register'">
				{{
					t(
						'integriq',
						'Download the endpoints and synchronizations that write into one register, with the sources, mappings, rules and jobs they use. Credentials are always stripped from the export.',
					)
				}}
			</p>
			<p v-else>
				{{
					t(
						'integriq',
						'Download a configuration group as a slug-referenced JSON document. Credentials are always stripped from the export.',
					)
				}}
			</p>

			<NcSelect
				v-if="scope === 'register'"
				:modelValue="selectedRegister"
				:options="registerOptions"
				:loading="loadingRegisters"
				:inputLabel="t('integriq', 'Register')"
				:placeholder="t('integriq', 'Select a register')"
				label="label"
				data-testid="export-register-select"
				@update:modelValue="onSelectRegister" />

			<NcSelect
				v-else
				:modelValue="selected"
				:options="options"
				:loading="loading"
				:inputLabel="t('integriq', 'Configuration group')"
				:placeholder="t('integriq', 'Select a configuration group')"
				label="label"
				data-testid="export-configuration-select"
				@update:modelValue="onSelect" />

			<NcNoteCard
				v-if="scope === 'configuration' && options.length === 0 && !loading"
				type="info">
				{{
					t(
						'integriq',
						'No configuration groups found. Assign entities to a configuration first.',
					)
				}}
			</NcNoteCard>

			<NcNoteCard v-if="errorMessage" type="error">
				{{ errorMessage }}
			</NcNoteCard>

			<div class="oc-export-dialog__actions">
				<NcButton variant="tertiary" @click="close">
					{{ t('integriq', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="!chosen || exporting"
					data-testid="export-configuration-confirm"
					@click="runExport">
					{{ t('integriq', 'Export') }}
				</NcButton>
			</div>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcNoteCard,
	NcSelect,
} from '@nextcloud/vue'
import closableDialog from '../mixins/closableDialog.js'
import { downloadJson } from './downloadJson.js'

export default {
	name: 'ExportConfigurationDialog',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		CnDialog,
		NcNoteCard,
		NcSelect,
	},

	mixins: [closableDialog],

	props: {
		open: { type: Boolean, default: false },
	},

	emits: ['close'],

	data() {
		return {
			options: [],
			selected: null,
			loading: false,
			scope: 'configuration',
			registerOptions: [],
			selectedRegister: null,
			loadingRegisters: false,
			exporting: false,
			errorMessage: '',
		}
	},

	computed: {
		/**
		 * The choice the Export button acts on, for the current scope.
		 *
		 * @return {object|null} The chosen group or register.
		 * @spec openspec/specs/configuration-export-import/spec.md#scenario-exporting-what-writes-into-one-register-from-the-ui
		 */
		chosen() {
			return this.scope === 'register' ? this.selectedRegister : this.selected
		},
	},

	watch: {
		/**
		 * Resets the selection and re-lists configurations on open. Clearing
		 * `selected` matters: a retained selection from a previous open could
		 * be exported without the operator having chosen it in this session.
		 *
		 * @param {boolean} isOpen Whether the dialog is being shown.
		 * @return {void}
		 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-006--export-a-configuration-from-the-ui
		 */
		open(isOpen) {
			if (isOpen) {
				this.errorMessage = ''
				this.selected = null
				this.selectedRegister = null
				this.scope = 'configuration'
				this.fetchConfigurations()
			}
		},
	},

	methods: {
		/**
		 * List configuration groups from OR's native configurations endpoint.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-006--export-a-configuration-from-the-ui
		 */
		async fetchConfigurations() {
			this.loading = true
			try {
				const url = generateUrl('/apps/openregister/api/configurations')
				const { data } = await axios.get(url)
				const rows = data?.results || []
				this.options = rows.map((row) => ({
					id: row.uuid || row.id,
					label: row.title || row.name || row.uuid || String(row.id),
				}))
			} catch (err) {
				const detail = err?.response?.data?.error || err?.message || ''
				this.errorMessage =
					t('integriq', 'Could not load configuration groups')
					+ (detail ? `: ${detail}` : '')
			} finally {
				this.loading = false
			}
		},

		/**
		 * NcSelect selection relay.
		 *
		 * @param {object|null} option The chosen option.
		 * @return {void}
		 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-006--export-a-configuration-from-the-ui
		 */
		onSelect(option) {
			this.selected = option || null
		},

		/**
		 * Download the redacted export document for the selected group
		 * (REQ-006 — the endpoint is gated by the ADR-023
		 * `configuration.export` action).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/configuration-export-import/spec.md#scenario-exporting-a-configuration-from-the-ui-produces-a-redacted-downloadable-file
		 */
		async runExport() {
			if (this.scope === 'register') {
				return this.runRegisterExport()
			}
			if (!this.selected) {
				return
			}
			this.exporting = true
			this.errorMessage = ''
			try {
				const url = generateUrl(
					`/apps/integriq/api/configurations/${this.selected.id}/export`,
				)
				const { data } = await axios.post(url)
				downloadJson(`configuration-${this.selected.id}.json`, data)
				showSuccess(t('integriq', 'Configuration exported'))
				this.close()
			} catch (err) {
				const detail = err?.response?.data?.error || err?.message || ''
				this.errorMessage =
					t('integriq', 'Export failed') + (detail ? `: ${detail}` : '')
			} finally {
				this.exporting = false
			}
		},

		/**
		 * Switch between a configuration group and one register; the first
		 * switch to a register lists OpenRegister's registers.
		 *
		 * @param {string} value 'configuration' or 'register'.
		 * @return {void}
		 * @spec openspec/specs/configuration-export-import/spec.md#scenario-exporting-what-writes-into-one-register-from-the-ui
		 */
		onScope(value) {
			this.scope = value
			this.errorMessage = ''
			if (value === 'register' && this.registerOptions.length === 0) {
				this.fetchRegisters()
			}
		},

		/**
		 * List OpenRegister's registers for the register export.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/configuration-export-import/spec.md#scenario-exporting-what-writes-into-one-register-from-the-ui
		 */
		async fetchRegisters() {
			this.loadingRegisters = true
			try {
				const { data } = await axios.get(
					generateUrl('/apps/openregister/api/registers'),
					{ params: { _limit: 500 } },
				)
				this.registerOptions = (data?.results || []).map((row) => ({
					id: row.slug || row.uuid || String(row.id),
					label: row.title || row.slug || row.uuid || String(row.id),
				}))
			} catch (err) {
				const detail = err?.response?.data?.error || err?.message || ''
				this.errorMessage =
					t('integriq', 'Could not load registers')
					+ (detail ? `: ${detail}` : '')
			} finally {
				this.loadingRegisters = false
			}
		},

		/**
		 * NcSelect selection relay for the register.
		 *
		 * @param {object|null} option The chosen register.
		 * @return {void}
		 * @spec openspec/specs/configuration-export-import/spec.md#scenario-exporting-what-writes-into-one-register-from-the-ui
		 */
		onSelectRegister(option) {
			this.selectedRegister = option || null
		},

		/**
		 * Download what writes into the chosen register (endpoint gated by the
		 * same `configuration.export` action as the group export).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/configuration-export-import/spec.md#scenario-exporting-what-writes-into-one-register-from-the-ui
		 */
		async runRegisterExport() {
			if (!this.selectedRegister) {
				return
			}
			this.exporting = true
			this.errorMessage = ''
			try {
				const id = encodeURIComponent(this.selectedRegister.id)
				const { data } = await axios.get(
					generateUrl(`/apps/integriq/api/registers/${id}/export`),
				)
				downloadJson(`register-${this.selectedRegister.id}.json`, data)
				showSuccess(t('integriq', 'Register exported'))
				this.close()
			} catch (err) {
				const detail = err?.response?.data?.error || err?.message || ''
				this.errorMessage =
					t('integriq', 'Export failed') + (detail ? `: ${detail}` : '')
			} finally {
				this.exporting = false
			}
		},
	},
}
</script>

<style scoped>
.oc-export-dialog {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 4px 12px 12px;
}

.oc-export-dialog__scope {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.oc-export-dialog__actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
	margin-top: 8px;
}
</style>
