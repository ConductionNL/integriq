/*!
 * SPDX-FileCopyrightText: 2026 Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright globalSetup — logs into Nextcloud once and persists the
 * resulting cookie jar / localStorage to `tests/e2e/.auth/admin.json`.
 * Every spec then reuses that storage state via the `use.storageState`
 * setting in playwright.config.ts, so individual tests start from an
 * authenticated session without each one paying the login cost.
 *
 * Why a real browser login (instead of POSTing to /login directly):
 * Nextcloud's login form ships a CSRF token (`requesttoken`) plus a
 * `oc_session_passphrase` cookie that must be set in the same browser
 * context. Driving the form via Playwright sidesteps having to
 * reverse-engineer the token-rotation contract, which has shifted across
 * NC 28 / 29 / 30.
 *
 * Pattern reference: ADR-030 (hydra/openspec/architecture/), mirrored
 * from decidesk's journeydoc setup.
 */

import type { FullConfig } from '@playwright/test'

import { seedFirstVisitOverlaysSeen } from '@conduction/nextcloud-vue/testing/playwright'
import { chromium, request } from '@playwright/test'
import { execSync } from 'child_process'
import * as fs from 'fs'
import * as path from 'path'
import { BASE_URL } from './support/baseUrl.ts'

const AUTH_DIR = path.resolve(__dirname, '.auth')
const STORAGE_STATE = path.join(AUTH_DIR, 'admin.json')
const APP_ROOT = path.resolve(__dirname, '..', '..')
const BUNDLE_PATH = path.join(APP_ROOT, 'js', 'integriq-main.js')

/**
 * Ensure the webpack bundle exists before specs hit `/apps/integriq/`.
 *
 * The shared `ConductionNL/.github/quality.yml` Playwright job runs
 * `npm ci` + `npx playwright install` before the spec run, but never
 * `npm run build`. On a fresh CI VM the `js/integriq-main.js`
 * artefact doesn't exist, so the rendered page loads a 404 script tag
 * and the Vue app never mounts — every selector wait then times out.
 *
 * Locally, the dev container typically mounts a *separate* checkout
 * into `custom_apps/integriq` and serves that build, so this
 * step is a no-op when the bundle is already present.
 */
function ensureBundleBuilt(): void {
	if (fs.existsSync(BUNDLE_PATH)) {
		return
	}

	console.log(
		`[playwright globalSetup] bundle missing at ${BUNDLE_PATH}; running 'npm run build' once…`,
	)
	execSync('npm run build', { cwd: APP_ROOT, stdio: 'inherit' })
}

async function ensureNextcloudReachable(baseURL: string): Promise<void> {
	const ctx = await request.newContext()
	try {
		const res = await ctx.get(`${baseURL}/status.php`, {
			failOnStatusCode: false,
		})
		if (!res.ok()) {
			throw new Error(
				`Nextcloud status.php returned ${res.status()} at ${baseURL}. `
					+ `Make sure the docker container is running and reachable.`,
			)
		}
		const body = await res.json().catch(() => ({}))
		if (!body || body.installed !== true) {
			throw new Error(
				`Nextcloud at ${baseURL} is not installed (status.php = ${JSON.stringify(body)}).`,
			)
		}
	} finally {
		await ctx.dispose()
	}
}

