// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Pure, DOM-free helpers for the Source editor (SourceFormFields.vue): reading
// and writing the parts of `configuration` the form edits as fields instead of
// as JSON. Kept out of the .vue component so they are unit-testable in the
// node-env vitest harness, like sourceCredentialRef.js.
//
// The form writes a source's request settings into `configuration`:
// headers, query parameters, a Basic login (`auth`) and token flows
// (`authentication`, used from a header through Twig). A configuration
// may name a header either as a `headers.<name>` key or inside a nested
// `headers` object; CallService::applyConfigDot() reads both. The form reads
// both and writes the nested form, so one header is never stored twice.

import { EMBEDDED_SECRET_FIELDS } from './sourceCredentialRef.js'

/**
 * Source fields the form shows in its main section, in this order.
 *
 * @type {string[]}
 */
export const MAIN_FIELDS = ['name', 'description', 'type', 'location', 'isEnabled']

/**
 * Source fields the form never shows as a field: `configuration` is edited
 * through the guided sections, and the deprecated top-level login fields
 * (`headers`, `auth`, `apikey`, ...) are replaced by those sections.
 *
 * @type {string[]}
 */
export const HIDDEN_FIELDS = ['configuration', 'headers', ...EMBEDDED_SECRET_FIELDS]

/**
 * Source fields the form shows under "Advanced settings": settings an administrator
 * rarely changes but the engine does read.
 *
 * @type {string[]}
 */
export const ADVANCED_FIELDS = [
	'retryPolicy',
	'circuitBreakerThreshold',
	'circuitBreakerCooldownSeconds',
	'logRetention',
	'errorRetention',
	'alertThresholds',
	'pace',
	'reference',
	'version',
]

/**
 * The configuration keys the form edits as fields; everything else in the
 * configuration is shown as JSON under "Advanced settings".
 *
 * @type {string[]}
 */
export const MANAGED_CONFIGURATION_KEYS = [
	'headers',
	'query',
	'auth',
	'authentication',
]

/**
 * The login methods the form offers.
 *
 * - `none`:   no login;
 * - `basic`:  HTTP Basic, `configuration.auth = [username, password]`;
 * - `oauth`:  an OAuth 2.0 token from `configuration.authentication`, sent through `{{ oauthToken(source) }}`;
 * - `jwt`:    a signed JWT from `configuration.authentication`, sent through `{{ jwtToken(source) }}`;
 * - `other`:  another token flow, `configuration.authentication` as JSON;
 * - `broker`: a credential the OpenRegister credential broker holds.
 *
 * An API key is not a login method: it is a header like any other.
 *
 * @type {string[]}
 */
export const LOGIN_METHODS = ['none', 'basic', 'oauth', 'jwt', 'other', 'broker']

/**
 * The header a token flow is sent in, with the Twig that renders its token.
 *
 * @type {Object<string, {name: string, value: string}>}
 */
export const TOKEN_HEADERS = {
	oauth: { name: 'Authorization', value: 'Bearer {{ oauthToken(source) }}' },
	jwt: { name: 'Authorization', value: 'Bearer {{ jwtToken(source) }}' },
}

/**
 * The configuration as a plain object.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @return {object} The configuration, or an empty object.
 */
export function asConfiguration(configuration) {
	return configuration
		&& typeof configuration === 'object'
		&& !Array.isArray(configuration)
		? configuration
		: {}
}

/**
 * Read a key/value group (`headers` or `query`) as rows, from both notations.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @param {string} group `headers` or `query`.
 * @return {Array<{key: string, value: string}>} The rows, nested entries first.
 */
export function readPairs(configuration, group) {
	const config = asConfiguration(configuration)
	const nested = isPlainObject(config[group]) ? config[group] : {}
	const prefix = group + '.'
	const dotted = Object.entries(config).filter(
		([key]) => key.startsWith(prefix) && key.length > prefix.length,
	)
	return [
		...Object.entries(nested).map(([key, value]) => ({
			key,
			value: stringify(value),
		})),
		...dotted.map(([key, value]) => ({
			key: key.slice(prefix.length),
			value: stringify(value),
		})),
	]
}

/**
 * Write rows back as the nested group, dropping the group's dot keys.
 *
 * Rows without a name are left out; a later row with the same name wins.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @param {string} group `headers` or `query`.
 * @param {Array<{key: string, value: string}>} rows The rows.
 * @return {object} A new configuration.
 */
export function writePairs(configuration, group, rows) {
	const prefix = group + '.'
	const next = {}
	for (const [key, value] of Object.entries(asConfiguration(configuration))) {
		if (key !== group && !key.startsWith(prefix)) {
			next[key] = value
		}
	}
	const nested = nestedRows(rows)
	if (Object.keys(nested).length > 0) {
		next[group] = nested
	}
	return next
}

/**
 * The named rows as a key/value object; a later row with the same name wins.
 *
 * @param {Array<{key: string, value: string}>|null|undefined} rows The rows.
 * @return {object} The rows by trimmed name; unnamed rows are left out.
 */
function nestedRows(rows) {
	const nested = {}
	for (const row of rows ?? []) {
		const key = String(row?.key ?? '').trim()
		if (key !== '') {
			nested[key] = String(row?.value ?? '')
		}
	}
	return nested
}

/**
 * Which login method a configuration uses.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @return {string} One of LOGIN_METHODS.
 */
