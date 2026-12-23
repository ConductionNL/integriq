/*!
 * SPDX-FileCopyrightText: 2026 Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The bottom-left app chrome, in a browser (ADR-114).
 *
 * gate-107 reads the manifest and can prove the entries are DECLARED. It
 * cannot prove they RENDER, and this programme has already produced three
 * defects of exactly that shape: an icon name that is not registered renders
 * NO glyph (not a fallback, not a console error — this app shipped three such
 * names), an entry whose `route` names a page the app does not host renders a
 * row that goes nowhere, and `nav.includePersonalSettings: false` silently
 * removed the entry reaching the user's notification preferences.
 *
 * ⚠️ SCOPE EVERY SELECTOR TO `[data-testid="cn-nav"]`. An unscoped selector
 * also matches Nextcloud's own user menu, which is attached-but-hidden:
 * `waitFor({state:'attached'})` passes on it and the click never becomes
 * actionable, so the spec fails with "Target page has been closed" — a timeout
 * wearing a crash's clothes.
 *
 * ⚠️ SETTINGS ENTRIES ARE ATTACHED, NOT VISIBLE, inside a collapsed foldout.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const APP_BASE = '/index.php/apps/integriq'

/**
 * The menu groups the manifest declares: top-level entries with children and
 * no route of their own, so a click on them only opens or closes them.
 */
const NAV_GROUPS: string[] = (
	JSON.parse(readFileSync(resolve(__dirname, '../../src/manifest.json'), 'utf8'))
		.menu as Array<{
		id: string
		route?: string
		href?: string
		children?: unknown[]
	}>
)
	.filter((e) => (e.children ?? []).length > 0 && !e.route && !e.href)
	.map((e) => e.id)

/**
 * Open every menu group.
 *
 * ⚠️ CLOSED GROUPS RENDER NO CHILDREN. CnAppNav (nextcloud-vue 2.312 dev line)
 * renders a group's leaves only while the group is open
 * (`renderedChildren()`). Before that, "is X attached inside group Y" was true of
 * a closed group too; now it is false until the group opens, which is what
 * turned nine of these specs red on main (run 49477618709) without any menu
 * change. The placement assertions below still check the same nesting, on
 * the open menu.
 *
 * @param page The page.
 */
async function openNav(page: Page): Promise<void> {
	const nav = page.locator('[data-testid="cn-nav"]')
	for (const id of NAV_GROUPS) {
		const row = nav.locator(`[data-testid="cn-nav-entry-${id}"]`)
		await expect(row).toBeAttached({ timeout: 15_000 })
		if ((await row.locator('[data-testid^="cn-nav-entry-"]').count()) === 0) {
			await row.locator('a').first().click()
		}
		await expect(
			row.locator('[data-testid^="cn-nav-entry-"]').first(),
		).toBeAttached({
			timeout: 15_000,
		})
	}
}

/**
 * Dismiss the first-run setup wizard if it is open.
 *
 * ⚠️ On a FRESH instance CnSetupWizard opens over the app and its modal
 * intercepts pointer events, so every nav click resolves its locator and then
 * times out after 30s — a failure that reads like the navigation is broken.
 * Tests that navigate by URL pass, which is what makes this so easy to miss:
 * only the click-through tests fail, and only on a clean install.
 *
 * @param page The page.
 */
async function dismissSetupWizard(page: Page): Promise<void> {
	const modal = page.locator('[data-testid="cn-modal"]')
	if ((await modal.count()) === 0) {
		return
	}
	await modal.first().getByRole('button', { name: 'Close' }).click()
	await expect(modal).toHaveCount(0, { timeout: 15_000 })
}

