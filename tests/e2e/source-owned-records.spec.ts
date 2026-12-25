/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/source-owned-records/spec.md
 *
 * The scenarios the spec sends here are the ones a running instance can
 * answer: the refusal of a policy the engine does not know, the two policies
 * that keep a record the source dropped, and the refusal of a local delete of
 * a record a source owns.
 *
 * The end-and-flag scenarios drive a real synchronisation against a mock-mode
 * source: the fixture is the registry, so the engine, the guards and the
 * policy under test are the production ones. Between the two runs the source's
 * canned body loses a record, which is exactly what "the source stopped
 * carrying it" means.
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { anonymousRequest } from './support/anonymous.ts'
import { withRequestToken } from './support/requestToken.ts'

const API_BASE = '/index.php/apps/integriq/api'
const OR_API = '/index.php/apps/openregister/api'
const OR_BASE = `${OR_API}/objects/integriq`
const STAMP = Date.now()

/**
 * The directory the synchronisations write into: a register and schema this
 * file makes for itself (integriq's own register carries no contact schema, and
 * naming a register makes it a boundary), removed again in afterAll.
 */
const DIRECTORY = {
	register: `e2e-directory-${STAMP}`,
	schema: `e2e-contact-${STAMP}`,
	targetId: '',
	created: [] as string[],
}

/**
 * Seed a mock-mode source carrying a fixed set of records.
 *
 * @param request The Playwright request context.
 * @param records The records the source answers with.
 * @param name A name unique to the calling test.
 * @return The source's OpenRegister id.
 */
