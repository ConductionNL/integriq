/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for the Source editor's configuration helpers
 * (src/modals/v2/sourceConfiguration.js): headers and query parameters in both
 * notations, the login method, and the part of the configuration shown as JSON.
 */

import { describe, expect, it } from 'vitest'
import {
	detectLoginMethod,
	readPairs,
	switchLoginMethod,
	unmanagedConfiguration,
	writeAuthenticationValue,
	writeBasicLogin,
	writePairs,
	writeUnmanagedConfiguration,
} from '../../src/modals/v2/sourceConfiguration.js'

describe('headers and query parameters', () => {
	it('reads the nested form and the dot keys', () => {
		const configuration = {
			headers: { Accept: 'application/json' },
			'headers.API-KEY': 'sleutel',
			'query.rows_per_page': '50',
		}
		expect(readPairs(configuration, 'headers')).toEqual([
			{ key: 'Accept', value: 'application/json' },
			{ key: 'API-KEY', value: 'sleutel' },
		])
		expect(readPairs(configuration, 'query')).toEqual([
			{ key: 'rows_per_page', value: '50' },
		])
	})

	it('writes the nested form only, so one header is never stored twice', () => {
		const configuration = {
			'headers.API-KEY': 'oud',
			headers: { Accept: '*/*' },
			mock: true,
		}
		const next = writePairs(configuration, 'headers', [
			{ key: 'Accept', value: '*/*' },
			{ key: 'API-KEY', value: 'nieuw' },
			{ key: ' ', value: 'no name, left out' },
		])
		expect(next).toEqual({
			mock: true,
			headers: { Accept: '*/*', 'API-KEY': 'nieuw' },
		})
	})

	it('drops the group when no row is left', () => {
		expect(
			writePairs({ headers: { A: 'b' }, mock: true }, 'headers', []),
		).toEqual({ mock: true })
	})
})

describe('the login method', () => {
	it('is detected from the configuration', () => {
		expect(detectLoginMethod({})).toBe('none')
		expect(detectLoginMethod({ auth: ['u', 'p'] })).toBe('basic')
		expect(
			detectLoginMethod({ authentication: { tokenUrl: 'https://idp/token' } }),
		).toBe('oauth')
		expect(detectLoginMethod({ authentication: { algorithm: 'HS256' } })).toBe(
			'jwt',
		)
		expect(
			detectLoginMethod({
				authentication: { credentialRef: { credentialId: 'x' } },
			}),
		).toBe('broker')
		expect(detectLoginMethod({ authentication: { decos: true } })).toBe('other')
		expect(detectLoginMethod({ authentication: {} })).toBe('none')
		expect(detectLoginMethod({ authentication: ['x'], auth: ['u', 'p'] })).toBe(
			'basic',
		)
	})

	it('switching removes what the previous method stored', () => {
		const next = switchLoginMethod(
			{ auth: ['u', 'p'], headers: { A: 'b' } },
			'none',
		)
		expect(next).toEqual({ headers: { A: 'b' } })
	})

	it('a token flow gets the header that sends its token, unless there is an Authorization header', () => {
		const oauth = switchLoginMethod({ headers: { Accept: '*/*' } }, 'oauth')
		expect(oauth.headers).toEqual({
			Accept: '*/*',
			Authorization: 'Bearer {{ oauthToken(source) }}',
		})
		expect(oauth.authentication.grant_type).toBe('client_credentials')

		const kept = switchLoginMethod(
			{ 'headers.authorization': 'Bearer vast' },
			'jwt',
		)
		expect(readPairs(kept, 'headers')).toEqual([
			{ key: 'authorization', value: 'Bearer vast' },
		])
	})

	it('each login method stores its own empty fields, and an unknown one stores none', () => {
		expect(switchLoginMethod({}, 'basic')).toEqual({ auth: ['', ''] })
		expect(switchLoginMethod({}, 'jwt').authentication).toEqual({
			algorithm: 'HS256',
			secret: '',
			payload: '{}',
		})
		expect(switchLoginMethod({}, 'other')).toEqual({ authentication: {} })
		expect(switchLoginMethod({}, 'unknown')).toEqual({})
	})

	it('writes the Basic login and token flow values', () => {
		expect(writeBasicLogin({}, 'koppeling', 'geheim')).toEqual({
			auth: ['koppeling', 'geheim'],
		})
		expect(
			writeAuthenticationValue(
				{ authentication: { tokenUrl: 'x' } },
				'client_id',
				'id',
			),
		).toEqual({
			authentication: { tokenUrl: 'x', client_id: 'id' },
		})
	})
})

describe('the other settings', () => {
	it('leave out what has its own field, and keep it when written back', () => {
		const configuration = {
			headers: { A: 'b' },
			'query.x': '1',
			auth: ['u', 'p'],
			mock: true,
			listMethod: 'POST',
		}
		expect(unmanagedConfiguration(configuration)).toEqual({
			mock: true,
			listMethod: 'POST',
		})
		expect(
			writeUnmanagedConfiguration(configuration, {
				cert: 'pem',
				headers: { injected: 'no' },
			}),
		).toEqual({
			headers: { A: 'b' },
			'query.x': '1',
			auth: ['u', 'p'],
			cert: 'pem',
		})
	})
})