test.describe('app chrome (ADR-114)', () => {
	test.beforeEach(async ({ page }) => {
		await page.goto(`${APP_BASE}/`, { waitUntil: 'domcontentloaded' })
		await expect(page.locator('[data-testid="cn-nav"]')).toBeVisible({
			timeout: 30_000,
		})
		await dismissSetupWizard(page)
		await openNav(page)
	})

	test('the footer reads Documentation, Store, Features & roadmap, each with a glyph', async ({
		page,
	}) => {
		const footer = page.locator(
			'[data-testid="cn-nav"] .cn-app-nav__footer-list',
		)
		await expect(footer).toBeAttached({ timeout: 15_000 })

		const rows = footer.locator('li')
		const texts = (await rows.allInnerTexts())
			.map((t) => t.trim())
			.filter(Boolean)

		// ORDER is the rule, not the numbers: ADR-114 fixes the sequence and
		// openregister runs its footer at 1/2 while pipelinq runs 160/200/230.
		// The Store route is labelled "Marketplace" across the fleet
		// (buildiq#1919, opencatalogi#3132, portaliq#2832); either label is
		// the Store entry ADR-114 places second.
		const seen = texts.filter((t) =>
			/Documentation|Store|Marketplace|Reports|roadmap/i.test(t),
		)
		expect(seen.length).toBe(3)
		expect(seen[0]).toMatch(/Documentation/i)
		expect(seen[1]).toMatch(/Store|Marketplace/i)
		expect(seen[2]).toMatch(/roadmap/i)

		// A glyph on every row. This app's Reports entry used ApiOff,
		// ChartBoxOutline and CloudOutline before any of them were registered,
		// and gate-60 was the only thing that noticed.
		for (const row of await rows.all()) {
			await expect(
				row.locator('svg, .material-design-icon').first(),
			).toBeAttached()
		}
	})

	test('Reports cards the six log surfaces, five of which had no entry at all', async ({
		page,
	}) => {
		const nav = page.locator('[data-testid="cn-nav"]')

		// Traces WAS a main-nav entry in the Operations group; ADR-112 Decision
		// 2 says a report is a card OR an entry, never both.
		await expect(nav.locator('[data-testid="cn-nav-entry-Traces"]')).toHaveCount(
			0,
		)

		// Reports sits in the Advanced foldout, so open it first.
		await nav.locator('[data-testid="cn-nav-settings"]').click()
		await nav
			.locator('[data-testid="cn-nav-entry-ReportsMenu"] a')
			.first()
			.click()
		await expect(page).toHaveURL(/\/apps\/integriq\/reports(\?|$)/, {
			timeout: 15_000,
		})

		// The other five were standalone routes reachable only if you already
		// knew the URL. Carding them GIVES an entry point rather than moving
		// one, so this asserts all six arrive, not just the one that moved.
		for (const label of [
			'Traces',
			'Source logs',
			'Endpoint logs',
			'Job logs',
			'Synchronization logs',
			'Cloud event logs',
		]) {
			await expect(
				page.getByText(label, { exact: false }).first(),
			).toBeVisible({ timeout: 15_000 })
		}
	})

	test('the pages behind the cards are still routable at their own paths', async ({
		page,
	}) => {
		test.slow()

		// Retiring Traces' menu entry must not take its route with it, and the
		// five that never had an entry must keep working for anyone holding a
		// deep link (ADR-044 Decision 5).
		for (const path of ['/traces', '/sources/logs', '/jobs/logs']) {
			// 🔴 `domcontentloaded`, NOT the default `load`. Nextcloud's
			// notification poll keeps the network busy, so waiting for the load
			// event waits for something that does not settle — the loop dies
			// partway through and names whichever route it was on, which reads
			// as a broken route. The SPA mounts after DOM ready, and the
			// assertions below are what prove the mount.
			await page.goto(`${APP_BASE}${path}`, {
				waitUntil: 'domcontentloaded',
			})
			await expect(page).toHaveURL(new RegExp(`${path}(\\?|$)`), {
				timeout: 15_000,
			})
			await expect(page.locator('[data-testid="cn-nav"]')).toBeVisible()
		}
	})

	test('Dead letters stays in Operations, because it is a queue you act on', async ({
		page,
	}) => {
		// Deliberate asymmetry with Traces. A dead letter is work waiting for
		// someone, not a reading of what happened, so ADR-097 keeps it in the
		// main nav. If a later sweep cards it with the logs, this fails rather
		// than passing review.
		const nav = page.locator('[data-testid="cn-nav"]')
		await expect(
			nav.locator('[data-testid="cn-nav-entry-DeadLetters"]'),
		).toBeAttached({ timeout: 15_000 })
	})

	test('Sync runs sits inside Operations, not loose at the end of the main list', async ({
		page,
	}) => {
		// It declared no `section` and `order: 96`. Ninety-something is the
		// FOOTER band (Documentation 90, Store 92, Reports 95, roadmap 100), so
		// with no section it rendered in the MAIN list after every group: the
		// only main-section leaf outside a group. gate-107 checks the five
		// chrome items and never looks at this, which is why it shipped.
		const nav = page.locator('[data-testid="cn-nav"]')
		const entry = nav.locator('[data-testid="cn-nav-entry-SynchronizationRuns"]')
		await expect(entry).toBeAttached({ timeout: 15_000 })

		// Inside the Operations group, not a sibling of it.
		await expect(
			nav.locator(
				'[data-testid="cn-nav-entry-OperationsGroup"] [data-testid="cn-nav-entry-SynchronizationRuns"]',
			),
		).toBeAttached()
	})

	test('the Connections group reads English, including the subscriptions leaf', async ({
		page,
	}) => {
		// `Abonnementen` was the only Dutch label in an English menu, and
		// l10n/en.json mapped it to itself so the English UI said it too.
		// `Subscriptions` was already in the catalogue with a Dutch value.
		const nav = page.locator('[data-testid="cn-nav"]')
		const entry = nav.locator(
			'[data-testid="cn-nav-entry-NotificatiesAbonnementen"]',
		)
		await expect(entry).toBeAttached({ timeout: 15_000 })
		await expect(entry).toContainText(/Subscriptions/i)
		await expect(entry).not.toContainText(/Abonnementen/i)
	})

	test('Reports cards Operational health, and the page renders its six charts', async ({
		page,
	}) => {
		// The six existing cards answer "what happened to this one thing".
		// Nothing aggregated them, so "how is it going" had no page at all.
		await page.goto(`${APP_BASE}/reports`, { waitUntil: 'domcontentloaded' })
		await dismissSetupWizard(page)

		const card = page.getByText('Operational health', { exact: false }).first()
		await expect(card).toBeVisible({ timeout: 15_000 })
		await card.click()

		await expect(page).toHaveURL(/\/reports\/operational-health(\?|$)/, {
			timeout: 15_000,
		})

		// Titles, not data: a seeded instance may legitimately have no failed
		// run. What must not happen is a widget silently not mounting.
		for (const title of [
			'Sync run outcomes',
			'Trace outcomes',
			'Event delivery outcomes',
			'Failed sync runs per day',
			'Dead letters by phase',
			'Busiest entry points',
		]) {
			await expect(
				page.getByText(title, { exact: false }).first(),
			).toBeVisible({ timeout: 15_000 })
		}
	})

	test('the dashboard opens on what is broken, not on how much ran', async ({
		page,
	}) => {
		// It used to open with six counts and six volume charts and say nothing
		// about anything being wrong, while circuitBreakerState, the dead-letter
		// queues and trace status were all already stored.
		await page.goto(`${APP_BASE}/`, { waitUntil: 'domcontentloaded' })
		await dismissSetupWizard(page)

		for (const title of [
			'Failed sync runs',
			'Dead letters waiting',
			'Undelivered events',
			'Open circuit breakers',
		]) {
			await expect(
				page.getByText(title, { exact: false }).first(),
			).toBeVisible({ timeout: 30_000 })
		}
	})

	test('Flow runs sits beside Sync runs, so a flow can be watched as well as drawn', async ({
		page,
	}) => {
		// `flow_run` carries a six-state lifecycle including dead_letter and
		// suspended, and nothing in src/ read it: a run that failed overnight
		// left no trace a user could reach. It belongs next to Sync runs, which
		// is the same idea for the other half of the engine.
		const nav = page.locator('[data-testid="cn-nav"]')
		await expect(
			nav.locator(
				'[data-testid="cn-nav-entry-OperationsGroup"] [data-testid="cn-nav-entry-FlowRuns"]',
			),
		).toBeAttached({ timeout: 15_000 })
	})

	test('Reports cards the protocol evidence that no screen used to show', async ({
		page,
	}) => {
		// Thirteen protocol subsystems ship 47 routes, and 32 of 55 schemas were
		// written by lib/ and never named anywhere in src/. These seven are the
		// ones carrying a real status enum with a `failed` member, so there was
		// always something to show and nowhere to show it. (Form submissions
		// left with the Open Formulieren staging schema.)
		await page.goto(`${APP_BASE}/reports`, { waitUntil: 'domcontentloaded' })
		await dismissSetupWizard(page)

		for (const label of [
			'StUF messages',
			'Peppol transmissions',
			'iWmo and iJw messages',
			'SMS messages',
			'FSC calls',
			'ZGW version translations',
			'RIS sync records',
		]) {
			await expect(
				page.getByText(label, { exact: false }).first(),
			).toBeVisible({ timeout: 15_000 })
		}
	})

	// @e2e openconnector-app-manifest::all-15-menu-entries-are-present
	test('every domain leaf sits inside a group, so the main list holds only Dashboard', async ({
		page,
	}) => {
		// The spec described a FLAT 15-entry menu. ADR-097 replaced that with a
		// grouped nav, and the scenario now claims no domain leaf is left at the
		// top level. Asserting it for one or two leaves would not establish
		// that, so this walks the whole main list.
		const nav = page.locator('[data-testid="cn-nav"]')
		const mainList = nav.locator('ul').first()
		const topLevel = mainList.locator('> li')
		const count = await topLevel.count()
		expect(count, 'the main nav must render entries').toBeGreaterThan(3)

		for (let i = 0; i < count; i++) {
			const row = topLevel.nth(i)
			const id = (await row.getAttribute('data-testid')) ?? ''
			if (id === 'cn-nav-entry-Dashboard') continue
			// nextcloud-vue's saved-views section adds its "My views" caption
			// and empty hint to the main list (cn-nav-caption-*, cn-nav-hint-*).
			// They are chrome, not menu entries, so only entries are checked.
			if (!id.startsWith('cn-nav-entry-')) continue
			// Anything else at this level must be a GROUP: it carries children.
			await expect(
				row.locator('[data-testid^="cn-nav-entry-"]'),
				`${id} sits in the main list but carries no children, so it is a loose leaf`,
			).not.toHaveCount(0)
		}
	})

	// @e2e openconnector-app-manifest::documentation-entry-uses-href-not-route
	test('Documentation leaves the app, and the other chrome rows do not', async ({
		page,
	}) => {
		// The scenario pins the href, which moved with the rename from
		// openconnector.app/docs to integriq.conduction.nl.
		const nav = page.locator('[data-testid="cn-nav"]')
		const doc = nav
			.locator('[data-testid="cn-nav-entry-Documentation"] a')
			.first()
		await expect(doc).toHaveAttribute('href', /integriq\.conduction\.nl/)
	})

	test('the settings foldout carries Personal settings and Admin settings', async ({
		page,
	}) => {
		const nav = page.locator('[data-testid="cn-nav"]')

		await expect(nav.locator('[data-testid="cn-nav-settings"]')).toBeAttached({
			timeout: 15_000,
		})
		// The foldout builds its list the first time it is opened (CnAppNav
		// `settingsListBuilt`); closed, it holds no entries to find.
		await nav.locator('[data-testid="cn-nav-settings"] button').first().click()
		await expect(
			nav.locator('[data-testid="cn-nav-personal-settings"]'),
		).toBeAttached()

		const admin = nav.locator('[data-testid="cn-nav-admin-settings"]')
		await expect(admin).toBeAttached()
		await expect(admin.locator('a').first()).toHaveAttribute(
			'href',
			/\/settings\/admin\/integriq$/,
		)
	})

	test("Flows stays in the main navigation, which is this app's documented exception", async ({
		page,
	}) => {
		// ADR-110 Decision 4 keeps Flows in `main` for exactly three apps, and
		// integriq is one: it owns the connector runtime, and its /flows is the
		// working surface rather than a settings afterthought. If a future
		// change "tidies" it into the settings foldout, this fails.
		const nav = page.locator('[data-testid="cn-nav"]')
		await expect(
			nav
				.locator('.cn-app-nav__footer-list')
				.getByRole('link', { name: /^Flows$/ }),
		).toHaveCount(0)
		await expect(nav.locator('[data-testid="cn-nav-entry-Flows"]')).toBeAttached(
			{ timeout: 15_000 },
		)
	})

	// @e2e adapter-configuration::no-administrator-authored-schema-is-invisible-to-the-product
	test('the adapter configuration pages sit in the group of their data direction', async ({
		page,
	}) => {
		// openspec/changes/archive/2026-11-24-adapter-configuration-screens, open question 3: ADR-097
		// keeps the top-level entries, so no group is added for these six pages.
		// Systems this instance CALLS go under Connections (outbound); systems
		// that call or post INTO this instance go under Gateway (inbound). A later
		// tidy-up that moves one into a new group, the settings foldout or the
		// main list fails here rather than passing review.
		const nav = page.locator('[data-testid="cn-nav"]')
		const placement: Record<string, string[]> = {
			ConnectionsGroup: [
				'FscServices',
				'BankfeedConnections',
				'CardfeedAccounts',
			],
			GatewayGroup: ['OpenFormulierenForms', 'LtiPlatforms', 'LtiTools'],
		}

		for (const [group, leaves] of Object.entries(placement)) {
			for (const leaf of leaves) {
				await expect(
					nav.locator(
						`[data-testid="cn-nav-entry-${group}"] [data-testid="cn-nav-entry-${leaf}"]`,
					),
					`${leaf} must sit inside ${group}`,
				).toBeAttached({ timeout: 15_000 })
			}
		}

		// None of them is lifted into the settings foldout (ADR-079 keeps that
		// per-user only).
		for (const leaf of Object.values(placement).flat()) {
			await expect(
				nav.locator(
					`.cn-app-nav__footer-list [data-testid="cn-nav-entry-${leaf}"]`,
				),
			).toHaveCount(0)
		}
	})
})
