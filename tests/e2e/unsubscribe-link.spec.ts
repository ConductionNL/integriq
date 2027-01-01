/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/outbound-sender-identity/spec.md
 * (REQ-OSI-005, REQ-OSI-014, REQ-OSI-015) and
 * openspec/specs/outbound-opt-out-authority/spec.md (the link pages).
 *
 * A recipient follows the unsubscribe link from a case notification in a
 * browser with no session, presses the button, and reads the answer. The
 * administrator then reads the result on the Opt-outs page. The links are
 * signed here with the instance's own unsubscribe secret, exactly as
 * UnsubscribeTokenService signs them (HMAC-SHA256 over the prefixed claims),
 * because nothing an e2e run can send produces a real notification mail.
 */

import type { Browser, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { createHmac, randomBytes } from 'crypto'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { occ } from './support/flowWorker.ts'

const SECRET_KEY = 'outbound.unsubscribe_secret'

/** The instance's signing secret; set one when the instance has none yet. */
function unsubscribeSecret(): string {
	const runner = occ()
	let stored = ''
	try {
		stored = runner.run(['config:app:get', 'integriq', SECRET_KEY]).trim()
	} catch {
		// occ exits 1 when the key is not set yet.
	}
	if (stored !== '') {
		return stored
	}
	const fresh = randomBytes(32).toString('hex')
	runner.run([
		'config:app:set',
		'integriq',
		SECRET_KEY,
		`--value=${fresh}`,
		'--sensitive',
	])
	return fresh
}

function encode(claims: Record<string, unknown>): string {
	return Buffer.from(JSON.stringify(claims)).toString('base64url')
}

function sign(secret: string, payload: string): string {
	return createHmac('sha256', secret).update(payload).digest('hex')
}

/** A current link: `v3.<claims>.<hmac>`, one address, one case. */
function linkV3(
	secret: string,
	address: string,
	caseRef: string,
	expiresAt: number,
): string {
	const signed =
		'v3.' + encode({ a: address, s: 'case', ch: '', r: caseRef, e: expiresAt })
	return `${signed}.${sign(secret, signed)}`
}

/** A current link for a channel stop, optionally for one purpose. */
function linkV3Channel(
	secret: string,
	address: string,
	channel: string,
	purpose = '',
): string {
	const claims: Record<string, unknown> = {
		a: address,
		s: 'channel',
		ch: channel,
		r: '',
		e: Math.floor(Date.now() / 1000) + 86400,
	}
	if (purpose !== '') {
		claims.p = purpose
	}
	const signed = 'v3.' + encode(claims)
	return `${signed}.${sign(secret, signed)}`
}

/** A link with an expiry: `v2.<claims>.<hmac>`. */
function linkV2(
	secret: string,
	address: string,
	caseRef: string,
	expiresAt: number,
): string {
	const signed = 'v2.' + encode({ a: address, c: caseRef, e: expiresAt })
	return `${signed}.${sign(secret, signed)}`
}

/** A link minted before expiry existed: `<claims>.<hmac>`, no prefix. */
function linkV1(secret: string, address: string, caseRef: string): string {
	const payload = encode({ a: address, c: caseRef })
	return `${payload}.${sign(secret, payload)}`
}

function uniqueAddress(tag: string): string {
	return `e2e-unsub-${tag}-${Date.now()}-${randomBytes(3).toString('hex')}@e2e.example`
}

function userCount(): number {
	const listed = occ().run(['user:list', '--output=json'])
	return Object.keys(JSON.parse(listed)).length
}

/** A browser with no session at all: the recipient. */
async function recipientPage(
	browser: Browser,
	baseURL: string | undefined,
): Promise<Page> {
	const context = await browser.newContext({
		baseURL,
		storageState: { cookies: [], origins: [] },
	})
	return context.newPage()
}

/** Follow the link and press "Stop these messages"; returns the answer's status. */
async function stopFromLink(page: Page, token: string): Promise<number> {
	const shown = await page.goto(`${APP_BASE}/unsubscribe/${token}`)
	expect(shown?.status(), 'following the link changes nothing yet').toBe(200)
	await expect(
		page.getByRole('heading', { name: 'Stop these messages?' }),
	).toBeVisible()
	const [answer] = await Promise.all([
		page.waitForResponse(
			(r) =>
				r.url().includes('/unsubscribe/') && r.request().method() === 'POST',
		),
		page
			.getByRole('button', { name: 'Stop these messages', exact: true })
			.click(),
	])
	return answer.status()
}

/** The admin's Opt-outs page rows for one address. */
async function optOutRows(page: Page, address: string) {
	await page.goto(`${APP_BASE}/outbound/opt-outs`, {
		waitUntil: 'domcontentloaded',
	})
	// The page is a manifest index over the opt-out endpoint: it shows a table
	// once a row exists and "No items found" when none does. Wait for either,
	// so a count of zero is read from a loaded page.
	const main = page.getByRole('main')
	await expect(
		main.getByRole('table').or(main.getByText('No items found')),
	).toBeVisible({ timeout: 20_000 })
	return main.getByRole('table').getByRole('row').filter({ hasText: address })
}

test.describe('the unsubscribe link in a case notification', () => {
	let secret = ''

	test.beforeAll(() => {
		secret = unsubscribeSecret()
	})

	// @e2e outbound-sender-identity::a-requester-stops-the-updates-on-one-case
	// @e2e outbound-sender-identity::a-recipient-without-an-account-stops-a-case
	test('a recipient with no login stops one case, once, without an account', async ({
		browser,
		baseURL,
		page,
	}) => {
		const address = uniqueAddress('case')
		const caseRef = `ZAAK-E2E-${Date.now()}`
		const token = linkV3(
			secret,
			address,
			caseRef,
			Math.floor(Date.now() / 1000) + 86400,
		)
		const usersBefore = userCount()

		const recipient = await recipientPage(browser, baseURL)
		expect(await stopFromLink(recipient, token), 'the stop answers 200').toBe(
			200,
		)
		await expect(
			recipient.getByRole('heading', { name: 'Updates stopped' }),
		).toBeVisible()
		await expect(recipient.locator('div.guest-box')).toContainText(
			'Statutory notices, such as a besluit, are still sent.',
		)

		// Following it again stops nothing new.
		expect(await stopFromLink(recipient, token)).toBe(200)
		await expect(
			recipient.getByRole('heading', { name: 'Updates stopped' }),
		).toBeVisible()
		await recipient.context().close()

		expect(userCount(), 'no account is created for the recipient').toBe(
			usersBefore,
		)

		const rows = await optOutRows(page, address)
		await expect(rows).toHaveCount(1)
		await expect(rows.first()).toContainText(caseRef)
		await expect(rows.first()).toContainText('This case')
		await expect(rows.first()).toContainText('unsubscribe-link')
	})

	// @e2e outbound-sender-identity::a-tampered-link-is-refused
	test('a link whose claims were changed after signing is refused and adds nothing', async ({
		browser,
		baseURL,
		page,
	}) => {
		const address = uniqueAddress('tampered')
		const genuine = linkV3(
			secret,
			uniqueAddress('genuine'),
			'ZAAK-E2E-T',
			Math.floor(Date.now() / 1000) + 86400,
		)
		const [prefix, , signature] = genuine.split('.')
		const forged = `${prefix}.${encode({ a: address, s: 'case', ch: '', r: 'ZAAK-E2E-T', e: Math.floor(Date.now() / 1000) + 86400 })}.${signature}`

		const recipient = await recipientPage(browser, baseURL)
		const shown = await recipient.goto(`${APP_BASE}/unsubscribe/${forged}`)
		expect(shown?.status()).toBe(400)
		await expect(
			recipient.getByRole('heading', { name: 'This link no longer works' }),
		).toBeVisible()
		await expect(recipient.locator('div.guest-box')).toContainText(
			'Nothing was changed.',
		)
		await expect(
			recipient.getByRole('button', {
				name: 'Stop these messages',
				exact: true,
			}),
		).toHaveCount(0)

		// The one-click POST a mail provider sends is refused the same way.
		const posted = await recipient.request.post(
			`${APP_BASE}/unsubscribe/${forged}`,
			{ form: { choice: 'this' } },
		)
		expect(posted.status()).toBe(400)
		await recipient.context().close()

		await expect(await optOutRows(page, address)).toHaveCount(0)
	})

	// @e2e outbound-sender-identity::an-expired-link-is-refused
	test('a correctly signed link past its expiry answers 410 and adds nothing', async ({
		browser,
		baseURL,
		page,
	}) => {
		const address = uniqueAddress('expired')
		const token = linkV2(
			secret,
			address,
			'ZAAK-E2E-X',
			Math.floor(Date.now() / 1000) - 60,
		)

		const recipient = await recipientPage(browser, baseURL)
		const shown = await recipient.goto(`${APP_BASE}/unsubscribe/${token}`)
		expect(shown?.status()).toBe(410)
		await expect(
			recipient.getByRole('heading', { name: 'This link has expired' }),
		).toBeVisible()
		await expect(recipient.locator('div.guest-box')).toContainText(
			'Use the link in a more recent message.',
		)
		const posted = await recipient.request.post(
			`${APP_BASE}/unsubscribe/${token}`,
			{ form: { choice: 'this' } },
		)
		expect(posted.status()).toBe(410)
		await recipient.context().close()

		await expect(await optOutRows(page, address)).toHaveCount(0)
	})

	// @e2e outbound-sender-identity::a-link-from-before-expiry-existed-still-works
	test('a link in the old format still stops the case and is recorded as such', async ({
		browser,
		baseURL,
		page,
	}) => {
		const address = uniqueAddress('v1')
		const caseRef = `ZAAK-E2E-V1-${Date.now()}`
		const token = linkV1(secret, address, caseRef)

		const recipient = await recipientPage(browser, baseURL)
		expect(await stopFromLink(recipient, token)).toBe(200)
		await expect(
			recipient.getByRole('heading', { name: 'Updates stopped' }),
		).toBeVisible()
		await recipient.context().close()

		const rows = await optOutRows(page, address)
		await expect(rows).toHaveCount(1)
		await expect(rows.first()).toContainText('unsubscribe-link-v1')
		await expect(rows.first()).toContainText(caseRef)
	})

	// @e2e outbound-opt-out-authority::a-get-does-not-unsubscribe
	test('following a channel link asks first and stores nothing', async ({
		browser,
		baseURL,
		page,
	}) => {
		const address = uniqueAddress('get')
		const token = linkV3Channel(secret, address, 'email')

		const recipient = await recipientPage(browser, baseURL)
		const shown = await recipient.goto(`${APP_BASE}/unsubscribe/${token}`)
		expect(shown?.status()).toBe(200)
		await expect(
			recipient.getByRole('heading', { name: 'Stop these messages?' }),
		).toBeVisible()
		await expect(recipient.locator('div.guest-box')).toContainText(
			'You will no longer receive these messages by email.',
		)
		await expect(recipient.locator('div.guest-box')).toContainText(
			'Nothing has changed yet.',
		)
		await expect(
			recipient.getByRole('button', {
				name: 'Stop these messages',
				exact: true,
			}),
		).toBeVisible()
		await recipient.context().close()

		await expect(await optOutRows(page, address)).toHaveCount(0)
	})

	// @e2e outbound-opt-out-authority::an-old-case-link-still-works
	test('a version 2 case link minted before channel links still stops its case', async ({
		browser,
		baseURL,
		page,
	}) => {
		const address = uniqueAddress('v2')
		const caseRef = `ZAAK-E2E-V2-${Date.now()}`
		const token = linkV2(
			secret,
			address,
			caseRef,
			Math.floor(Date.now() / 1000) + 86400,
		)

		const recipient = await recipientPage(browser, baseURL)
		expect(await stopFromLink(recipient, token)).toBe(200)
		await expect(
			recipient.getByRole('heading', { name: 'Updates stopped' }),
		).toBeVisible()
		await expect(recipient.locator('div.guest-box')).toContainText(
			'You will no longer receive updates about this case.',
		)
		await recipient.context().close()

		const rows = await optOutRows(page, address)
		await expect(rows).toHaveCount(1)
		await expect(rows.first()).toContainText('This case')
		await expect(rows.first()).toContainText(caseRef)
	})

	// @e2e outbound-opt-out-authority::the-link-in-a-marketing-mail-stops-marketing
	test('the link in a marketing mail stops marketing only, and says so', async ({
		browser,
		baseURL,
		page,
	}) => {
		const address = uniqueAddress('marketing')
		const token = linkV3Channel(secret, address, 'email', 'marketing')

		const recipient = await recipientPage(browser, baseURL)
		expect(await stopFromLink(recipient, token)).toBe(200)
		const box = recipient.locator('div.guest-box')
		await expect(
			recipient.getByRole('heading', { name: 'Updates stopped' }),
		).toBeVisible()
		await expect(box).toContainText(
			'You will no longer receive newsletters and campaigns by email.',
		)
		await expect(box).toContainText(
			'Other messages, such as appointment reminders, still arrive.',
		)
		await expect(box).toContainText(
			'Statutory notices, such as a besluit, are still sent.',
		)
		await recipient.context().close()

		await expect(await optOutRows(page, address)).toHaveCount(1)
		// The page shows no purpose column; the list it reads carries it.
		const list = await page.request.get(
			`${APP_BASE}/api/outbound/opt-outs?limit=500`,
			{
				headers: { 'OCS-APIRequest': 'true' },
			},
		)
		const row = (
			(await list.json()).results as Array<Record<string, string>>
		).find((r) => r.address === address)
		expect(row?.purpose).toBe('marketing')
		expect(row?.channel).toBe('email')
		expect(row?.state).toBe('opted-out')
	})
})
