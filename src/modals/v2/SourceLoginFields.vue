<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  SourceLoginFields: how a source logs in, written into `configuration`
  (REQ-SDL-001). One method at a time:

    • None.
    • Basic login: `configuration.auth = [username, password]`.
    • OAuth 2.0 / JWT: `configuration.authentication`. The token is sent by a
      header that renders it through Twig (`Bearer {{ oauthToken(source) }}`);
      picking the method adds that header when there is none.
    • Other token flow: `configuration.authentication` as JSON.
    • Credential broker: the `broker` slot (SourceFormFields owns the picker).

  An API key is not a method here: it is a header like any other, in the
  headers list. Secrets are stored as typed for now; a reference to the
  authentication configuration or to a keepiq secret replaces them once the
  credential broker can read those.
-->
<template>
	<fieldset class="cn-source-login">
		<legend class="cn-source-login__legend">
			{{ t('integriq', 'Login') }}
		</legend>
		<label for="cn-source-login-method" class="cn-source-login__label">
			{{ t('integriq', 'How this source logs in') }}
		</label>
		<NcSelect
			inputId="cn-source-login-method"
			:aria-label-combobox="t('integriq', 'How this source logs in')"
			:modelValue="selectedMethod"
			:options="methodOptions"
			:clearable="false"
			@update:modelValue="onMethodPick" />
		<p class="cn-source-login__help">
			{{
				t(
					'integriq',
					'An API key is sent as a header: add it under Headers, with the header name the source expects.',
				)
			}}
		</p>

		<template v-if="method === 'basic'">
			<NcTextField
				:label="t('integriq', 'Username')"
				:modelValue="basicLogin[0]"
				autocomplete="off"
				@update:modelValue="(value) => onBasic(value, basicLogin[1])" />
			<NcPasswordField
				:label="t('integriq', 'Password')"
				:modelValue="basicLogin[1]"
				autocomplete="new-password"
				@update:modelValue="(value) => onBasic(basicLogin[0], value)" />
		</template>

		<template v-else-if="method === 'oauth'">
			<label for="cn-source-login-grant" class="cn-source-login__label">
				{{ t('integriq', 'Grant type') }}
			</label>
			<NcSelect
				inputId="cn-source-login-grant"
				:aria-label-combobox="t('integriq', 'Grant type')"
				:modelValue="optionFor(grantOptions, authentication.grant_type)"
				:options="grantOptions"
				:clearable="false"
				@update:modelValue="
					(option) => onAuthentication('grant_type', option.id)
				" />
			<NcTextField
				:label="t('integriq', 'Token URL')"
				type="url"
				:modelValue="text('tokenUrl')"
				@update:modelValue="
					(value) => onAuthentication('tokenUrl', value)
				" />
			<NcTextField
				:label="t('integriq', 'Client ID')"
				:modelValue="text('client_id')"
				@update:modelValue="
					(value) => onAuthentication('client_id', value)
				" />
			<NcPasswordField
				:label="t('integriq', 'Client secret')"
				:modelValue="text('client_secret')"
				autocomplete="new-password"
				@update:modelValue="
					(value) => onAuthentication('client_secret', value)
				" />
			<NcTextField
				:label="t('integriq', 'Scope')"
				:modelValue="text('scope')"
				@update:modelValue="(value) => onAuthentication('scope', value)" />
			<label for="cn-source-login-client-auth" class="cn-source-login__label">
				{{ t('integriq', 'Send the client ID and secret') }}
			</label>
			<NcSelect
				inputId="cn-source-login-client-auth"
				:aria-label-combobox="t('integriq', 'Send the client ID and secret')"
				:modelValue="
					optionFor(clientAuthOptions, authentication.authentication)
				"
				:options="clientAuthOptions"
				:clearable="false"
				@update:modelValue="
					(option) => onAuthentication('authentication', option.id)
				" />
			<template v-if="authentication.grant_type === 'password'">
				<NcTextField
					:label="t('integriq', 'Username')"
					:modelValue="text('username')"
					autocomplete="off"
					@update:modelValue="
						(value) => onAuthentication('username', value)
					" />
				<NcPasswordField
					:label="t('integriq', 'Password')"
					:modelValue="text('password')"
					autocomplete="new-password"
					@update:modelValue="
						(value) => onAuthentication('password', value)
					" />
			</template>
			<NcTextField
				:label="t('integriq', 'Token field in the response (optional)')"
				:modelValue="text('tokenLocation')"
				placeholder="access_token"
				@update:modelValue="
					(value) =>
						onAuthentication(
							'tokenLocation',
							value === '' ? undefined : value,
						)
				" />
			<p class="cn-source-login__help">
				{{ oauthHelp }}
			</p>
		</template>

		<template v-else-if="method === 'jwt'">
			<label for="cn-source-login-algorithm" class="cn-source-login__label">
				{{ t('integriq', 'Signing algorithm') }}
			</label>
			<NcSelect
				inputId="cn-source-login-algorithm"
				:aria-label-combobox="t('integriq', 'Signing algorithm')"
				:modelValue="optionFor(algorithmOptions, authentication.algorithm)"
				:options="algorithmOptions"
				:clearable="false"
				@update:modelValue="
					(option) => onAuthentication('algorithm', option.id)
				" />
			<NcPasswordField
				:label="
					usesKeyPair
						? t('integriq', 'Private key (base64-encoded PEM)')
						: t('integriq', 'Shared secret')
				"
				:modelValue="text('secret')"
				autocomplete="new-password"
				@update:modelValue="(value) => onAuthentication('secret', value)" />
			<label for="cn-source-login-payload" class="cn-source-login__label">
				{{ t('integriq', 'Token contents (JSON, Twig allowed)') }}
			</label>
			<textarea
				id="cn-source-login-payload"
				class="cn-source-login__code"
				rows="4"
				spellcheck="false"
				:value="text('payload')"
				@input="onAuthentication('payload', $event.target.value)" />
			<p class="cn-source-login__help">
				{{ jwtHelp }}
			</p>
		</template>

		<template v-else-if="method === 'other'">
			<NcTextField
				v-if="hasUsername"
				:label="t('integriq', 'Username')"
				:modelValue="text('username')"
				autocomplete="off"
				@update:modelValue="onOtherUsername" />
			<label for="cn-source-login-other" class="cn-source-login__label">
				{{ t('integriq', 'Token flow settings (JSON)') }}
			</label>
			<textarea
				id="cn-source-login-other"
				class="cn-source-login__code"
				rows="6"
				spellcheck="false"
				:value="otherDraft"
				@input="onOther($event.target.value)" />
			<p
				v-if="otherError"
				class="cn-source-login__help cn-source-login__help--error">
				{{ otherError }}
			</p>
		</template>

		<slot v-else-if="method === 'broker'" name="broker" />
	</fieldset>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcPasswordField, NcSelect, NcTextField } from '@nextcloud/vue'