export function detectLoginMethod(configuration) {
	const config = asConfiguration(configuration)
	const fromAuthentication = authenticationLoginMethod(config.authentication)
	if (fromAuthentication !== null) return fromAuthentication
	if (Array.isArray(config.auth) && config.auth.length > 0) return 'basic'
	return 'none'
}

/**
 * The login method an `authentication` object stands for.
 *
 * @param {object|Array|string|null|undefined} authentication The stored `authentication` value.
 * @return {string|null} broker, jwt, oauth or other; null when it holds no login.
 */
function authenticationLoginMethod(authentication) {
	if (!isPlainObject(authentication)) return null
	if (authentication.credentialRef) return 'broker'
	if (authentication.algorithm) return 'jwt'
	if (authentication.tokenUrl || authentication.grant_type) return 'oauth'
	if (Object.keys(authentication).length > 0) return 'other'
	return null
}

/**
 * Whether a value is a plain (non-array) object.
 *
 * @param {unknown} value Any value.
 * @return {boolean} True for an object that is not an array or null.
 */
function isPlainObject(value) {
	return Boolean(value) && typeof value === 'object' && !Array.isArray(value)
}

/**
 * The token-flow fields of an OAuth login, to fill in.
 *
 * @return {object} A fresh `authentication` value.
 */
function emptyOauth() {
	return {
		grant_type: 'client_credentials',
		authentication: 'body',
		tokenUrl: '',
		client_id: '',
		client_secret: '',
		scope: '',
	}
}

/**
 * What a login method stores in the configuration: empty fields to fill in.
 *
 * @param {string} method One of LOGIN_METHODS.
 * @return {object} The keys the method adds, none for `none`.
 */
function loginStorage(method) {
	const storage = {
		basic: { auth: ['', ''] },
		oauth: { authentication: emptyOauth() },
		jwt: { authentication: { algorithm: 'HS256', secret: '', payload: '{}' } },
		other: { authentication: {} },
	}
	return Object.hasOwn(storage, method) ? storage[method] : {}
}

/**
 * Switch the login method, removing what the previous method stored.
 *
 * A token flow also gets the header that sends its token, unless the
 * configuration already has an Authorization header.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @param {string} method One of LOGIN_METHODS.
 * @return {object} A new configuration.
 */
export function switchLoginMethod(configuration, method) {
	const next = { ...asConfiguration(configuration) }
	delete next.auth
	delete next.authentication
	Object.assign(next, loginStorage(method))
	const tokenHeader = TOKEN_HEADERS[method]
	return tokenHeader === undefined ? next : withHeader(next, tokenHeader)
}

/**
 * Add a header unless the configuration already has one by that name.
 *
 * @param {object} configuration The stored configuration.
 * @param {{name: string, value: string}} header The header to send.
 * @return {object} The configuration, a new one when the header was added.
 */
function withHeader(configuration, header) {
	const rows = readPairs(configuration, 'headers')
	const present = rows.some(
		(row) => row.key.toLowerCase() === header.name.toLowerCase(),
	)
	return present
		? configuration
		: writePairs(configuration, 'headers', [
				...rows,
				{ key: header.name, value: header.value },
			])
}

/**
 * Set one value of the token flow.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @param {string} key The `authentication` key.
 * @param {unknown} value The value.
 * @return {object} A new configuration.
 */
export function writeAuthenticationValue(configuration, key, value) {
	const config = asConfiguration(configuration)
	const authentication = asConfiguration(config.authentication)
	return { ...config, authentication: { ...authentication, [key]: value } }
}

/**
 * Set the Basic login.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @param {string} username The username.
 * @param {string} password The password.
 * @return {object} A new configuration.
 */
export function writeBasicLogin(configuration, username, password) {
	return {
		...asConfiguration(configuration),
		auth: [String(username ?? ''), String(password ?? '')],
	}
}

/**
 * The configuration without the keys the form edits as fields.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @return {object} The unmanaged part.
 */
export function unmanagedConfiguration(configuration) {
	const rest = {}
	for (const [key, value] of Object.entries(asConfiguration(configuration))) {
		if (!isManagedConfigurationKey(key)) {
			rest[key] = value
		}
	}
	return rest
}

/**
 * Replace the unmanaged part of the configuration, keeping the managed keys.
 *
 * @param {object|null|undefined} configuration The stored configuration.
 * @param {object} rest The new unmanaged part.
 * @return {object} A new configuration.
 */
export function writeUnmanagedConfiguration(configuration, rest) {
	const next = {}
	for (const [key, value] of Object.entries(asConfiguration(configuration))) {
		if (isManagedConfigurationKey(key)) {
			next[key] = value
		}
	}
	for (const [key, value] of Object.entries(asConfiguration(rest))) {
		if (!isManagedConfigurationKey(key)) {
			next[key] = value
		}
	}
	return next
}

/**
 * Whether a configuration key belongs to a group the form manages itself.
 *
 * @param {string} key A configuration key, possibly dotted.
 * @return {boolean} True for a managed group or a key inside one.
 */
function isManagedConfigurationKey(key) {
	return MANAGED_CONFIGURATION_KEYS.some(
		(group) => key === group || key.startsWith(group + '.'),
	)
}

/**
 * A value as the string an input shows.
 *
 * @param {unknown} value The value.
 * @return {string} The string.
 */
function stringify(value) {
	if (value === null || value === undefined) return ''
	if (typeof value === 'object') return JSON.stringify(value)
	return String(value)
}
