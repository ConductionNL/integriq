/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Chain E regression: manifest-driven page smoke test.
 *
 * Most integriq pages render via nc-vue's built-in `CnIndexPage` /
 * `CnDetailPage` / `CnLogsPage` / `CnDashboardPage`, with their CRUD wired
 * against OR's `/api/objects/integriq/{schema}/*` routes. Ten pages are
 * `type: custom` and render a bespoke component named by the manifest.
 *
 * This spec navigates to EVERY manifest page route and asserts:
 *   - the SPA shell mounts (`#app-content` is present)
 *   - no console errors fire during initial mount
 *   - the rendered page contains either a list/grid/header (data path)
 *     or an empty-state message (cold-start path) — either is acceptable
 *
 * Read-only: these tests do NOT create / mutate data; they validate the
 * pages LOAD against a running container. Per-page CRUD flows live in
 * separate specs (sources-crud.spec.ts, etc.).
 *
 * WHY THE PAGE TABLE IS WRITTEN OUT AND THEN GUARDED
 * --------------------------------------------------
 * `MANIFEST_PAGES` used to be a hand-maintained list with a comment claiming
 * it held "24 manifest pages". The manifest has since grown to 35 and nothing
 * compared the two, so ten pages — every `type: custom` screen added after the
 * list was written, plus `Flows` and `Traces` — were never navigated to by any
 * test. The list had also gone stale in the other direction: it still drove
 * `/import`, a route the manifest no longer declares, and passed, because the
 * router silently lands an unknown hash on the dashboard and the dashboard
 * mounts fine. A stale table does not fail; it quietly tests the wrong page.
 *
 * The table is still literal, because the component names have to be readable
 * here (both for a human debugging a failure and for gate-26 visual-coverage,
 * which asks whether any e2e test drives a given page component). What is new
 * is `manifest page table is complete and current` below: it reads
 * `src/manifest.json` and asserts the table matches it exactly — id, route,
 * type and component. Add a page to the manifest without adding it here and
 * that test fails naming the page.
 *
 * Cross-ref:
 * - openspec/specs/openconnector-frontend-vue-rewrite/spec.md
 * - src/manifest.json
 */