import {
	asConfiguration,
	detectLoginMethod,
	switchLoginMethod,
	writeAuthenticationValue,
	writeBasicLogin,
} from './sourceConfiguration.js'

export default {
	name: 'SourceLoginFields',

	components: { NcPasswordField, NcSelect, NcTextField },

	props: {
		/** The source configuration. */
		configuration: { type: Object, default: () => ({}) },
	},

	emits: ['update:configuration', 'update:method'],

	data() {
		const method = detectLoginMethod(this.configuration)
		return {
			method,
			otherDraft: JSON.stringify(
				asConfiguration(this.configuration).authentication ?? {},
				null,
				2,
			),

			otherError: '',
		}
	},

	computed: {
		/**
		 * @spec exclude select options and help text, presentation only
		 */
		methodOptions() {
			return [
				{ id: 'none', label: t('integriq', 'No login') },
				{
					id: 'basic',
					label: t('integriq', 'Username and password (Basic)'),
				},
				{ id: 'oauth', label: t('integriq', 'OAuth 2.0 token') },
				{ id: 'jwt', label: t('integriq', 'Signed JWT') },
				{ id: 'other', label: t('integriq', 'Other token flow') },
				{
					id: 'broker',
					label: t('integriq', 'Credential from the credential broker'),
				},
			]
		},

		/**
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		selectedMethod() {
			return this.optionFor(this.methodOptions, this.method)
		},

		/**
		 * @spec exclude select options and help text, presentation only
		 */
		grantOptions() {
			return [
				{
					id: 'client_credentials',
					label: t('integriq', 'Client credentials'),
				},
				{ id: 'password', label: t('integriq', 'Username and password') },
			]
		},

		/**
		 * @spec exclude select options and help text, presentation only
		 */
		clientAuthOptions() {
			return [
				{ id: 'body', label: t('integriq', 'In the request body') },
				{ id: 'basic_auth', label: t('integriq', 'As a Basic login') },
			]
		},

		/**
		 * @spec exclude select options and help text, presentation only
		 */
		algorithmOptions() {
			return ['HS256', 'HS512', 'RS256', 'RS384', 'RS512', 'PS256'].map(
				(id) => ({ id, label: id }),
			)
		},

		/**
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		authentication() {
			return asConfiguration(
				asConfiguration(this.configuration).authentication,
			)
		},

		/**
		 * Whether the token flow names a username, such as a Basic login whose
		 * password is a brokered credential.
		 *
		 * @return {boolean} True when `authentication.username` is there.
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		hasUsername() {
			return Object.hasOwn(this.authentication, 'username')
		},

		/**
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		basicLogin() {
			const auth = asConfiguration(this.configuration).auth
			return Array.isArray(auth)
				? [String(auth[0] ?? ''), String(auth[1] ?? '')]
				: ['', '']
		},

		/**
		 * @spec exclude select options and help text, presentation only
		 */
		oauthHelp() {
			return t(
				'integriq',
				'The token is sent in a header that uses it, such as Authorization: Bearer {{ oauthToken(source) }}. See Headers.',
			)
		},

		/**
		 * @spec exclude select options and help text, presentation only
		 */
		jwtHelp() {
			return t(
				'integriq',
				'The token is sent in a header that uses it, such as Authorization: Bearer {{ jwtToken(source) }}. See Headers.',
			)
		},

		/**
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		usesKeyPair() {
			return /^(RS|PS)/.test(String(this.authentication.algorithm ?? ''))
		},
	},

	watch: {
		/**
		 * Follow a configuration swapped in from outside (another source opened).
		 *
		 * @param {object} configuration The new configuration.
		 * @return {void}
		 *
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		configuration(configuration) {
			const detected = detectLoginMethod(configuration)
			// `none` right after picking a method that stores nothing yet is
			// the pick itself, not a change from outside.
			if (detected !== 'none' || this.method === 'none') {
				this.method = detected
			}
		},
	},

	methods: {
		t,

		/**
		 * The option with an id, or null.
		 *
		 * @param {object[]} options The options.
		 * @param {string} id The id.
		 * @return {object|null} The option.
		 * @spec exclude select options and help text, presentation only
		 */
		optionFor(options, id) {
			return options.find((option) => option.id === id) ?? null
		},

		/**
		 * A token flow value as the text an input shows.
		 *
		 * @param {string} key The `authentication` key.
		 * @return {string} The text.
		 * @spec exclude select options and help text, presentation only
		 */
		text(key) {
			const value = this.authentication[key]
			return value === undefined || value === null ? '' : String(value)
		},

		/**
		 * Switch the login method, removing what the previous one stored.
		 *
		 * @param {object|null} option The picked option.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		onMethodPick(option) {
			const method = option?.id ?? 'none'
			this.method = method
			const next = switchLoginMethod(this.configuration, method)
			this.otherDraft = JSON.stringify(next.authentication ?? {}, null, 2)
			this.otherError = ''
			this.$emit('update:method', method)
			this.$emit('update:configuration', next)
		},

		/**
		 * Store the Basic login.
		 *
		 * @param {string} username The username.
		 * @param {string} password The password.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		onBasic(username, password) {
			this.$emit(
				'update:configuration',
				writeBasicLogin(this.configuration, username, password),
			)
		},

		/**
		 * Store one token flow value; undefined removes it.
		 *
		 * @param {string} key The `authentication` key.
		 * @param {unknown} value The value.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		onAuthentication(key, value) {
			const next = writeAuthenticationValue(this.configuration, key, value)
			if (value === undefined) {
				delete next.authentication[key]
			}
			this.$emit('update:configuration', next)
		},

		/**
		 * Store the username of a token flow and show it in the JSON as well.
		 *
		 * @param {string} value The username.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		onOtherUsername(value) {
			const next = writeAuthenticationValue(
				this.configuration,
				'username',
				value,
			)
			this.otherDraft = JSON.stringify(next.authentication, null, 2)
			this.otherError = ''
			this.$emit('update:configuration', next)
		},

		/**
		 * Store the token flow settings typed as JSON.
		 *
		 * @param {string} raw The textarea text.
		 * @return {void}
		 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
		 */
		onOther(raw) {
			this.otherDraft = raw
			try {
				const parsed = raw.trim() === '' ? {} : JSON.parse(raw)
				this.otherError = ''
				this.$emit('update:configuration', {
					...asConfiguration(this.configuration),
					authentication: parsed,
				})
			} catch (error) {
				this.otherError = t('integriq', 'Invalid JSON: {message}', {
					message: error.message,
				})
			}
		},
	},
}
</script>

<style scoped>
.cn-source-login {
	display: flex;
	flex-direction: column;
	gap: 8px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, var(--border-radius));
	padding: 12px;
}

.cn-source-login__legend {
	font-weight: bold;
	padding: 0 4px;
}

.cn-source-login__label {
	font-weight: bold;
}

.cn-source-login__help {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.cn-source-login__help--error {
	color: var(--color-error);
}

.cn-source-login__code {
	width: 100%;
	padding: 8px;
	font-family: var(--font-face-monospace, monospace);
	font-size: 13px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	resize: vertical;
}
</style>