export default async function globalSetup(config: FullConfig): Promise<void> {
	// BASE_URL is the single authoritative target (see support/baseUrl.ts).
	// The old `?? 'http://localhost:8080'` tail meant a config that failed to
	// carry a baseURL silently logged in to the shared dev container.
	const baseURL =
		(config.projects[0]?.use?.baseURL as string | undefined) ?? BASE_URL
	const username = process.env.NC_ADMIN_USER ?? 'admin'
	const password = process.env.NC_ADMIN_PASS ?? 'admin'

	ensureBundleBuilt()
	await ensureNextcloudReachable(baseURL)
	fs.mkdirSync(AUTH_DIR, { recursive: true })

	const browser = await chromium.launch()
	const context = await browser.newContext({ baseURL })
	const page = await context.newPage()

	// Hit the login form so the CSRF token + session passphrase land in
	// the browser jar.
	await page.goto('/index.php/login')
	await page.locator('input[name="user"]').fill(username)
	await page.locator('input[name="password"]').fill(password)
	// Click Submit and wait up to 30s for the URL to leave the login page.
	// Use Promise.race: either the navigation resolves, or a 30s timeout.
	// NC redirects to /apps/dashboard/ on success; on brute-force block
	// it stays on /login with an error message.
	await Promise.all([
		page
			.waitForURL((url) => !/\/login/.test(url), { timeout: 30_000 })
			.catch(() => null),
		page.locator('button[type="submit"]').first().click(),
	])

	const currentUrl = page.url()
	if (/\/login/.test(currentUrl)) {
		// Check for a visible error message that would explain why login failed.
		const errorText = await page
			.locator('.warning, .error, [class*="error"]')
			.first()
			.textContent()
			.catch(() => '')
		throw new Error(
			`Login appears to have failed — still on ${currentUrl}. `
				+ `Error on page: "${errorText}". `
				+ `Check NC_ADMIN_USER / NC_ADMIN_PASS (defaults admin/admin).`,
		)
	}

	// Seed the nc-vue first-visit overlays as "already seen" for this origin
	// BEFORE any spec loads the app, using the shared helpers rather than a
	// hand-rolled localStorage write.
	//
	// `useSupportDialog` (mode `'server'`, wired by CnAppRoot with
	// `app-id="integriq"`) treats
	// `localStorage['cn-support-dialog-shown:integriq'] === '1'` as the
	// authoritative "already seen" signal and never opens the dialog when it is
	// set. Seeding means the support-dialog `modal-mask` never mounts, so it can
	// never intercept the pointer events that `expandNavGroups` / `navTo` rely
	// on. Seeding also decouples the harness from the server preferences
	// endpoint: on a fresh browser with no flag, a non-2xx GET of that endpoint
	// sends the composable down its fail-open catch branch and re-opens the
	// dialog on every load.
	//
	// The app id MUST be named explicitly here. `seedSupportDialogSeen(page,
	// '*')` installs a `Storage.prototype.getItem` shim but deliberately skips
	// writing concrete keys, and a shim lives on the page — it does NOT survive
	// into the `storageState` file this setup persists. Passing 'integriq'
	// takes the write-through branch, so the flag rides in storageState and is
	// durable for every spec, context and browser in the run.
	//
	// `seedWalkthroughSeen` is included via seedFirstVisitOverlaysSeen even
	// though this app ships no CnWalkthrough — it is inert here and keeps the
	// harness correct if one is ever added.
	// ⚠️ The `/index.php/` prefix is load-bearing, and this is the worst place
	// to get it wrong. CI serves Nextcloud with `php -S` and no router script,
	// where `/apps/integriq/` is a real directory with no index.php inside
	// and therefore 404s (measured; the pretty form only works behind Apache +
	// `.htaccess`). A 404 page still shares the origin, so the localStorage
	// seed below would appear to succeed — but the page carries no
	// `OC.requestToken`, so the first-run-wizard dismissal a few lines down
	// silently fails, and the wizard then intercepts pointer events in every
	// spec without hiding anything a visibility assertion looks at.
	await page.goto('/index.php/apps/integriq/')
	await seedFirstVisitOverlaysSeen(page, 'integriq')

	// Retire Nextcloud's own first-run wizard for this user.
	//
	// The wizard mounts as `#firstrunwizard`, a `[role="dialog"]` carrying
	// `modal-mask--opaque`, and it is the *other* full-screen overlay a fresh
	// instance puts in front of the app — the CnSupportDialog seed above says
	// nothing about it. Its failure mode is the nasty one: it hides nothing that
	// a visibility assertion looks at, so `toBeVisible()` on the page's own
	// buttons keeps passing and only the *click* is intercepted
	// ("subtree intercepts pointer events"). Two specs died exactly that way.
	//
	// Worse, it is itself a `[role="dialog"]`, so a spec that reaches for
	// `getByRole('dialog').first()` after a click that never landed can match the
	// wizard and pass green against the wrong element.
	//
	// `DELETE /apps/firstrunwizard/wizard` is the app's own dismissal route and
	// records the result server-side against this user, so unlike a localStorage
	// seed it holds for every spec, context and browser in the run. Issued from
	// inside the page so the session cookie and CSRF token come along for free.
	// Best-effort: an instance without the wizard app installed simply 404s.
	const wizardStatus = await page.evaluate(async () => {
		try {
			const token =
				(window as unknown as { OC?: { requestToken?: string } }).OC
					?.requestToken ?? ''
			const res = await fetch('/index.php/apps/firstrunwizard/wizard', {
				method: 'DELETE',
				headers: { requesttoken: token },
			})
			return res.status
		} catch {
			return -1
		}
	})
	if (wizardStatus !== 200 && wizardStatus !== 404) {
		console.warn(
			`[playwright globalSetup] first-run wizard dismissal returned ${wizardStatus}; `
				+ 'specs may hit an overlay that blocks clicks without hiding anything.',
		)
	}

	// Answer this app's OWN setup wizard (CnSetupWizard, `cn-wizard-dialog`)
	// on a fresh instance. CnAppRoot opens it while any optional step is
	// outstanding, and its mask intercepts every click exactly like the two
	// overlays above (walked on a clean NC 34 rig, 28 Nov 2026: the approval
	// specs' 'Add Rule' and 'Approve' clicks timed out under it). The demo-data
	// step is the only one the server can report open; `skip-demo-data` is the
	// wizard's own "None" answer and answers both its steps. Only sent while
	// that step is open, so an instance where someone already loaded or
	// declined a dataset is left exactly as it is. Best-effort, like above.
	const setupStatus = await page.evaluate(async () => {
		try {
			const token =
				(window as unknown as { OC?: { requestToken?: string } }).OC
					?.requestToken ?? ''
			const headers = { requesttoken: token, Accept: 'application/json' }
			const status = await fetch('/index.php/apps/integriq/api/setup/status', {
				headers,
			})
			if (status.ok === false) {
				return status.status
			}
			const body = (await status.json()) as {
				steps?: Record<string, { done?: boolean }>
			}
			if (body.steps?.['demo-data']?.done !== false) {
				return 200
			}
			const res = await fetch(
				'/index.php/apps/integriq/api/setup/action/skip-demo-data',
				{
					method: 'POST',
					headers,
				},
			)
			return res.status
		} catch {
			return -1
		}
	})
	if (setupStatus !== 200) {
		console.warn(
			`[playwright globalSetup] integriq setup wizard answer returned ${setupStatus}; `
				+ 'specs may hit the setup wizard, which blocks clicks without hiding anything.',
		)
	}

	// NOTE: the walkthrough this PR adds needs no suppression here. The
	// `seedFirstVisitOverlaysSeen(page, 'integriq')` call above already covers
	// it — that helper calls `seedWalkthroughSeen`, which writes the same
	// `cn-walkthrough-seen:integriq` key with the same `999.0.0` sentinel this
	// file would otherwise hand-roll. The comment there anticipated exactly
	// this ("inert here and keeps the harness correct if one is ever added");
	// adding the tour is what makes it live.

	await context.storageState({ path: STORAGE_STATE })
	await browser.close()
}
