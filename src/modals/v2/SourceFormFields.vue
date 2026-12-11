<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  SourceFormFields: slotted override for CnFormDialog's `#form` content on the
  Sources index page, and the content of SourceFormDialog on the Source detail
  page (registry.js maps both names). It edits a source's request settings as
  fields an administrator can fill in, all written into `configuration`:

    • the main fields: name, description, type, base URL, enabled;
    • Headers: a name/value list (an API key is a header like any other);
    • Login: none, Basic, an OAuth 2.0 or JWT token flow
      (`configuration.authentication`, sent through a Twig header), another
      token flow as JSON, or a credential from the OpenRegister credential
      broker (`configuration.authentication.credentialRef`: one shared
      credential, or each user's own account, sources-per-user-oauth);
    • Query parameters: a name/value list;
    • Advanced settings (collapsed): the few other settings the engine reads,
      and the rest of `configuration` as JSON.

  The deprecated top-level login fields (headers, auth, apikey,
  authorizationHeader, username, password, secret, jwt, ...) are not shown. A
  case-system or CTI source keeps its own fields component, which owns the
  configuration; a payment, digital post or SMS source keeps its provider
  picker, whose credential is the brokered one under Login. Headers and query
  parameters are offered where the source makes plain HTTP calls.

  The broker soft-fails: if the OR credentials endpoint 404s (broker absent or
  too old) the picker shows a note instead of crashing the editor (integriq#102).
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
			@update:configuration="updateField('configuration', $event)" />

		<!-- A CTI source picks its telephony provider, maps the phone
		     system's event fields and names the KISS source callers are
		     looked up in (kcc-cti-adapter task 4). -->
		<CtiSourceFields
			v-if="isCti"
			class="cn-source-form-fields__field"
			:configuration="caseSystemConfiguration"
			:sourceId="savedSourceId"
			@update:configuration="updateField('configuration', $event)" />

		<!-- Request settings: everything a call to the source sends, all of it
		     in `configuration`. -->
		<KeyValueEditor
			v-if="showsRequestSettings"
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
			:configuration="caseSystemConfiguration"
			@update:configuration="updateField('configuration', $event)"
			@update:method="onLoginMethod">
			<template #broker>
				<span class="cn-source-form-fields__helper">
					{{
						t(
							'integriq',
							'Reference a credential held by the OpenRegister credential broker instead of storing a secret on this source. The secret never enters Integriq.',
						)
					}}
				</span>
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
					<!-- sources-per-user-oauth: each user's own account next to one shared credential. -->
					<NcCheckboxRadioSwitch
						:modelValue="perUserEnabled"
						type="switch"
						@update:modelValue="onTogglePerUser">
						{{ t('integriq', "Each user's own account") }}
					</NcCheckboxRadioSwitch>
					<template v-if="perUserEnabled">
						<label
							for="cn-source-form-peruser-provider"
							class="cn-source-form-fields__label">
							{{ t('integriq', 'Account provider') }}
						</label>
						<NcSelect
							inputId="cn-source-form-peruser-provider"
							:inputLabel="t('integriq', 'Account provider')"
							:aria-label-combobox="t('integriq', 'Account provider')"
							:modelValue="selectedPerUserProvider"
							:options="perUserProviders"
							:loading="perUserProvidersLoading"
							:clearable="false"
							:placeholder="
								t(
									'integriq',
									'Select the provider each user connects',
								)
							"
							@update:modelValue="onPerUserProviderPick" />
						<span class="cn-source-form-fields__helper">
							{{
								t(
									'integriq',
									"Every call is made with the signed-in user's own account at this provider. A user who has not connected one is asked to connect it; background jobs cannot call this source.",
								)
							}}
						</span>
					</template>
				</template>
				<template v-if="!brokerUnavailable && !perUserEnabled">
					<label
						for="cn-source-form-credentialref"
						class="cn-source-form-fields__label">
						{{ t('integriq', 'Credential') }}
					</label>
					<NcSelect
						inputId="cn-source-form-credentialref"
						:inputLabel="t('integriq', 'Brokered credential')"
						:aria-label-combobox="t('integriq', 'Brokered credential')"
						:modelValue="selectedCredential"
						:options="credentialOptions"
						:loading="credentialsLoading"
						:clearable="true"
						:placeholder="t('integriq', 'Select a brokered credential')"
						@update:modelValue="onCredentialPick" />
					<span class="cn-source-form-fields__helper">
						{{
							t(
								'integriq',
								'The credential must allow the calling app "openconnector" in its allowedApps. Note: the app that declared the credential may be a different one.',
							)
						}}
					</span>
					<div
						v-if="!credentialsLoading && credentialOptions.length === 0"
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
			v-if="showsRequestSettings"
			:rows="queryRows"
			:legend="t('integriq', 'Query parameters')"
			:help="
				t('integriq', 'Added to the address of every call to this source.')
			"
			:keyLabel="t('integriq', 'Parameter')"
			:valueLabel="t('integriq', 'Value')"
			:addLabel="t('integriq', 'Add parameter')"
			@update:rows="(rows) => onPairs('query', rows)" />

		<!-- A payment source picks its provider here and checks its brokered
		     key before it goes live (messaging-payments-review D3). -->
		<PaymentProviderFields
			v-if="isPayment"
			class="cn-source-form-fields__field"
			:configuration="caseSystemConfiguration"
			@update:configuration="updateField('configuration', $event)" />

		<div
			v-if="showsDigitalPostPicker || showsSmsPicker"
			class="cn-source-form-fields__field cn-source-form-fields__provider">
			<!-- Digital post: the binding a source sends letters through.
			     Built from the registry over /api/digital-post/providers, never
			     from a list written here. A hardcoded picker goes stale in
			     silence: a binding added is invisible and a binding removed
			     leaves an option that saves a provider id nothing answers to,
			     and the first evidence either way is a letter nobody posted. -->
			<template v-if="showsDigitalPostPicker">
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
					v-if="
						!digitalPostLoading
						&& digitalPostProviderOptions.length === 0
					"
					class="cn-source-form-fields__note">
					{{
						t(
							'integriq',
							'This instance has no digital post binding installed, so a letter cannot be sent from here yet.',
						)
					}}
				</div>
				<div
					v-for="postField in digitalPostProviderFields"
					:key="'digitalpost-' + postField.key"
					class="cn-source-form-fields__field">
					<SchemaTextField
						:field="postField"
						:value="formData?.configuration?.[postField.key] ?? null"
						:placeholder="postField.placeholder"
						@update="onSmsConfigInput(postField.key, $event)" />
				</div>
			</template>

			<!-- SMS: the provider a source of type sms sends through, built
			     from the registry over /api/sms/providers like the digital
			     post picker above. Picking one shows the settings that
			     provider reads; its credential is the brokered one above. -->
			<template v-if="showsSmsPicker">
				<label
					for="cn-source-form-sms-provider"
					class="cn-source-form-fields__label">
					{{ t('integriq', 'SMS provider') }}
				</label>
				<NcSelect
					inputId="cn-source-form-sms-provider"
					:inputLabel="t('integriq', 'SMS provider')"
					:aria-label-combobox="t('integriq', 'SMS provider')"
					:modelValue="selectedSmsProvider"
					:options="smsProviderOptions"
					:loading="smsLoading"
					:clearable="true"
					:placeholder="t('integriq', 'Select an SMS provider')"
					@update:modelValue="onSmsProviderPick" />
				<span class="cn-source-form-fields__helper">
					{{
						t(
							'integriq',
							'Which service this source sends text messages through. Its credential is the brokered credential above.',
						)
					}}
				</span>
				<div
					v-if="!smsLoading && smsProviderOptions.length === 0"
					class="cn-source-form-fields__note">
					{{
						t(
							'integriq',
							'This instance has no SMS provider installed, so a text message cannot be sent from here yet.',
						)
					}}
				</div>
				<div
					v-for="smsField in smsProviderFields"
					:key="'sms-' + smsField.key"
					class="cn-source-form-fields__field">
					<SchemaTextField
						:field="smsField"
						:value="formData?.configuration?.[smsField.key] ?? null"
						:placeholder="smsField.placeholder"
						@update="onSmsConfigInput(smsField.key, $event)" />
				</div>
				<template v-if="smsStatusCallback">
					<span class="cn-source-form-fields__label">
						{{ t('integriq', 'Status callback URL') }}
					</span>
					<code
						v-if="smsCallbackUrl"
						class="cn-source-form-fields__callback-url"
						>{{ smsCallbackUrl }}</code
					>
					<span class="cn-source-form-fields__helper">
						{{
							smsCallbackUrl
								? t(
										'integriq',
										'Enter this URL at the provider as the delivery report address, so delivery status reaches the SMS page.',
									)
								: t(
										'integriq',
										'Save the source to get its status callback URL.',
									)
						}}
					</span>
					<SchemaTextField
						v-if="smsStatusCallback.signed"
						:field="smsSigningKeyField"
						:value="formData?.configuration?.webhookSigningKey ?? null"
						type="password"
						@update="onSmsConfigInput('webhookSigningKey', $event)" />
				</template>
			</template>
		</div>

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
				<div v-if="!ownsConfiguration" class="cn-source-form-fields__field">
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
import { NcCheckboxRadioSwitch, NcSelect } from '@nextcloud/vue'
import CaseSystemSourceFields from './CaseSystemSourceFields.vue'
import CtiSourceFields from './CtiSourceFields.vue'
import KeyValueEditor from './KeyValueEditor.vue'
import PaymentProviderFields from './PaymentProviderFields.vue'
import SchemaTextField from './SchemaTextField.vue'
import SourceLoginFields from './SourceLoginFields.vue'
import SourceSchemaField from './SourceSchemaField.vue'
import {
	ADVANCED_FIELDS,
	asConfiguration,
	detectLoginMethod,
	HIDDEN_FIELDS,
	readPairs,
	unmanagedConfiguration,
	writePairs,
	writeUnmanagedConfiguration,
} from './sourceConfiguration.js'
import {
	clearCredentialRef,
	extractCredentialResults,
	isPerUser,
	mapCredentialOptions,
	perUserProviderOptions,
	readCredentialId,
	readPerUserProvider,
	writeCredentialRef,
	writePerUserRef,
} from './sourceCredentialRef.js'

/**
 * Source types that do not make plain HTTP calls of their own: their fields
 * component or provider owns the request, so headers and query parameters
 * are not offered.
 */
const TYPES_WITHOUT_REQUEST_SETTINGS = [
	'case-system',
	'cti',
	'digitalPost',
	'sms',
	'payment',
]

/**
 * Labels for the SMS provider settings the bindings' config schemas declare.
 * A key not listed here is shown under its own name.
 */
const SMS_FIELD_LABELS = {
	baseUrl: () => t('integriq', 'Base URL'),
	senderId: () => t('integriq', 'Sender'),
	accountSid: () => t('integriq', 'Account SID'),
}

/**
 * Settings the digital post picker never shows as a text field: set by the
 * picker, or by the certificate upload under Administration settings.
 */
const DIGITAL_POST_FIELDS_NOT_TYPED = ['provider', 'certificateRef']

/** Settings the SMS picker never shows as a text field: set by the picker, or by the credential picker. */
const SMS_FIELDS_NOT_TYPED = ['provider', 'authentication']

export default {
	name: 'SourceFormFields',

	components: {
		SchemaTextField,
		NcSelect,
		NcCheckboxRadioSwitch,
		CaseSystemSourceFields,
		CtiSourceFields,
		KeyValueEditor,
		PaymentProviderFields,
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
			/** Local mirror of the per-user switch (sources-per-user-oauth). */
			perUserEnabled: isPerUser(this.formData),
			perUserProviders: [],
			perUserProvidersLoading: false,
			/** Digital post bindings this instance carries, from the registry. */
			digitalPostProviders: [],
			digitalPostLoading: false,
			/** SMS bindings this instance carries, from the registry. */
			smsProviders: [],
			smsLoading: false,
			/** The "other settings" JSON draft (an invalid intermediate string is held here). */
			otherConfigurationDraft: undefined,
			otherConfigurationError: '',
		}
	},

	computed: {
		/**
		 * The schema fields of the main section, in the order the dialog gives
		 * them: everything but the advanced settings, `configuration` (edited
		 * through the guided sections) and the deprecated login fields.
		 *
		 * @return {object[]} The field descriptors.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		mainFields() {
			if (!Array.isArray(this.fields)) return []
			return this.fields.filter(
				(field) =>
					!HIDDEN_FIELDS.includes(field.key)
					&& !ADVANCED_FIELDS.includes(field.key),
			)
		},

		/**
		 * The schema fields under "Advanced settings", in ADVANCED_FIELDS order.
		 *
		 * @return {object[]} The field descriptors.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		advancedFields() {
			if (!Array.isArray(this.fields)) return []
			return ADVANCED_FIELDS.map((key) =>
				this.fields.find((field) => field.key === key),
			).filter((field) => field !== undefined)
		},

		/**
		 * Whether a fields component of the source's type owns the whole
		 * configuration, so a raw JSON editor beside it would hold a stale draft.
		 *
		 * @return {boolean} True for a case-system or CTI source.
		 * @spec openspec/changes/archive/2026-11-12-case-system-operations-for-decidiq/specs/case-system-operations/spec.md#requirement-a-seeded-zgw-zaken-template-links-a-connection-at-once-req-cso-003
		 */
		ownsConfiguration() {
			return this.isCaseSystem || this.isCti
		},

		/**
		 * Whether the headers and query parameters apply to this source.
		 *
		 * @return {boolean} True for a source that makes plain HTTP calls.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		showsRequestSettings() {
			return !TYPES_WITHOUT_REQUEST_SETTINGS.includes(
				String(this.formData?.type ?? ''),
			)
		},

		/**
		 * The headers as rows.
		 *
		 * @return {Array<{key: string, value: string}>} The rows.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		headerRows() {
			return readPairs(this.caseSystemConfiguration, 'headers')
		},

		/**
		 * The query parameters as rows.
		 *
		 * @return {Array<{key: string, value: string}>} The rows.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		queryRows() {
			return readPairs(this.caseSystemConfiguration, 'query')
		},

		/**
		 * The configuration without the parts that have their own fields, as JSON.
		 *
		 * @return {string} The JSON text.
		 * @spec exclude json-editor draft rendering, presentation only
		 */
		otherConfigurationText() {
			if (this.otherConfigurationDraft !== undefined) {
				return this.otherConfigurationDraft
			}
			const rest = unmanagedConfiguration(this.caseSystemConfiguration)
			return Object.keys(rest).length === 0
				? ''
				: JSON.stringify(rest, null, 2)
		},

		/**
		 * Whether this is a case-system source, which gets its own fields.
		 *
		 * @return {boolean} True for a case-system source.
		 * @spec openspec/changes/archive/2026-11-12-case-system-operations-for-decidiq/specs/case-system-operations/spec.md#requirement-a-seeded-zgw-zaken-template-links-a-connection-at-once-req-cso-003
		 */
		isCaseSystem() {
			return String(this.formData?.type ?? '') === 'case-system'
		},

		/**
		 * Whether this is a CTI source, which gets its own telephony fields.
		 *
		 * @return {boolean} True for a cti source.
		 * @spec openspec/changes/archive/2026-11-24-kcc-cti-adapter/specs/kiss-kcc-bridge/spec.md#requirement-a-telephony-provider-seam-with-a-verified-webhook-req-005
		 */
		isCti() {
			return String(this.formData?.type ?? '') === 'cti'
		},

		/**
		 * The id of the saved source, or empty before the first save.
		 *
		 * @return {string} The id.
		 * @spec openspec/changes/archive/2026-11-24-kcc-cti-adapter/specs/kiss-kcc-bridge/spec.md#requirement-a-telephony-provider-seam-with-a-verified-webhook-req-005
		 */
		savedSourceId() {
			const data = this.formData ?? {}
			return String(data['@self']?.id || data.id || data.uuid || '')
		},

		/**
		 * Whether this is a payment source, which gets the provider step.
		 *
		 * @return {boolean} True for a payment source.
		 * @spec openspec/changes/archive/2026-11-24-messaging-payments-review/specs/live-payment-providers/spec.md#requirement-a-payment-source-moves-to-a-live-provider-with-a-checked-key-req-prv-003
		 */
		isPayment() {
			return String(this.formData?.type ?? '') === 'payment'
		},

		/**
		 * The configuration as an object, for every section that edits it
		 * (the type's own fields, headers, login and query parameters).
		 *
		 * @return {object} The configuration.
		 * @spec exclude trivial projection of the form value, presentation only
		 */
		caseSystemConfiguration() {
			return asConfiguration(this.formData?.configuration)
		},

		/**
		 * The credential option matching the written credentialId, if any.
		 *
		 * @return {object|null} The selected credential option.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
		 */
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
		 * The text settings the picked digital post binding reads, from its config schema.
		 *
		 * Each binding describes its own settings, so the fields under the
		 * picker change with the pick and a binding added to the registry
		 * brings its fields without this form changing. A property's title is
		 * its label; a binding that gives none is shown under the key.
		 *
		 * @return {object[]} Field descriptors for SchemaTextField.
		 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
		 */
		digitalPostProviderFields() {
			const id = String(this.formData?.configuration?.provider ?? '')
			const provider = this.digitalPostProviders.find(
				(candidate) => candidate?.providerId === id,
			)
			const schema = provider?.configSchema
			const properties = schema?.properties
			if (!properties || typeof properties !== 'object') return []
			const required = Array.isArray(schema.required) ? schema.required : []
			return Object.entries(properties)
				.filter(
					([key, property]) =>
						!DIGITAL_POST_FIELDS_NOT_TYPED.includes(key)
						&& property?.type === 'string',
				)
				.map(([key, property]) => ({
					key,
					label:
						typeof property.title === 'string' && property.title !== ''
							? property.title
							: key,
					description:
						typeof property.description === 'string'
							? property.description
							: '',
					required: required.includes(key),
					placeholder:
						typeof property.default === 'string' ? property.default : '',
				}))
		},

		/**
		 * The option matching the written provider id, if this instance has it.
		 *
		 * A stored provider this instance does NOT carry is shown as itself
		 * with a note, never silently cleared: a source configured on another
		 * instance, or before a binding was removed, must read as "this is set
		 * to something not installed here" rather than as "nothing is set".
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
				) ?? {
					id,
					label: id,
				}
			)
		},

		/**
		 * The picker option of the per-user source's provider, or null.
		 *
		 * @return {object|null} The selected option.
		 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
		 */
		selectedPerUserProvider() {
			const id = readPerUserProvider(this.formData)
			if (!id) return null
			return (
				this.perUserProviders.find((option) => option.id === id) ?? {
					id,
					label: id,
				}
			)
		},

		/**
		 * Whether this source sends text messages, and so needs the SMS picker.
		 *
		 * @return {boolean} True for an SMS source.
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
		 */
		showsSmsPicker() {
			return String(this.formData?.type ?? '') === 'sms'
		},

		/**
		 * The SMS bindings this instance carries, as picker options.
		 *
		 * @return {object[]} The options, labelled with each binding's name.
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
		 */
		smsProviderOptions() {
			return this.smsProviders
				.filter(
					(provider) =>
						typeof provider?.providerId === 'string'
						&& provider.providerId !== '',
				)
				.map((provider) => ({
					id: provider.providerId,
					label: String(provider.name || provider.providerId),
				}))
		},

		/**
		 * The option matching the written provider id. A stored id this
		 * instance does not carry is shown as itself, never cleared.
		 *
		 * @return {object|null} The selected option.
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
		 */
		selectedSmsProvider() {
			const id = String(this.formData?.configuration?.provider ?? '')
			if (!id) return null
			return (
				this.smsProviderOptions.find((option) => option.id === id) ?? {
					id,
					label: id,
				}
			)
		},

		/**
		 * The text settings the picked SMS binding reads, from its config schema.
		 *
		 * @return {object[]} Field descriptors for SchemaTextField.
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
		 */
		smsProviderFields() {
			const id = String(this.formData?.configuration?.provider ?? '')
			const provider = this.smsProviders.find(
				(candidate) => candidate?.providerId === id,
			)
			const schema = provider?.configSchema
			const properties = schema?.properties
			if (!properties || typeof properties !== 'object') return []
			const required = Array.isArray(schema.required) ? schema.required : []
			return Object.entries(properties)
				.filter(
					([key, property]) =>
						!SMS_FIELDS_NOT_TYPED.includes(key)
						&& property?.type === 'string',
				)
				.map(([key, property]) => ({
					key,
					label: SMS_FIELD_LABELS[key] ? SMS_FIELD_LABELS[key]() : key,
					description:
						typeof property.description === 'string'
							? property.description
							: '',
					required: required.includes(key),
					placeholder:
						typeof property.default === 'string' ? property.default : '',
				}))
		},

		/**
		 * The picked SMS binding's status callback, or null when it takes none.
		 *
		 * @return {{signed: boolean}|null} Whether the vendor signs its callbacks.
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-vendor-delivery-status-reaches-the-stored-message-req-smsp-004
		 */
		smsStatusCallback() {
			const id = String(this.formData?.configuration?.provider ?? '')
			const provider = this.smsProviders.find(
				(candidate) => candidate?.providerId === id,
			)
			const callback = provider?.statusCallback
			if (!callback || typeof callback !== 'object') return null
			return { signed: callback.signed === true }
		},

		/**
		 * The absolute URL the vendor posts delivery status to, once the source has its token.
		 *
		 * @return {string} The URL, or an empty string before the first save.
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-vendor-delivery-status-reaches-the-stored-message-req-smsp-004
		 */
		smsCallbackUrl() {
			const provider = String(this.formData?.configuration?.provider ?? '')
			const token = String(
				this.formData?.configuration?.statusCallbackToken ?? '',
			)
			if (!provider || !/^[A-Za-z0-9]+$/.test(token)) return ''
			const path = generateUrl(
				'/apps/integriq/api/sms/'
					+ encodeURIComponent(provider)
					+ '/status/'
					+ token,
			)
			return window.location.origin + path
		},

		/**
		 * The signing key field: typed in clear, stored encrypted.
		 *
		 * @return {object} The field descriptor.
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-vendor-delivery-status-reaches-the-stored-message-req-smsp-004
		 */
		smsSigningKeyField() {
			return {
				key: 'webhookSigningKey',
				label: t('integriq', 'Callback signing key'),
				description: t(
					'integriq',
					'The key the provider signs its delivery reports with (for Twilio, the auth token). It is stored encrypted; leave it empty to keep the stored key.',
				),

				required: false,
			}
		},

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
		 * Keep the local state honest if CnFormDialog swaps the edited object.
		 *
		 * @return {void}
		 * @spec exclude reactive-state sync passthrough
		 */
		formData() {
			this.otherConfigurationDraft = undefined
			this.perUserEnabled = isPerUser(this.formData)

			// The type can be switched after the form opened. Without this the
			// picker would render with an empty list and read as "no binding
			// installed" on an instance that has three.
			if (
				this.showsDigitalPostPicker
				&& this.digitalPostProviders.length === 0
				&& !this.digitalPostLoading
			) {
				this.fetchDigitalPostProviders()
			}

			if (
				this.showsSmsPicker
				&& this.smsProviders.length === 0
				&& !this.smsLoading
			) {
				this.fetchSmsProviders()
			}
		},

		/**
		 * Load the bindings when the type is switched to digital post in place.
		 *
		 * The dialog writes the picked type onto the edited object rather than
		 * swapping it, so the `formData` watcher above never fires for a type
		 * picked in the form, and the picker read "No results" on an instance
		 * carrying three bindings. The computed flag follows the field itself.
		 *
		 * @param {boolean} shows Whether the picker is now shown.
		 * @return {void}
		 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
		 */
		showsDigitalPostPicker(shows) {
			if (
				shows
				&& this.digitalPostProviders.length === 0
				&& !this.digitalPostLoading
			) {
				this.fetchDigitalPostProviders()
			}
		},

		/**
		 * Load the SMS providers when the type is switched to SMS in place.
		 *
		 * Same reason as the digital post watcher: a type picked in the form is
		 * written onto the edited object, which the `formData` watcher misses.
		 *
		 * @param {boolean} shows Whether the picker is now shown.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
		 */
		showsSmsPicker(shows) {
			if (shows && this.smsProviders.length === 0 && !this.smsLoading) {
				this.fetchSmsProviders()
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
		if (detectLoginMethod(this.caseSystemConfiguration) === 'broker') {
			this.fetchCredentials()
		}

		if (this.perUserEnabled) {
			this.fetchPerUserProviders()
		}

		if (this.showsDigitalPostPicker) {
			this.fetchDigitalPostProviders()
		}

		if (this.showsSmsPicker) {
			this.fetchSmsProviders()
		}
	},

	methods: {
		t,

		/**
		 * Store the headers or query parameters.
		 *
		 * @param {string} group `headers` or `query`.
		 * @param {Array<{key: string, value: string}>} rows The rows.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		onPairs(group, rows) {
			this.updateField(
				'configuration',
				writePairs(this.caseSystemConfiguration, group, rows),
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
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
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
					writeUnmanagedConfiguration(
						this.caseSystemConfiguration,
						parsed,
					),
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
		 * Load the signed-in user's brokered credentials. Soft-fails (sets
		 * brokerUnavailable) on 404 / broker absence, never crashes the editor.
		 *
		 * @return {Promise<void>} Resolves once the options are loaded.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-secret-hygiene-and-refusal-logging-for-brokered-calls-req-sbc-004
		 */
		/**
		 * Write the picked binding onto the source's configuration.
		 *
		 * @param {object|null} option The picked option, or null when cleared.
		 *
		 * @return {void}
		 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
		 */
		onDigitalPostProviderPick(option) {
			const configuration = { ...(this.formData?.configuration ?? {}) }
			configuration.provider = option?.id ?? ''
			this.updateField('configuration', configuration)
		},

		/**
		 * Ask the instance which digital post bindings it carries.
		 *
		 * Soft-fails to an empty list, like the credential fetch above: an
		 * instance without the endpoint shows "no binding installed", which is
		 * true, rather than tearing down the editor.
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
		 * Switch between one shared credential and each user's own account.
		 * Either way the other reference is cleared, so a source never carries both.
		 *
		 * @param {boolean} value The new switch state.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
		 */
		onTogglePerUser(value) {
			this.perUserEnabled = value
			this.updateField(
				'configuration',
				clearCredentialRef(this.formData?.configuration),
			)
			if (value && this.perUserProviders.length === 0) {
				this.fetchPerUserProviders()
			}
		},

		/**
		 * Write `credentialRef = { provider, perUser: true }` for the picked provider.
		 *
		 * @param {object|null} option The picked provider option.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
		 */
		onPerUserProviderPick(option) {
			if (!option?.id) return
			this.updateField(
				'configuration',
				writePerUserRef(this.formData?.configuration, String(option.id)),
			)
		},

		/**
		 * Load the broker catalogue's OAuth 2.0 providers; only those can back a per-user source.
		 *
		 * @return {Promise<void>} Resolves once the options are loaded.
		 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
		 */
		async fetchPerUserProviders() {
			this.perUserProvidersLoading = true
			try {
				const response = await axios.get(
					generateUrl('/apps/openregister/api/credentials/providers'),
				)
				this.perUserProviders = perUserProviderOptions(
					response.data?.results ?? response.data,
				)
			} catch (err) {
				this.perUserProviders = []
				// eslint-disable-next-line no-console
				console.warn(
					'[SourceFormFields] provider catalogue fetch failed',
					err,
				)
			} finally {
				this.perUserProvidersLoading = false
			}
		},

		/**
		 * Write the picked SMS binding onto the source's configuration.
		 *
		 * @param {object|null} option The picked option, or null when cleared.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
		 */
		onSmsProviderPick(option) {
			const configuration = { ...(this.formData?.configuration ?? {}) }
			configuration.provider = option?.id ?? ''
			this.updateField('configuration', configuration)
		},

		/**
		 * Write one typed SMS setting onto the source's configuration; an emptied one is removed.
		 *
		 * @param {string} key The configuration key.
		 * @param {string} value The typed value.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
		 */
		onSmsConfigInput(key, value) {
			const configuration = { ...(this.formData?.configuration ?? {}) }
			if (value === '' || value === null || value === undefined) {
				delete configuration[key]
			} else {
				configuration[key] = value
			}
			this.updateField('configuration', configuration)
		},

		/**
		 * Ask the instance which SMS bindings it carries. Soft-fails to an empty list.
		 *
		 * @return {Promise<void>} Resolves once the bindings are loaded.
		 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
		 */
		async fetchSmsProviders() {
			this.smsLoading = true
			try {
				const response = await axios.get(
					generateUrl('/apps/integriq/api/sms/providers'),
				)
				const providers = response?.data?.providers
				this.smsProviders = Array.isArray(providers) ? providers : []
			} catch (err) {
				this.smsProviders = []
				// eslint-disable-next-line no-console
				console.warn('[SourceFormFields] SMS provider fetch failed', err)
			} finally {
				this.smsLoading = false
			}
		},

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
				// 404 → the broker (or the whole openregister app) isn't there;
				// any other error also degrades to the soft-fail note rather than
				// tearing down the editor.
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

.cn-source-form-fields__provider {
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

.cn-source-form-fields__callback-url {
	word-break: break-all;
	padding: 4px 8px;
	background: var(--color-background-dark);
	border-radius: var(--border-radius);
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
