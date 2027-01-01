/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * An alignment result nobody can see is a check nobody acts on, and an
 * AVG opt-out that lives only in a database is a duty nobody can show they
 * met. Both need a page, and the private key must never be on one.
 *
 * Spec coverage: openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
 */

import { buildManifest } from '@conduction/nextcloud-vue/src/utils/buildManifest.js'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import formatters, { optOutScope } from '../../src/formatters.js'

const root = join(__dirname, '..', '..')

const read = (relative) => JSON.parse(readFileSync(join(root, relative), 'utf8'))

const merged = buildManifest(
	read('src/manifest.json'),
	[read('src/manifest.d/sender-identity.json')],
	read('src/menu-layout.json'),
)

const identities = merged.pages.find((page) => page.id === 'SenderIdentities')
const optOuts = merged.pages.find((page) => page.id === 'RecipientOptOuts')

describe('sender identity manifest fragment', () => {
	it('adds the identities and the opt-outs pages', () => {
		expect(identities.config.schema).toBe('sender_identity')
		// The opt-outs live in integriq's own table, so the page is an index
		// over the endpoint entity source (GET /api/outbound/opt-outs), not a
		// schema page and no longer a custom page.
		expect(optOuts.type).toBe('index')
		expect(optOuts.component).toBeUndefined()
		expect(optOuts.config.entitySource).toBe('endpoint')
		expect(optOuts.config.sourceConfig.url).toBe(
			'/apps/integriq/api/outbound/opt-outs',
		)
		expect(optOuts.config.readOnly).toBe(true)
		expect(optOuts.config.schema).toBeUndefined()
	})

	it('asks for the endpoint maximum and says what a refusal means', () => {
		// The endpoint answers one page of 50 by default and caps it at 500;
		// every sourceConfig key the source does not read is sent as a query
		// parameter, so this limit reaches the endpoint.
		expect(optOuts.config.sourceConfig.limit).toBe(500)
		expect(optOuts.config.sourceConfig.refusedText).toBe(
			'Only administrators can see the opt-outs.',
		)
	})

	it('lists the opt-out columns the old page showed', () => {
		expect(optOuts.config.columns.map((column) => column.key)).toEqual([
			'createdAt',
			'address',
			'scope',
			'caseRef',
			'source',
		])
	})

	it('never puts key material in a column', () => {
		const keys = identities.config.columns.map((column) => column.key)

		expect(keys).not.toContain('smimePrivateKey')
		expect(keys).not.toContain('smimeCertificate')
	})

	it('shows what each identity quotes, because quoting is a disclosure', () => {
		const keys = identities.config.columns.map((column) => column.key)

		expect(keys).toContain('quotingLevel')
		expect(keys).toContain('holdWindowSeconds')
	})

	it('no longer registers a custom opt-out page component', () => {
		const registry = readFileSync(join(root, 'src/registry.js'), 'utf8')

		expect(registry).not.toContain('RecipientOptOutsPage')
	})

	it('names an opt-out\'s scope as the list always did, through an app formatter', () => {
		const scope = optOuts.config.columns.find((column) => column.key === 'scope')
		expect(scope.formatter).toBe('optOutScope')
		expect(formatters.optOutScope).toBe(optOutScope)
		expect(optOutScope('case')).toBe('This case')
		expect(optOutScope('instance')).toBe('Everything')
		expect(optOutScope('channel')).toBe('Everything')
	})

	it('keeps the three quoting levels the schema declares', () => {
		const register = read('lib/Settings/integriq_register.json')

		expect(
			register.components.schemas.sender_identity.properties.quotingLevel.enum,
		).toEqual(['none', 'last-message', 'full-history'])
	})
})
