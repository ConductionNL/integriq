<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  SourceFormFields — slotted override for CnFormDialog's `#form` content on the
  Sources index page (registry.js maps the name to this component).

  A source's request settings live in `configuration` only (REQ-SDL-001), and
  this form edits them as fields a non-technical administrator can fill in:

    • the main fields: name, description, type, base URL, enabled;
    • Headers: a name/value list (an API key is a header like any other);
    • Login: none, Basic, an OAuth 2.0 or JWT token flow
      (`configuration.authentication`, sent through a Twig header), another
      token flow as JSON, or a credential from the OpenRegister credential
      broker (`configuration.authentication.credentialRef`);
    • Query parameters: a name/value list;
    • Advanced (collapsed): the few other settings the engine reads, and the
      rest of `configuration` as JSON.

  The deprecated top-level fields (headers, auth, apikey, authorizationHeader,
  username, password, secret, jwt, ...) and the runtime state the engine keeps
  on a source (circuit breaker, rate limits, last call, counts) are not shown.
  A case-system source keeps its own fields (CaseSystemSourceFields) and a
  digital post source its binding picker.
-->
<template>
	<div class="cn-source-form-fields">
		<SourceSchemaField
			v-for="field in mainFields"
			:key="field.key"
			:field="field"
			:formData="formData"
			:errors="errors"
			:updateField="updateField" />

		<!-- A case-system source is configured through its own fields: every
		     key ZgwCaseSystem reads, under the name it reads. -->
		<CaseSystemSourceFields
			v-if="isCaseSystem"
			class="cn-source-form-fields__field"
			:configuration="caseSystemConfiguration"
			@update:configuration="
				(configuration) => updateField('configuration', configuration)
			" />

		<!-- Digital post: the binding a source sends letters through.
		     Built from the registry over /api/digital-post/providers, never
		     from a list written here. A hardcoded picker goes stale in
		     silence: a binding added is invisible and a binding removed
		     leaves an option that saves a provider id nothing answers to,
		     and the first evidence either way is a letter nobody posted. -->
		<div v-if="showsDigitalPostPicker" class="cn-source-form-fields__field">
			<label
				for="cn-source-form-digitalpost-provider"
				class="cn-source-form-fields__label">
				{{ t('integriq', 'Digital post binding') }}
			</label>
			<NcSelect
				inputId="cn-source-form-digitalpost-provider"
				:inputLabel="t('integriq', 'Digital post binding')"
				:aria-label-combobox="t('integriq', 'Digital post binding')"
				:modelValue="selectedDigitalPostProvider"
				:options="digitalPostProviderOptions"
				:loading="digitalPostLoading"
				:clearable="true"
				:placeholder="t('integriq', 'Select a digital post binding')"
				@update:modelValue="onDigitalPostProviderPick" />
			<span class="cn-source-form-fields__helper">
				{{
					t(
						'integriq',
						'Which service this source posts letters through. Each binding asks for its own settings once you pick it.',
					)
				}}
			</span>
			<div
				v-if="!digitalPostLoading && digitalPostProviderOptions.length === 0"
				class="cn-source-form-fields__note">
				{{
					t(
						'integriq',
						'This instance has no digital post binding installed, so a letter cannot be sent from here yet.',
					)
				}}
			</div>
		</div>

		<!-- Request settings: everything a call to the source sends, all of it
		     in `configuration` (REQ-SDL-001). -->
		<template v-if="showsRequestSettings">
			<KeyValueEditor
				:rows="headerRows"
				:legend="t('integriq', 'Headers')"
				:help="
					t(
						'integriq',
						'Sent with every call to this source, including API keys. A value may use Twig, such as Bearer {{ oauthToken(source) }}.',
					)
				"
				:keyLabel="t('integriq', 'Header name')"
				:valueLabel="t('integriq', 'Value')"
				:addLabel="t('integriq', 'Add header')"
				@update:rows="(rows) => onPairs('headers', rows)" />

			<SourceLoginFields
				:configuration="configuration"
				@update:configuration="onConfiguration"
				@update:method="onLoginMethod">
				<template #broker>
					<div
						v-if="brokerUnavailable"
						class="cn-source-form-fields__note cn-source-form-fields__note--warn">
						{{
							t(
								'integriq',
								'The OpenRegister credential broker is not available (the openregister app is disabled or too old). Brokered credentials cannot be listed here.',
							)
						}}
					</div>
					<template v-else>
						<label
							for="cn-source-form-credentialref"
							class="cn-source-form-fields__label">
							{{ t('integriq', 'Credential') }}
						</label>
						<NcSelect
							inputId="cn-source-form-credentialref"
							:inputLabel="t('integriq', 'Brokered credential')"
							:aria-label-combobox="
								t('integriq', 'Brokered credential')
							"
							:modelValue="selectedCredential"
							:options="credentialOptions"
							:loading="credentialsLoading"
							:clearable="true"
							:placeholder="
								t('integriq', 'Select a brokered credential')
							"
							@update:modelValue="onCredentialPick" />
						<span class="cn-source-form-fields__helper">
							{{
								t(
									'integriq',
									'Reference a credential held by the OpenRegister credential broker instead of storing a secret on this source. The credential must allow the calling app "openconnector" in its allowedApps.',
								)
							}}
						</span>
						<div
							v-if="
								!credentialsLoading && credentialOptions.length === 0
							"
							class="cn-source-form-fields__note">
							{{
								t(
									'integriq',
									'You have no brokered credentials yet. Create one in OpenRegister first.',
								)
							}}
						</div>
					</template>
				</template>
			</SourceLoginFields>

			<KeyValueEditor
				:rows="queryRows"
				:legend="t('integriq', 'Query parameters')"
				:help="
					t(
						'integriq',
						'Added to the address of every call to this source.',
					)
				"
				:keyLabel="t('integriq', 'Parameter')"
				:valueLabel="t('integriq', 'Value')"
				:addLabel="t('integriq', 'Add parameter')"
				@update:rows="(rows) => onPairs('query', rows)" />
		</template>

		<details class="cn-source-form-fields__advanced">
			<summary class="cn-source-form-fields__summary">
				{{ t('integriq', 'Advanced settings') }}
			</summary>
			<div class="cn-source-form-fields__advanced-body">
				<SourceSchemaField
					v-for="field in advancedFields"
					:key="field.key"
					:field="field"
					:formData="formData"
					:errors="errors"
					:updateField="updateField" />
				<div v-if="!isCaseSystem" class="cn-source-form-fields__field">
					<label
						for="cn-source-form-other-configuration"
						class="cn-source-form-fields__label">
						{{ t('integriq', 'Other settings (JSON)') }}
					</label>
					<textarea
						id="cn-source-form-other-configuration"
						class="cn-source-form-fields__textarea cn-source-form-fields__textarea--code"
						rows="6"
						spellcheck="false"
						:value="otherConfigurationText"
						@input="onOtherConfiguration($event.target.value)" />
					<span
						class="cn-source-form-fields__helper"
						:class="{
							'cn-source-form-fields__helper--error':
								otherConfigurationError,
						}">
						{{
							otherConfigurationError
							|| t(
								'integriq',
								'Settings without their own field above, such as listMethod, cert or mock. Headers, query parameters and the login are not repeated here.',
							)
						}}
					</span>
				</div>
			</div>
		</details>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcSelect } from '@nextcloud/vue'