async function seedSource(
	request: APIRequestContext,
	records: Array<Record<string, unknown>>,
	name: string,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/source`, {
		failOnStatusCode: false,
		data: {
			name,
			description: 'Seeded by tests/e2e/source-owned-records.spec.ts',
			type: 'api',
			isEnabled: true,
			location: 'https://example.invalid/records',
			configuration: { mock: true, mockResponse: { results: records } },
		},
	})
	expect(resp.status()).toBeLessThan(300)

	return String((await resp.json()).id ?? (await resp.json())['@self']?.id)
}

/**
 * Replace a mock source's canned records.
 *
 * @param request The Playwright request context.
 * @param sourceId The source's id.
 * @param records The records the source now answers with.
 */
async function replaceRecords(
	request: APIRequestContext,
	sourceId: string,
	records: Array<Record<string, unknown>>,
): Promise<void> {
	// PATCH, because only the canned records change: a PUT replaces the whole
	// source and is refused without its required `name`.
	const resp = await request.patch(`${OR_BASE}/source/${sourceId}`, {
		failOnStatusCode: false,
		data: { configuration: { mock: true, mockResponse: { results: records } } },
	})
	expect(resp.status()).toBeLessThan(300)
}

/**
 * Seed a synchronisation with a declared disappearance policy.
 *
 * @param request The Playwright request context.
 * @param sourceId The source it reads.
 * @param policy The disappearance policy it declares.
 * @param name A name unique to the calling test.
 * @return The synchronisation's OpenRegister id.
 */
async function seedSynchronization(
	request: APIRequestContext,
	sourceId: string,
	policy: string,
	name: string,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/synchronization`, {
		failOnStatusCode: false,
		data: {
			name,
			sourceId,
			sourceType: 'api',
			targetType: 'register/schema',
			targetId: DIRECTORY.targetId,
			sourceConfig: {
				resultsPosition: 'results',
				idPosition: 'id',
				disappearancePolicy: policy,
				ownershipMode: 'source',
			},
		},
	})
	expect(resp.status()).toBeLessThan(300)

	return String((await resp.json()).id ?? (await resp.json())['@self']?.id)
}

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('records owned by an external source', () => {
	test.beforeAll(async ({ request }) => {
		const make = async (path: string, data: Record<string, unknown>) => {
			const resp = await request.post(path, { failOnStatusCode: false, data })
			const text = await resp.text()
			expect([200, 201], `create ${path}: ${text.slice(0, 200)}`).toContain(
				resp.status(),
			)
			const body = JSON.parse(text)
			DIRECTORY.created.unshift(`${path}/${body.id}`)
			return body
		}
		const schema = await make(`${OR_API}/schemas`, {
			title: 'E2E contact',
			slug: DIRECTORY.schema,
			// The fields the disappearance policy and the delete guard write on a
			// record, as a schema a source maintains declares them.
			properties: {
				id: { type: 'string' },
				naam: { type: 'string' },
				sourceEndedAt: { type: 'string', format: 'date-time' },
				absentAtSource: { type: 'boolean' },
				sourceAbsentSince: { type: 'string', format: 'date-time' },
				sourceLastSeen: { type: 'string', format: 'date-time' },
				ownershipDeleteOverride: { type: 'object' },
			},
		})
		// A register lists its schemas by their numeric id.
		const register = await make(`${OR_API}/registers`, {
			title: 'E2E directory',
			slug: DIRECTORY.register,
			schemas: [schema.id],
		})
		DIRECTORY.targetId = `${register.id}/${schema.id}`
	})

	test.afterAll(async ({ request }) => {
		for (const path of DIRECTORY.created.splice(0)) {
			await request.delete(path, { failOnStatusCode: false })
		}
	})

	// @e2e source-owned-records::a-misspelled-policy-is-refused-at-save
	test('a misspelled disappearance policy is refused, naming the key and the values', async ({
		request,
	}) => {
		const resp = await request.post(`${API_BASE}/ownership/validate-policy`, {
			failOnStatusCode: false,
			data: { sourceConfig: { disappearancePolicy: 'remove' } },
		})

		expect(resp.status()).toBe(400)
		const body = await resp.json()
		expect(body.valid).toBe(false)
		expect(body.key).toBe('disappearancePolicy')
		expect(body.accepted).toEqual([
			'delete',
			'markEnded',
			'keepAndFlag',
			'purge',
		])
		expect(String(body.error)).toContain('not treated as the default')
	})

	// @e2e source-owned-records::a-handler-cannot-quietly-remove-a-brp-person
	test('an anonymous request can delete nothing at all', async () => {
		const anonymous = await anonymousRequest()
		try {
			const resp = await anonymous.delete(
				`${API_BASE}/ownership/pw-e2e-does-not-exist?schema=contact`,
				{ failOnStatusCode: false },
			)

			expect(resp.status()).not.toBe(200)
			expect([401, 403, 412]).toContain(resp.status())
		} finally {
			await anonymous.dispose()
		}
	})

	// @e2e source-owned-records::an-unknown-object-answers-local-rather-than-failing
	test('an object no synchronisation maintains reads local', async ({
		request,
	}) => {
		const resp = await request.get(
			`${API_BASE}/ownership/pw-e2e-unmaintained-${Date.now()}`,
			{ failOnStatusCode: false },
		)

		expect(resp.status()).toBe(200)
		const body = await resp.json()
		expect(body.mode).toBe('local')
		expect(body.source).toBeNull()
		expect(body.originId).toBeNull()
	})

	// @e2e source-owned-records::an-employee-who-left-the-directory-is-ended-not-erased
	test('under markEnded a record the source dropped is ended, not erased', async ({
		request,
	}) => {
		const stamp = Date.now()
		const sourceId = await seedSource(
			request,
			[
				{ id: `pw-${stamp}-a`, naam: 'De Vries' },
				{ id: `pw-${stamp}-keep`, naam: 'Bakker' },
			],
			`E2E ended source ${stamp}`,
		)
		const syncId = await seedSynchronization(
			request,
			sourceId,
			'markEnded',
			`E2E markEnded ${stamp}`,
		)

		await request.post(`${API_BASE}/synchronizations/${syncId}/run`, {
			failOnStatusCode: false,
		})

		// The source keeps one record and drops the other: since iq-b-f4 (#4482)
		// a small synchronisation may not drop every target in one pass without
		// forceDeletion, so dropping the only record would trip the guard.
		await replaceRecords(request, sourceId, [
			{ id: `pw-${stamp}-keep`, naam: 'Bakker' },
		])
		const second = await request.post(
			`${API_BASE}/synchronizations/${syncId}/run`,
			{ failOnStatusCode: false },
		)
		expect(second.status()).toBeLessThan(500)

		const contracts = await request.get(
			`${API_BASE}/synchronizations/contracts/${syncId}`,
			{ failOnStatusCode: false, headers: await withRequestToken(request) },
		)
		expect(contracts.status()).toBe(200)
		const rows = (await contracts.json()).results ?? []
		const contract = rows.find(
			(row: Record<string, unknown>) =>
				String(row.originId) === `pw-${stamp}-a`,
		)
		expect(contract, 'the first run has to have written a contract').toBeTruthy()

		// The record is still there, and it says when the source stopped
		// carrying it.
		const ownership = await request.get(
			`${API_BASE}/ownership/${contract.targetId}?register=${DIRECTORY.register}&schema=${DIRECTORY.schema}`,
			{ failOnStatusCode: false },
		)
		expect(ownership.status()).toBe(200)
		const state = await ownership.json()
		expect(state.mode).toBe('source')
		expect(state.absentAtSource).toBe(true)
		expect(state.endedAt).toBeTruthy()
	})

	// @e2e source-owned-records::a-person-missing-from-the-brp-is-flagged-for-somebody-to-look-at
	test('under keepAndFlag the values are untouched and the record is flagged', async ({
		request,
	}) => {
		const stamp = Date.now()
		const sourceId = await seedSource(
			request,
			[
				{ id: `pw-${stamp}-b`, naam: 'Jansen' },
				{ id: `pw-${stamp}-keep`, naam: 'Bakker' },
			],
			`E2E flagged source ${stamp}`,
		)
		const syncId = await seedSynchronization(
			request,
			sourceId,
			'keepAndFlag',
			`E2E keepAndFlag ${stamp}`,
		)

		await request.post(`${API_BASE}/synchronizations/${syncId}/run`, {
			failOnStatusCode: false,
		})
		// The source keeps one record and drops the other: since iq-b-f4 (#4482)
		// a small synchronisation may not drop every target in one pass without
		// forceDeletion, so dropping the only record would trip the guard.
		await replaceRecords(request, sourceId, [
			{ id: `pw-${stamp}-keep`, naam: 'Bakker' },
		])
		await request.post(`${API_BASE}/synchronizations/${syncId}/run`, {
			failOnStatusCode: false,
		})

		const contracts = await request.get(
			`${API_BASE}/synchronizations/contracts/${syncId}`,
			{ failOnStatusCode: false, headers: await withRequestToken(request) },
		)
		const rows = (await contracts.json()).results ?? []
		const contract = rows.find(
			(row: Record<string, unknown>) =>
				String(row.originId) === `pw-${stamp}-b`,
		)
		expect(contract, 'the first run has to have written a contract').toBeTruthy()

		const ownership = await request.get(
			`${API_BASE}/ownership/${contract.targetId}?register=${DIRECTORY.register}&schema=${DIRECTORY.schema}`,
			{ failOnStatusCode: false },
		)
		const state = await ownership.json()
		expect(state.absentAtSource).toBe(true)
		expect(state.endedAt).toBeNull()

		// The values themselves are untouched: keepAndFlag ends nothing.
		const object = await request.get(
			`${OR_API}/objects/${DIRECTORY.register}/${DIRECTORY.schema}/${contract.targetId}`,
			{
				failOnStatusCode: false,
			},
		)
		expect(object.status()).toBe(200)
		expect((await object.json()).naam).toBe('Jansen')
	})

	// @e2e source-owned-records::an-override-is-a-written-statement
	test('a delete of a source-owned record is refused, and an override is a written statement', async ({
		request,
	}) => {
		const stamp = Date.now()
		const sourceId = await seedSource(
			request,
			[{ id: `pw-${stamp}-c`, naam: 'Bakker' }],
			`E2E owned source ${stamp}`,
		)
		const syncId = await seedSynchronization(
			request,
			sourceId,
			'delete',
			`E2E owned ${stamp}`,
		)
		await request.post(`${API_BASE}/synchronizations/${syncId}/run`, {
			failOnStatusCode: false,
		})

		const contracts = await request.get(
			`${API_BASE}/synchronizations/contracts/${syncId}`,
			{ failOnStatusCode: false, headers: await withRequestToken(request) },
		)
		const rows = (await contracts.json()).results ?? []
		const contract = rows.find(
			(row: Record<string, unknown>) =>
				String(row.originId) === `pw-${stamp}-c`,
		)
		expect(contract, 'the run has to have written a contract').toBeTruthy()

		const refused = await request.delete(
			`${API_BASE}/ownership/${contract.targetId}?register=${DIRECTORY.register}&schema=${DIRECTORY.schema}`,
			{ failOnStatusCode: false },
		)
		expect(refused.status()).toBe(403)
		expect(String((await refused.json()).error)).toContain(`E2E owned ${stamp}`)

		const overridden = await request.delete(
			`${API_BASE}/ownership/${contract.targetId}?register=${DIRECTORY.register}&schema=${DIRECTORY.schema}&reason=${encodeURIComponent('duplicate row, merged by hand')}`,
			{ failOnStatusCode: false },
		)
		expect(overridden.status()).toBe(200)
		const body = await overridden.json()
		expect(body.deleted).toBe(true)
		expect(body.override.reason).toBe('duplicate row, merged by hand')
		expect(body.override.user).toBeTruthy()
		expect(body.override.at).toBeTruthy()
	})
})
