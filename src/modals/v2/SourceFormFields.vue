<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  SourceFormFields — slotted override for CnFormDialog's `#form` content on the
  Sources index page. Mirrors the lib's auto-widget switch (the handful of
  widget types the `source` schema actually uses) and adds the brokered-
  credential authoring UX the lib cannot express declaratively:

    • A "Brokered credential (OpenRegister)" switch. When ON, an accessible
      NcSelect lists the credentials of the signed-in user from the OpenRegister
      credential broker (GET /apps/openregister/api/credentials). Picking one
      writes `configuration.authentication.credentialRef = { credentialId }`
      into the Source model (see sourceCredentialRef.js — the exact path the
      backend BrokeredCallService reads).

    • While brokered, the embedded-secret auth fields (apikey / secret /
      username / password / jwt / …) are hidden: the broker treats a
      credentialRef alongside a sibling secret under `authentication` as a
      hard 409 config error, so the UI must never let both be authored. The
      write helper also collapses `authentication` to `{ credentialRef }`
      only, guaranteeing no sibling ever reaches the backend.

    • Soft-fail: if the OR credentials endpoint 404s (broker absent / too old)
      the picker shows a note instead of crashing the editor.

  Wired by CnPageRenderer when the manifest declares
  `pages[].slots = { 'form-fields': 'SourceFormFields' }` (registry.js maps the
  name to this component). Follows the JobFormFields.vue precedent for the
  same slot on the Jobs page. Closes integriq#102.
-->
<template>
	<div class="cn-source-form-fields">
		<div
			v-for="field in visibleFields"
			:key="field.key"
			class="cn-source-form-fields__field">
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

		<!-- A payment source picks its provider here and checks its brokered
		     key before it goes live (messaging-payments-review D3). -->
		<PaymentProviderFields
			v-if="isPayment"
			class="cn-source-form-fields__field"
			:configuration="caseSystemConfiguration"
			@update:configuration="updateField('configuration', $event)" />

		<!-- Brokered-credential authoring block. -->
		<div class="cn-source-form-fields__field cn-source-form-fields__broker">
			<NcCheckboxRadioSwitch
				:modelValue="brokeredEnabled"
				type="switch"
				@update:modelValue="onToggleBrokered">
				{{ t('integriq', 'Brokered credential (OpenRegister)') }}
			</NcCheckboxRadioSwitch>
			<span class="cn-source-form-fields__helper">
				{{
					t(
						'integriq',
						'Reference a credential held by the OpenRegister credential broker instead of storing a secret on this source. The secret never enters Integriq.',
					)
				}}
			</span>

			<template v-if="brokeredEnabled">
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
	</div>
</template>

<script>
import { CnFieldHelper } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcCheckboxRadioSwitch, NcSelect } from '@nextcloud/vue'
import CaseSystemSourceFields from './CaseSystemSourceFields.vue'
import CtiSourceFields from './CtiSourceFields.vue'
import PaymentProviderFields from './PaymentProviderFields.vue'
import SchemaTextField from './SchemaTextField.vue'
import jsonFieldDrafts from '../../mixins/jsonFieldDrafts.js'
import {
	clearCredentialRef,
	EMBEDDED_SECRET_FIELDS,
	extractCredentialResults,
	isBrokered,
	isPerUser,
	mapCredentialOptions,
	perUserProviderOptions,
	readCredentialId,
	readPerUserProvider,
	writeCredentialRef,
	writePerUserRef,
} from './sourceCredentialRef.js'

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
	{ id: 'sms', label: 'SMS' },
	{ id: 'cti', label: 'Telephony (CTI)' },
	{ id: 'digitalPost', label: 'Digital post' },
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
		CnFieldHelper,
		CaseSystemSourceFields,
		CtiSourceFields,
		PaymentProviderFields,
	},

	mixins: [jsonFieldDrafts],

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
			/** Local mirror of the brokered switch; stays on after toggle even before a pick. */
			brokeredEnabled: isBrokered(this.formData),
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
		}
	},

	computed: {
		/**
		 * Schema fields to render — the embedded-secret auth fields drop out
		 * while brokered so the mutually-exclusive state can never be authored.
		 *
		 * @return {object[]} The visible field descriptors.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
		 */
		visibleFields() {
			if (!Array.isArray(this.fields)) return []
			// On a case-system or CTI source its own fields component owns the
			// configuration; a raw JSON editor beside it would hold a stale draft.
			const fields =
				this.isCaseSystem || this.isCti
					? this.fields.filter((field) => field.key !== 'configuration')
					: this.fields
			if (!this.brokeredEnabled) return fields
			return fields.filter(
				(field) => !EMBEDDED_SECRET_FIELDS.includes(field.key),
			)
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
		 * The configuration the case-system and payment fields edit, as an object.
		 *
		 * @return {object} The configuration.
		 * @spec exclude trivial projection of the form value, presentation only
		 */
		caseSystemConfiguration() {
			const configuration = this.formData?.configuration
			return configuration
				&& typeof configuration === 'object'
				&& !Array.isArray(configuration)
				? configuration
				: {}
		},

		/**
		 * Source-type options for the `type` select.
		 *
		 * @return {object[]} The select options.
		 * @spec exclude static enum options for the type select — presentation only
		 */
		typeOptions() {
			return SOURCE_TYPE_OPTIONS
		},

		/**
		 * The currently-selected `type` option (or a synthetic passthrough).
		 *
		 * @return {object|null} The selected option.
		 * @spec exclude trivial select-value projection — presentation only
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
		 * @spec openspec/changes/sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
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
		 * Keep the local switch honest if CnFormDialog swaps the edited object.
		 *
		 * @return {void}
		 * @spec exclude reactive-state sync passthrough
		 */
		formData() {
			this.brokeredEnabled = isBrokered(this.formData)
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
		if (this.brokeredEnabled) {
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
		 * Map a schema widget to an <input type>.
		 *
		 * @param {object} field The field descriptor.
		 * @return {string} The input type.
		 * @spec exclude presentation-only widget→input-type map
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
		 * @spec exclude trivial select write-back — presentation only
		 */
		onTypePick(option) {
			this.updateField('type', option?.id ?? null)
		},

		/**
		 * Toggle brokered mode. Turning it off clears the credentialRef; turning
		 * it on reveals the picker and loads the user's credentials.
		 *
		 * @param {boolean} value The new switch state.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
		 */
		onToggleBrokered(value) {
			this.brokeredEnabled = value
			if (!value) {
				this.updateField(
					'configuration',
					clearCredentialRef(this.formData?.configuration),
				)
				return
			}
			if (this.credentialOptions.length === 0 && !this.brokerUnavailable) {
				this.fetchCredentials()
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
		 * brokerUnavailable) on 404 / broker absence — never crashes the editor.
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
		 * @spec openspec/changes/sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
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
		 * @spec openspec/changes/sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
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
		 * @spec openspec/changes/sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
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

.cn-source-form-fields__callback-url {
	word-break: break-all;
	padding: 4px 8px;
	background: var(--color-background-dark);
	border-radius: var(--border-radius);
}

.cn-source-form-fields__note--warn {
	color: var(--color-warning-text, var(--color-error));
}
</style>