import CaseSystemSourceFields from './CaseSystemSourceFields.vue'
import KeyValueEditor from './KeyValueEditor.vue'
import SourceLoginFields from './SourceLoginFields.vue'
import SourceSchemaField from './SourceSchemaField.vue'
import {
	ADVANCED_FIELDS,
	asConfiguration,
	detectLoginMethod,
	MAIN_FIELDS,
	readPairs,
	unmanagedConfiguration,
	writePairs,
	writeUnmanagedConfiguration,
} from './sourceConfiguration.js'
import {
	clearCredentialRef,
	extractCredentialResults,
	mapCredentialOptions,
	readCredentialId,
	writeCredentialRef,
} from './sourceCredentialRef.js'

export default {
	name: 'SourceFormFields',

	components: {
		CaseSystemSourceFields,
		KeyValueEditor,
		NcSelect,
		SourceLoginFields,
		SourceSchemaField,
	},

	props: {
		/** Resolved field descriptors from CnFormDialog. */
		fields: { type: Array, default: () => [] },
		/** Reactive form data object owned by CnFormDialog. */
		formData: { type: Object, default: () => ({}) },
		/** Per-field error map from CnFormDialog. */
		errors: { type: Object, default: () => ({}) },
		/**
		 * Mutator forwarded from CnFormDialog. Signature: (key, value).
		 * Drives the dialog's reactivity + dirty tracking.
		 */
		updateField: { type: Function, required: true },
	},

	data() {
		return {
			/** True once the OR credentials endpoint has soft-failed (404 / broker absent). */
			brokerUnavailable: false,
			credentialOptions: [],
			credentialsLoading: false,
			/** Digital post bindings this instance carries, from the registry. */
			digitalPostProviders: [],
			digitalPostLoading: false,
			/** The "other settings" JSON draft (an invalid intermediate string is held here). */
			otherConfigurationDraft: undefined,
			otherConfigurationError: '',
		}
	},

	computed: {
		/**
		 * The main fields, in the order the form shows them.
		 *
		 * @return {object[]} The field descriptors.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		mainFields() {
			return this.pickFields(MAIN_FIELDS)
		},

		/**
		 * The fields under "Advanced".
		 *
		 * @return {object[]} The field descriptors.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		advancedFields() {
			return this.pickFields(ADVANCED_FIELDS)
		},

		/**
		 * The configuration as an object.
		 *
		 * @return {object} The configuration.
		 * @spec exclude trivial projection of the form value, presentation only
		 */
		configuration() {
			return asConfiguration(this.formData?.configuration)
		},

		/**
		 * Whether this is a case-system source, which gets its own fields.
		 *
		 * @return {boolean} True for a case-system source.
		 * @spec openspec/changes/case-system-operations-for-decidiq/specs/case-system-operations/spec.md#requirement-a-seeded-zgw-zaken-template-links-a-connection-at-once-req-cso-003
		 */
		isCaseSystem() {
			return String(this.formData?.type ?? '') === 'case-system'
		},

		/**
		 * Whether this source sends digital post, and so needs the picker.
		 *
		 * @return {boolean} True for a digital post source.
		 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
		 */
		showsDigitalPostPicker() {
			return String(this.formData?.type ?? '') === 'digitalPost'
		},

		/**
		 * Whether the headers, login and query parameters apply to this source.
		 *
		 * @return {boolean} True unless another section owns the configuration.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		showsRequestSettings() {
			return !this.isCaseSystem && !this.showsDigitalPostPicker
		},

		/**
		 * The configuration the case-system fields edit.
		 *
		 * @return {object} The configuration.
		 * @spec exclude trivial projection of the form value, presentation only
		 */
		caseSystemConfiguration() {
			return this.configuration
		},

		/**
		 * The headers as rows.
		 *
		 * @return {Array<{key: string, value: string}>} The rows.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		headerRows() {
			return readPairs(this.configuration, 'headers')
		},

		/**
		 * The query parameters as rows.
		 *
		 * @return {Array<{key: string, value: string}>} The rows.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		queryRows() {
			return readPairs(this.configuration, 'query')
		},

		/**
		 * The configuration without the parts that have their own fields, as JSON.
		 *
		 * @return {string} The JSON text.
		 * @spec exclude json-editor draft rendering, presentation only
		 */
		otherConfigurationText() {
			if (this.otherConfigurationDraft !== undefined)
				return this.otherConfigurationDraft
			const rest = unmanagedConfiguration(this.configuration)
			return Object.keys(rest).length === 0
				? ''
				: JSON.stringify(rest, null, 2)
		},

		/**
		 * The bindings this instance carries, as picker options.
		 *
		 * @return {object[]} The options.
		 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
		 */
		digitalPostProviderOptions() {
			return this.digitalPostProviders.map((provider) => ({
				id: provider.providerId,
				label: provider.providerId,
			}))
		},

		/**
		 * The option matching the written provider id, if this instance has it.
		 *
		 * A stored provider this instance does NOT carry is shown as itself,
		 * never silently cleared.
		 *
		 * @return {object|null} The selected option.
		 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
		 */
		selectedDigitalPostProvider() {
			const id = String(this.formData?.configuration?.provider ?? '')
			if (!id) return null
			return (
				this.digitalPostProviderOptions.find(
					(option) => option.id === id,
				) ?? { id, label: id }
			)
		},

		/**
		 * The credential option matching the written credentialId, if any.
		 *
		 * @return {object|null} The selected credential option.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
		 */
		selectedCredential() {
			const id = readCredentialId(this.formData)
			if (!id) return null
			return (
				this.credentialOptions.find((option) => option.id === id) ?? {
					id,
					label: id,
					name: id,
					provider: '',
				}
			)
		},
	},

	watch: {
		/**
		 * Load the pickers' options when the edited object or its type changes.
		 *
		 * @return {void}
		 * @spec exclude reactive-state sync passthrough
		 */
		formData() {
			this.otherConfigurationDraft = undefined
			if (
				this.showsDigitalPostPicker
				&& this.digitalPostProviders.length === 0
				&& !this.digitalPostLoading
			) {
				this.fetchDigitalPostProviders()
			}
		},
	},

	/**
	 * Preload the pickers' options so each resolves its current selection to a
	 * labelled option rather than to a bare id.
	 *
	 * @return {void}
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	created() {
		if (detectLoginMethod(this.configuration) === 'broker') {
			this.fetchCredentials()
		}

		if (this.showsDigitalPostPicker) {
			this.fetchDigitalPostProviders()
		}
	},

	methods: {
		t,

		/**
		 * The descriptors of the named fields, in that order, skipping absent ones.
		 *
		 * @param {string[]} keys The field keys.
		 * @return {object[]} The descriptors.
		 * @spec exclude presentation-only field selection
		 */
		pickFields(keys) {
			if (!Array.isArray(this.fields)) return []
			return keys
				.map((key) => this.fields.find((field) => field.key === key))
				.filter((field) => field !== undefined)
		},

		/**
		 * Store a new configuration.
		 *
		 * @param {object} configuration The configuration.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		onConfiguration(configuration) {
			this.updateField('configuration', configuration)
		},

		/**
		 * Store the headers or query parameters.
		 *
		 * @param {string} group `headers` or `query`.
		 * @param {Array<{key: string, value: string}>} rows The rows.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		onPairs(group, rows) {
			this.updateField(
				'configuration',
				writePairs(this.configuration, group, rows),
			)
		},

		/**
		 * Load the credentials when the broker is picked as the login.
		 *
		 * @param {string} method The picked login method.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
		 */
		onLoginMethod(method) {
			if (
				method === 'broker'
				&& this.credentialOptions.length === 0
				&& !this.brokerUnavailable
			) {
				this.fetchCredentials()
			}
		},

		/**
		 * Store the "other settings" JSON, keeping the parts that have their own fields.
		 *
		 * @param {string} raw The textarea text.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-sends-only-what-its-configuration-says-req-sdl-001
		 */
		onOtherConfiguration(raw) {
			this.otherConfigurationDraft = raw
			try {
				const parsed = raw.trim() === '' ? {} : JSON.parse(raw)
				if (
					parsed === null
					|| typeof parsed !== 'object'
					|| Array.isArray(parsed)
				) {
					throw new Error(t('integriq', 'expected an object'))
				}
				this.otherConfigurationError = ''
				this.updateField(
					'configuration',
					writeUnmanagedConfiguration(this.configuration, parsed),
				)
			} catch (error) {
				this.otherConfigurationError = t(
					'integriq',
					'Invalid JSON: {message}',
					{ message: error.message },
				)
			}
		},

		/**
		 * Write `configuration.authentication.credentialRef = { credentialId }`
		 * (or clear it when the picker is cleared).
		 *
		 * @param {object} option The picked credential option.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
		 */
		onCredentialPick(option) {
			if (option?.id) {
				this.updateField(
					'configuration',
					writeCredentialRef(
						this.formData?.configuration,
						String(option.id),
					),
				)
			} else {
				this.updateField(
					'configuration',
					clearCredentialRef(this.formData?.configuration),
				)
			}
		},

		/**
		 * Write the picked binding onto the source's configuration.
		 *
		 * @param {object|null} option The picked option, or null when cleared.
		 * @return {void}
		 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
		 */
		onDigitalPostProviderPick(option) {
			const configuration = { ...(this.formData?.configuration ?? {}) }
			configuration.provider = option?.id ?? ''
			this.updateField('configuration', configuration)
		},

		/**
		 * Ask the instance which digital post bindings it carries. Soft-fails to
		 * an empty list.
		 *
		 * @return {Promise<void>} Resolves once the bindings are loaded.
		 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
		 */
		async fetchDigitalPostProviders() {
			this.digitalPostLoading = true
			try {
				const response = await axios.get(
					generateUrl('/apps/integriq/api/digital-post/providers'),
				)
				const providers = response?.data?.providers
				this.digitalPostProviders = Array.isArray(providers) ? providers : []
			} catch (err) {
				this.digitalPostProviders = []
				// eslint-disable-next-line no-console
				console.warn(
					'[SourceFormFields] digital post provider fetch failed',
					err,
				)
			} finally {
				this.digitalPostLoading = false
			}
		},

		/**
		 * Load the signed-in user's brokered credentials. Soft-fails (sets
		 * brokerUnavailable) on 404 / broker absence, never crashes the editor.
		 *
		 * @return {Promise<void>} Resolves once the options are loaded.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-secret-hygiene-and-refusal-logging-for-brokered-calls-req-sbc-004
		 */
		async fetchCredentials() {
			this.credentialsLoading = true
			this.brokerUnavailable = false
			try {
				const response = await axios.get(
					generateUrl('/apps/openregister/api/credentials'),
				)
				this.credentialOptions = mapCredentialOptions(
					extractCredentialResults(response.data),
				)
			} catch (err) {
				this.brokerUnavailable = true
				this.credentialOptions = []
				// eslint-disable-next-line no-console
				console.warn(
					'[SourceFormFields] brokered-credential fetch failed',
					err,
				)
			} finally {
				this.credentialsLoading = false
			}
		},
	},
}
</script>

<style scoped>
.cn-source-form-fields {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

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

.cn-source-form-fields__helper {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}

.cn-source-form-fields__helper--error {
	color: var(--color-error);
}

.cn-source-form-fields__broker {
	gap: 6px;
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, var(--border-radius));
	background: var(--color-background-hover);
}

.cn-source-form-fields__note {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	margin-top: 4px;
}

.cn-source-form-fields__advanced {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, var(--border-radius));
	padding: 8px 12px;
}

.cn-source-form-fields__summary {
	font-weight: bold;
	cursor: pointer;
}

.cn-source-form-fields__advanced-body {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-top: 12px;
}

.cn-source-form-fields__note--warn {
	color: var(--color-warning-text, var(--color-error));
}
</style>