import type { ConsoleMessage, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
/*
 * SCENARIOS THIS FILE PROVES.
 *
 * Each tag below was checked by reading the scenario's GIVEN/WHEN/THEN in the
 * spec and the assertion in this file side by side; a tag is here only when the
 * assertions establish the scenario's THEN, not merely touch its subject. The
 * page-mount tags cover the loop at `manifest pages — schema-driven render`,
 * which drives every manifest route and asserts the shell mounted, that content
 * rendered inside `#app-content`, and that no console errors fired.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * BEFORE YOU ADD AN @e2e TAG: VERIFY THE TEST BODY, NOT A GREP.
 *
 * There is a real technique here — a scenario whose coverage already exists but
 * is recorded as an `@e2e exclude` instead of an anchor should be anchored, and
 * that costs no new tests. There is also a way to get it exactly wrong, and the
 * two look identical from the command line.
 *
 * `grep -rl <capability> tests/e2e/` HITTING IS NOT EVIDENCE. A sibling app
 * applied this technique to a waiver that looked just like the ones below —
 * reason naming a future action, change archived weeks ago, grep hit present —
 * and the hit turned out to be an explanatory COMMENT inside a test about
 * something else. The two waived scenarios had no relevant assertion anywhere.
 * Anchoring there would have closed a coverage finding by annotating untested
 * code: the precise defect this gate exists to catch, reproduced by hand.
 *
 * The rule: open the test, read its assertions, and satisfy yourself that they
 * establish the scenario's THEN. If they only touch the subject, or assert
 * something weaker, leave the finding visible and say why — see the
 * "NOT tagged here, deliberately" list below, which exists for exactly that.
 *
 * The same rule applies in the other direction when auditing an existing
 * `@e2e exclude`. Reasons that name a path or a `Class::method` are usually
 * true; pathless ones ("verified by PHPUnit") usually are not, and correcting
 * them makes the uncovered count RISE. That is the honest outcome, not a
 * regression — a waiver whose promised test never arrived was hiding the gap,
 * not filling it.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * @e2e openconnector-app-manifest::manifest-file-present-at-canonical-path
 * @e2e openconnector-app-manifest::version-field-is-valid-semver
 * @e2e openconnector-app-manifest::dashboard-page-type-is-dashboard
 * @e2e openconnector-app-manifest::log-pages-use-type-logs
 * @e2e openconnector-app-manifest::detail-pages-carry-id-parameter-in-route
 * @e2e approval-workflow::approvals-list-page-mounts-and-shows-content
 * @e2e openconnector-comprehensive-tests::endpointsspects-page-loads
 *
 * Read before adding, per the rule above. The page-mount loop drives EVERY
 * manifest route, asserts the router matched, that content rendered inside
 * #app-content and that no console error fired; `manifest page table is
 * complete and current` pins each page's declared TYPE. Together those
 * establish that a page of the declared type renders at its route, which is
 * what these four scenarios claim.
 * @e2e openconnector-frontend-vue-rewrite::navigation-routes-to-the-correct-page
 * @e2e openconnector-frontend-vue-rewrite::sources-index-page-renders-via-cnindexpage
 * @e2e openconnector-frontend-vue-rewrite::rules-page-uses-schema-driven-ui
 * @e2e openconnector-frontend-vue-rewrite::mapping-detail-page-renders-the-mappingeditor-as-a-widget
 *
 * NOT tagged here, deliberately, though this file touches their subject:
 *   openconnector-app-manifest::schema-field-is-present-and-correct — the
 *     scenario demands the $schema value EQUAL the full published URL; the
 *     assertion below only matches the filename suffix.
 *   flow-orchestration::flows-index-page-mounts-and-lists-flows — the mount is
 *     proven, but the scenario also requires each flow's name, enabled state
 *     and last-run status to be shown, which nothing here asserts.
 *   openconnector-direct-or-usage::dashboard-page-uses-declarative-manifest-widgets-not-the-deleted-controller
 *     — the manifest type and the mount are proven; that widget counts resolve
 *     via dataSource blocks against OR's aggregate endpoint is not.
 */
// In Nextcloud installs with `htaccess.RewriteBase => '/'` (the
// default for the apache-served dev container) `generateUrl` returns
// `/apps/integriq` and the Vue Router's `base` is set to that —
// any URL prefixed with `/index.php/` then sits outside the router
// base, so no route matches and the page renders empty. In CI's php -S
// install (no htaccess processing) the inverse is true and only the
// `/index.php/...` form works. Resolve at runtime via a HEAD probe.
// 🔴 The candidate-probe that used to live here could not answer that
// question. Nextcloud serves the IDENTICAL SPA shell under both prefixes, so
// `res.ok() && body.includes('integriq-main.js')` is true for the first
// candidate every time — and on CI that is the prefix the router does NOT
// honour. Every one of the 36 mount tests below therefore navigated to a URL
// outside the router base, fell through the `'/:pathMatch(.*)*'` catch-all,
// landed on the DASHBOARD, and then passed: they asserted only
// "innerHTML.length > 100 and no console errors", which the dashboard
// satisfies. 36 green tests photographing one page.
//
// Resolution now comes from `OC.generateUrl` — the function src/main.js itself
// calls to build the router base — and each test asserts the router MATCHED
// before looking at anything.
import { expectRouteMatched, resolveAppRoot } from '../support/appRoot.ts'

async function rootUrl(page: Page): Promise<string> {
	return await resolveAppRoot(page)
}

/** One manifest page, transcribed verbatim from src/manifest.json. */
type ManifestPage = {
	/** `id` in the manifest. */
	id: string
	/** `route` in the manifest, parameter placeholders included. */
	route: string
	/** `type` in the manifest. */
	type: string
	/** `component` for `type: custom` pages; absent for renderer-drawn types. */
	component?: string
}

/**
 * Every manifest page the app renders (79 on 2026-11-21: 54 in
 * `src/manifest.json`, 25 from the `src/manifest.d` fragments). Kept in
 * manifest order, fragments last, so a diff against the manifest reads
 * straight down.
 *
 * Guarded by `manifest page table is complete and current` — do not edit this
 * without editing the manifest, or vice versa.
 */
const MANIFEST_PAGES: ManifestPage[] = [
	{ id: 'FeaturesRoadmap', route: '/features-roadmap', type: 'roadmap' },
	{ id: 'Dashboard', route: '/', type: 'dashboard' },
	{ id: 'AppConnections', route: '/connections', type: 'index' },
	{ id: 'Sources', route: '/sources', type: 'index' },
	{ id: 'SourceDetail', route: '/sources/:id', type: 'detail' },
	{ id: 'SourceLogs', route: '/sources/logs', type: 'logs' },
	{ id: 'Endpoints', route: '/endpoints', type: 'index' },
	{ id: 'EndpointDetail', route: '/endpoints/:id', type: 'detail' },
	{ id: 'EndpointLogs', route: '/endpoints/logs', type: 'logs' },
	{ id: 'Consumers', route: '/consumers', type: 'index' },
	{ id: 'ConsumerDetail', route: '/consumers/:id', type: 'detail' },
	{ id: 'ApiProducts', route: '/products', type: 'index' },
	{
		id: 'ApiProductDetail',
		route: '/products/:id',
		type: 'custom',
		component: 'ApiProductDetail',
	},
	{ id: 'Webhooks', route: '/webhooks', type: 'index' },
	{
		id: 'NotificatiesAbonnementen',
		route: '/notificaties/abonnementen',
		type: 'custom',
		component: 'NotificatiesAbonnementenPage',
	},
	// The Jobs, Mappings, Rules and Synchronizations index pages left the
	// manifest on 7 Dec 2026 (#4431, flow-native-synchronization 3.4); their
	// detail, log, contract and run pages stay.
	{ id: 'JobLogs', route: '/jobs/logs', type: 'logs' },
	{
		id: 'MappingDetail',
		route: '/mappings/:id',
		type: 'custom',
		component: 'MappingDetailPage',
	},
	{
		id: 'RuleDetail',
		route: '/rules/:id',
		type: 'custom',
		component: 'RuleDetailPage',
	},
	{
		id: 'SynchronizationContracts',
		route: '/synchronizations/contracts',
		type: 'index',
	},
	{ id: 'SynchronizationLogs', route: '/synchronizations/logs', type: 'logs' },
	{ id: 'SynchronizationRuns', route: '/synchronization-runs', type: 'index' },
	{
		id: 'SynchronizationDetail',
		route: '/synchronizations/:id',
		type: 'custom',
		component: 'SynchronizationDetailPage',
	},
	{ id: 'CloudEvents', route: '/cloud-events/events', type: 'index' },
	{ id: 'CloudEventDetail', route: '/cloud-events/events/:id', type: 'detail' },
	{ id: 'CloudEventLogs', route: '/cloud-events/logs', type: 'logs' },
	{
		id: 'Approvals',
		route: '/approvals',
		type: 'custom',
		component: 'ApprovalsIndex',
	},
	{ id: 'Flows', route: '/flows', type: 'index' },
	{ id: 'FlowDetail', route: '/flows/:id', type: 'flow' },
	{
		id: 'ApprovalDetail',
		route: '/approvals/:id',
		type: 'custom',
		component: 'ApprovalDetail',
	},
	{ id: 'Reports', route: '/reports', type: 'reports' },
	{ id: 'Traces', route: '/traces', type: 'logs' },
	{
		id: 'TraceDetail',
		route: '/traces/:id',
		type: 'custom',
		component: 'TraceDetailPage',
	},
	// The one report that aggregates, rather than carding an existing log page.
	{
		id: 'OperationalHealth',
		route: '/reports/operational-health',
		type: 'dashboard',
	},
	// Evidence surfaces for the adapters, plus the flow counterpart of Sync
	// runs. Every one of these schemas was written by lib/ and read by nothing
	// in src/, so a failed message was invisible in the product.
	// FlowRuns is an index over OpenRegister's `flowRuns` source: the runs
	// live in its run table, not in an integriq schema.
	{ id: 'FlowRuns', route: '/flow-runs', type: 'index' },
	{ id: 'StufMessages', route: '/messages/stuf', type: 'logs' },
	{ id: 'PeppolTransmissions', route: '/messages/peppol', type: 'logs' },
	{ id: 'IwmoMessages', route: '/messages/iwmo', type: 'logs' },
	{ id: 'SmsMessages', route: '/messages/sms', type: 'logs' },
	{ id: 'FscCalls', route: '/messages/fsc', type: 'logs' },
	{ id: 'ZgwTranslations', route: '/messages/zgw-translations', type: 'logs' },
	{ id: 'RisSyncRecords', route: '/messages/ris', type: 'logs' },
	{ id: 'DsoVerzoeken', route: '/messages/dso', type: 'logs' },
	{ id: 'Store', route: '/store', type: 'index' },
	{ id: 'DirectoryRuns', route: '/directory-runs', type: 'logs' },
	{ id: 'Promotions', route: '/promotions', type: 'logs' },
	// The saved column mappings a delivered file is read through.
	{ id: 'Migrations', route: '/migrations', type: 'index' },
	{
		id: 'DeadLetters',
		route: '/dead-letters',
		type: 'custom',
		component: 'DeadLettersPage',
	},
	{ id: 'ServiceFetches', route: '/service-fetches', type: 'index' },
	{
		id: 'DeveloperPortal',
		route: '/developer-portal',
		type: 'custom',
		component: 'DeveloperPortalPage',
	},
	{ id: 'DigipoortFilings', route: '/messages/digipoort', type: 'logs' },
	{
		id: 'EgressDestinations',
		route: '/egress-destinations',
		type: 'custom',
		component: 'EgressDestinationsPage',
	},
	// The pages of the src/manifest.d fragments (ADR-037), merged as buildManifest() merges them.
	{ id: 'FscServices', route: '/fsc-services', type: 'index' },
	{ id: 'BankfeedConnections', route: '/bank-feeds', type: 'index' },
	{ id: 'CardfeedAccounts', route: '/card-feeds', type: 'index' },
	{ id: 'OpenFormulierenForms', route: '/open-formulieren-forms', type: 'index' },
	{ id: 'LtiPlatforms', route: '/lti-platforms', type: 'index' },
	{ id: 'LtiPlatformDetail', route: '/lti-platforms/:id', type: 'detail' },
	{ id: 'LtiTools', route: '/lti-tools', type: 'index' },
	{ id: 'LtiToolDetail', route: '/lti-tools/:id', type: 'detail' },
	{ id: 'ApiInventory', route: '/inventory', type: 'index' },
	{ id: 'ConnectionMonitor', route: '/connection-monitor/:id', type: 'dashboard' },
	{ id: 'ApiDesignRulesets', route: '/api-design-rules', type: 'index' },
	{ id: 'HeldMessages', route: '/messages/held', type: 'index' },
	{ id: 'IntakeMessages', route: '/messages/intake', type: 'logs' },
	{ id: 'IntakeRoutingRules', route: '/intake/routing-rules', type: 'index' },
	{ id: 'TestCases', route: '/test-cases', type: 'index' },
	{ id: 'TestRuns', route: '/test-runs', type: 'logs' },
	{ id: 'MailMessages', route: '/messages/mail', type: 'logs' },
	{ id: 'MessageSchemas', route: '/message-schemas', type: 'index' },
	{ id: 'ConnectionAlerts', route: '/connection-alerts', type: 'logs' },
	{ id: 'Verdicts', route: '/verdicts', type: 'logs' },
	{ id: 'OutboundMessages', route: '/messages/outbound', type: 'logs' },
	{ id: 'Payments', route: '/payments', type: 'index' },
	{ id: 'SenderIdentities', route: '/outbound/identities', type: 'logs' },
	{
		id: 'RecipientOptOuts',
		route: '/outbound/opt-outs',
		type: 'custom',
		component: 'RecipientOptOutsPage',
	},
	{ id: 'RegistrationTargets', route: '/registration-targets', type: 'index' },
]

/**
 * The hash a browser should be sent to for a page.
 *
 * Detail routes carry a `:id` placeholder. We drive them with a deliberately
 * absent id so the page component mounts against a cold store — that is the
 * shell-mount property this smoke test is about, and it needs no fixture.
 */
function navigableRoute(page: ManifestPage): string {
	return page.route.replace(/:[A-Za-z_][\w]*/g, '__nonexistent__')
}

/**
 * Errors we ignore — these come from Nextcloud's own bootstrap, not
 * integriq. Customer instances often surface deprecation warnings
 * from third-party scripts that don't break the page.
 */
const IGNORED_CONSOLE_PATTERNS: RegExp[] = [
	/Deprecation/i,
	/Slow network is detected/i,
	/favicon/i,
	/the resource at .* was preloaded using link preload but not used/i,
	// /api/settings was removed in the chain-C OR-cutover (replaced by
	// OR's /api/settings/* surface — see appinfo/routes.php comment).
	// The SPA still pings the old endpoint at every page mount and logs
	// the 404; that's a stale fetch path scheduled for cleanup, not a
	// page-mount regression. Filter it from the strict console-error
	// gate until the SPA is updated.
	/Error fetching OpenConnector settings/i,
	/Failed to load resource:.*Not Found/i,
	// The user_status app returns HTTP 500 on this dev instance due to a
	// PostgreSQL collation version mismatch (database was created with
	// collation 2.41, OS provides 2.36). This is a pre-existing platform
	// issue unrelated to integriq — filter it globally.
	/Failed to load user status/i,
	/user_status/i,
	// Generic 500 resource failures that accompany the user_status 500.
	/the server responded with a status of 500/i,
	// Detail pages are navigated to with `__nonexistent__` as the object ID
	// so we can smoke-test that the SPA shell mounts. CnDetailPage will
	// always log an "Error fetching {schema}/__nonexistent__" console error
	// because the object does not exist in OR — that is expected for the
	// smoke route and must not fail the console-gate.
	/Error fetching .+\/__nonexistent__/i,
	// The same expected miss on the shared `flow` page type: CnFlowDetail
	// logs "could not resolve flow by id" when the id names no flow, which
	// `__nonexistent__` never does.
	/cn-flow: could not resolve flow by id __nonexistent__/i,
	// OpenRegister's AnalyticsLinksController answers 501 with
	// `{code: 'APP_NOT_AVAILABLE'}` when the optional NC Analytics app is not
	// installed, which it is not on a plain instance. MappingDetail asks for
	// analytics links per rendered object, so a clean install logs one 501 per
	// call. An optional integration being absent is a designed answer, not a
	// page-mount regression, and the page renders correctly without it.
	/the server responded with a status of 501/i,
]

/**
 * Errors one page answers by design. The browser's "Failed to load resource"
 * line carries no URL, so these are scoped to the page, not made global.
 *
 * DeveloperPortal: /api/portal/products and /api/portal/applications answer
 * 403 "open to members of the developer group only" to a user outside that
 * group (PortalController), and the page shows that message. The suite runs
 * as admin, who is not a member.
 */
const PAGE_IGNORED_CONSOLE_PATTERNS: Record<string, RegExp[]> = {
	DeveloperPortal: [/the server responded with a status of 403/i],
}

function attachConsoleSpy(
	page: Page,
	pageId = '',
): { errors: string[]; warnings: string[] } {
	const errors: string[] = []
	const warnings: string[] = []
	const ignored = [
		...IGNORED_CONSOLE_PATTERNS,
		...(PAGE_IGNORED_CONSOLE_PATTERNS[pageId] ?? []),
	]
	page.on('console', (msg: ConsoleMessage) => {
		const text = msg.text()
		if (ignored.some((rx) => rx.test(text))) {
			return
		}
		if (msg.type() === 'error') {
			errors.push(text)
		} else if (msg.type() === 'warning') {
			warnings.push(text)
		}
	})
	page.on('pageerror', (err) => {
		errors.push(`pageerror: ${err.message}`)
	})
	return { errors, warnings }
}

test.describe('manifest pages — schema-driven render', () => {
	for (const pg of MANIFEST_PAGES) {
		const label = pg.component ? `${pg.id} (${pg.component})` : pg.id
		test(`[${pg.type}] ${label} mounts at ${pg.route}`, async ({ page }) => {
			const { errors } = attachConsoleSpy(page, pg.id)

			const root = await rootUrl(page)
			// The in-app router runs in PATH mode (`createWebHistory()`,
			// src/main.js), so the route is a plain path
			// (`/apps/integriq/sources`) — a hash fragment
			// (`/apps/integriq/#/sources`) would now be ignored by the
			// router and silently land on the dashboard, so each page would be
			// smoke-tested against the dashboard rather than its own component.
			// Use `domcontentloaded` rather than `networkidle` — NC's
			// notification poll keeps the network busy indefinitely, so
			// `networkidle` always times out. The SPA mounts after DOM
			// ready, and the `#app-content` + content-length assertions
			// below verify the mount completed.
			const route = navigableRoute(pg)
			await page.goto(`${root}${route}`, {
				waitUntil: 'domcontentloaded',
				timeout: 30_000,
			})

			// FIRST, and before any content assertion: did the router actually
			// MATCH this route? The catch-all redirects an unmatched path to
			// `/`, so the address bar is an exact test — and its absence is
			// what let all 36 of these tests pass against the dashboard.
			// Everything below is only meaningful once this holds.
			await expectRouteMatched(page, route)

			// The Nextcloud SPA shell mounts inside #app-content.
			await expect(
				page
					.locator('#app-content, [data-cy=app-content], .app-content')
					.first(),
			).toBeVisible({ timeout: 10_000 })

			// CnAppRoot should have mounted and resolved the route to *some*
			// page component (CnIndexPage, CnDetailPage, etc.). Verify by
			// checking that *anything* rendered inside the app-content area
			// beyond the loading spinner.
			const renderedContent = await page
				.locator('#app-content, .app-content')
				.first()
				.innerHTML()
			expect(
				renderedContent.length,
				`${pg.id} (${pg.route}) rendered no content inside app-content`,
			).toBeGreaterThan(100)

			// No fatal console errors during initial mount. Warnings are
			// allowed (e.g. unused props from in-flight library churn).
			expect(
				errors,
				`${pg.id} (${pg.route}) emitted console errors: ${errors.join(' | ')}`,
			).toEqual([])
		})
	}
})

test.describe('manifest schema validation', () => {
	// This suite compiles as CommonJS, so `import.meta` is a syntax error and
	// `require` is how it reaches the filesystem. The directives below say so
	// at each site; the reason is here.
	/**
	 * Every page `type` the manifest schema accepts.
	 *
	 * Read from the vendored schema rather than restated here, because a
	 * restatement is what went stale. Throws rather than falling back to a
	 * default set: a test that cannot find the schema must say so, not quietly
	 * accept every type it is shown.
	 *
	 * @return The page-type enum.
	 */
	function readPageTypes(): string[] {
		// eslint-disable-next-line @typescript-eslint/no-require-imports
		const schemaPath = require('path').resolve(
			__dirname,
			'../../../node_modules/@conduction/nextcloud-vue/src/schemas/app-manifest-v2.schema.json',
		)
		// eslint-disable-next-line @typescript-eslint/no-require-imports
		const schema = JSON.parse(require('fs').readFileSync(schemaPath, 'utf-8'))
		const types = schema?.$defs?.page?.properties?.type?.enum

		if (!Array.isArray(types) || types.length === 0) {
			throw new Error(
				`no page-type enum at $defs.page.properties.type.enum in ${schemaPath}`,
			)
		}

		return types as string[]
	}

	function readManifest(): Record<string, any> {
		// eslint-disable-next-line @typescript-eslint/no-require-imports
		const manifestPath = require('path').resolve(
			__dirname,
			'../../../src/manifest.json',
		)
		// eslint-disable-next-line @typescript-eslint/no-require-imports
		return JSON.parse(require('fs').readFileSync(manifestPath, 'utf-8'))
	}

	test('src/manifest.json validates against v2 schema', async () => {
		// The canonical path and the parse are asserted EXPLICITLY rather than
		// left to `readManifest()` throwing. A throw does fail the test, but it
		// fails it as an error with no statement of intent — and a reader
		// checking whether "the manifest exists and parses" is covered cannot
		// see an assertion that isn't written down.
		// eslint-disable-next-line @typescript-eslint/no-require-imports
		const manifestPath = require('path').resolve(
			__dirname,
			'../../../src/manifest.json',
		)
		expect(
			// eslint-disable-next-line @typescript-eslint/no-require-imports
			require('fs').existsSync(manifestPath),
			`manifest.json must exist at ${manifestPath}`,
		).toBe(true)
		expect(
			// eslint-disable-next-line @typescript-eslint/no-require-imports
			require('fs').statSync(manifestPath).isFile(),
			'manifest.json must be a regular file',
		).toBe(true)
		expect(
			// eslint-disable-next-line @typescript-eslint/no-require-imports
			() => JSON.parse(require('fs').readFileSync(manifestPath, 'utf-8')),
			'manifest.json must parse as valid JSON with no syntax errors',
		).not.toThrow()

		const m = readManifest()

		expect(m.$schema, 'manifest declares a $schema URL').toMatch(
			/app-manifest(-v2)?\.schema\.json$/,
		)
		expect(m.version, 'manifest has a semver version').toMatch(/^\d+\.\d+\.\d+$/)
		expect(Array.isArray(m.menu), 'menu is an array').toBe(true)
		expect(Array.isArray(m.pages), 'pages is an array').toBe(true)

		// Count NAVIGABLE entries, not top-level array slots.
		//
		// This assertion used to read `m.menu.length >= 13` against a flat
		// menu. The manifest has since grouped its entries — today the array
		// holds 7 slots, two of which (`ConnectionsGroup`, `AutomationGroup`)
		// carry 6 and 10 `children` — so the flat count collapsed to 7 and the
		// check failed while the menu had in fact GROWN, from ~13 destinations
		// to 21. The number being defended is "how many places can a user
		// navigate to", and that is what this now counts.
		const countNavEntries = (entries: Array<Record<string, unknown>>): number =>
			entries.reduce((total, entry) => {
				const children = entry.children
				return (
					total
					+ 1
					+ (Array.isArray(children)
						? countNavEntries(children as Array<Record<string, unknown>>)
						: 0)
				)
			}, 0)

		expect(
			countNavEntries(m.menu),
			'menu exposes at least 13 navigable entries (groups + children)',
		).toBeGreaterThanOrEqual(13)
	})

	/**
	 * THE ANTI-STALENESS GUARD.
	 *
	 * `MANIFEST_PAGES` is the list this file actually navigates. If it drifts
	 * from the manifest, pages stop being tested WITHOUT anything going red —
	 * which is exactly what happened: ten pages were never driven, and one
	 * entry (`/import`) pointed at a route the manifest had dropped.
	 *
	 * Comparing id + route + type + component in both directions is what makes
	 * "every page is smoke-tested" a checked claim rather than a comment.
	 */
	// @e2e openconnector-app-manifest::primary-nav-entries-have-route-not-href
	test('every navigating menu entry has a route that names a real page', async () => {
		// The scenario names a flat id list from the pre-ADR-097 menu, half of
		// which no longer exists. The INVARIANT it is really asserting survives
		// the regrouping: anything that navigates carries `route`, not `href`,
		// and that route resolves to a page this manifest declares.
		const m = readManifest()
		const pageIds = new Set(
			(m.pages as Array<Record<string, unknown>>).map((p) => String(p.id)),
		)

		const offenders: string[] = []
		const walk = (items: Array<Record<string, any>> | undefined) => {
			for (const item of items ?? []) {
				if (Array.isArray(item.children)) walk(item.children)
				if (item.route === undefined) continue
				if (item.href !== undefined) {
					offenders.push(`${item.id} carries both route and href`)
				}
				if (!pageIds.has(String(item.route))) {
					offenders.push(
						`${item.id} routes to ${item.route}, which is not a page id`,
					)
				}
			}
		}
		walk(m.menu as Array<Record<string, any>>)

		// POSITIVE CONTROL: an empty menu would satisfy the loop vacuously.
		expect(
			(m.menu as unknown[]).length,
			'the manifest must declare a menu for this guard to mean anything',
		).toBeGreaterThan(3)
		expect(offenders, 'menu entries whose route does not name a page').toEqual(
			[],
		)
	})

	/**
	 * The pages the app renders: `src/manifest.json`'s, then each
	 * `src/manifest.d` fragment's in file-name order, a page whose id is
	 * already known replacing the earlier one, as buildManifest() merges them.
	 * Reading `src/manifest.json` alone left every fragment page unvisited.
	 *
	 * @return The merged pages.
	 */
	function readMergedPages(): Array<Record<string, any>> {
		// eslint-disable-next-line @typescript-eslint/no-require-imports
		const fs = require('fs')
		// eslint-disable-next-line @typescript-eslint/no-require-imports
		const path = require('path')
		const pages = [...(readManifest().pages as Array<Record<string, any>>)]
		const dir = path.resolve(__dirname, '../../../src/manifest.d')
		const files = (fs.readdirSync(dir) as string[])
			.filter((f) => f.endsWith('.json'))
			.sort()
		for (const file of files) {
			const fragment = JSON.parse(
				fs.readFileSync(path.join(dir, file), 'utf-8'),
			)
			for (const page of (fragment.pages ?? []) as Array<
				Record<string, any>
			>) {
				const at = pages.findIndex((p) => p.id === page.id)
				if (at === -1) {
					pages.push(page)
				} else {
					pages[at] = page
				}
			}
		}
		return pages
	}

	test('manifest page table is complete and current', async () => {
		const fromManifest = readMergedPages().map((p) => ({
			id: String(p.id),
			route: String(p.route),
			type: String(p.type),
			component: p.type === 'custom' ? String(p.component) : undefined,
		}))

		// POSITIVE CONTROL: a comparison against an empty manifest would pass
		// vacuously if the table were also empty.
		expect(
			fromManifest.length,
			'the manifest must declare pages for this guard to mean anything',
		).toBeGreaterThan(20)

		const key = (p: ManifestPage) =>
			`${p.id}|${p.route}|${p.type}|${p.component ?? ''}`
		const manifestKeys = fromManifest.map(key).sort()
		const tableKeys = MANIFEST_PAGES.map(key).sort()

		const missingFromTable = manifestKeys.filter((k) => !tableKeys.includes(k))
		const staleInTable = tableKeys.filter((k) => !manifestKeys.includes(k))

		expect(
			missingFromTable,
			'manifest pages that NO test in this file navigates to — add them to MANIFEST_PAGES',
		).toEqual([])
		expect(
			staleInTable,
			'MANIFEST_PAGES entries the manifest no longer declares — these navigate to a dead route and pass anyway',
		).toEqual([])
	})

	test('every page uses a standard type or has a _note justifying custom', async () => {
		const m = readManifest()

		// 🔴 THE SCHEMA IS THE LIST, NOT A COPY OF IT. This was twelve
		// hand-written strings, and it fell behind: `reports` is a page type the
		// manifest schema has accepted for a while, the manifest started using
		// it, and this test called it unknown. A copy of an enum drifts from the
		// enum; reading the enum cannot.
		const STANDARD = new Set<string>(readPageTypes())
		for (const p of m.pages) {
			if (p.type === 'custom') {
				expect(
					p._note,
					`page ${p.id} has type:custom — must include _note justifying it (chain D2 spec REQ "All manifest pages MUST use a standard page type")`,
				).toBeTruthy()
			} else {
				expect(
					STANDARD.has(p.type),
					`page ${p.id} has unknown type ${p.type}`,
				).toBe(true)
			}
		}
	})

	test('every index/detail/logs page names a source: register+schema, or entitySource', async () => {
		const m = readManifest()
		for (const p of m.pages) {
			if (!['index', 'detail', 'logs'].includes(p.type)) continue

			// An index may bind to an OBJECT source (register+schema) or to a
			// NAMED source (config.entitySource), which is how a collection that
			// is not an OpenRegister object — a flow — becomes an ordinary index
			// instead of a bespoke page.
			//
			// Deliberately still an assertion rather than a skip: a page with
			// NEITHER is the real defect this test exists to catch, and it fails
			// silently at runtime as an empty list rather than an error. Only the
			// entitySource branch is new; the register branch is unchanged.
			if (p.config?.entitySource) {
				expect(
					typeof p.config.entitySource,
					`${p.id} (type:${p.type}) has a non-string config.entitySource`,
				).toBe('string')
				continue
			}

			expect(
				p.config?.register,
				`${p.id} (type:${p.type}) names neither config.register nor config.entitySource`,
			).toBe('integriq')
			expect(
				p.config?.schema,
				`${p.id} (type:${p.type}) is missing config.schema`,
			).toBeTruthy()
		}
	})
})
