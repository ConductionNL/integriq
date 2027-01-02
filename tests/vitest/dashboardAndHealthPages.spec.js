/*!
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/logs-and-statistics/spec.md
 *
 * The start page and the operational health page are declared in
 * src/manifest.json. These tests assert what the two scenarios promise
 * about that declaration: the date range drives the counts and the volume
 * charts, and the health page puts failed runs and undelivered events
 * next to the other statuses.
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const page = (id) => manifest.pages.find((candidate) => candidate.id === id)
const widgetsOf = (id) => page(id).config.widgets

describe('the dashboard follows the chosen date range', () => {
	/**
	 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-an-administrator-looks-at-last-week
	 */
	it('is the start page and offers a date range that is remembered', () => {
		const dashboard = page('Dashboard')

		expect(dashboard.type).toBe('dashboard')
		expect(dashboard.route).toBe('/')
		expect(dashboard.config.dateRange.enabled).toBe(true)
		expect(dashboard.config.dateRange.persistKey).toBeTruthy()
	})

	/**
	 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-an-administrator-looks-at-last-week
	 */
	it('buckets every volume chart between the from and to of the chosen range', () => {
		const charts = widgetsOf('Dashboard').filter(
			(widget) => widget.type === 'chart',
		)

		expect(charts.length).toBeGreaterThan(0)
		for (const chart of charts) {
			expect(chart.dataSource.bucket.fromVar, chart.id).toBe('from')
			expect(chart.dataSource.bucket.toVar, chart.id).toBe('to')
		}
	})

	/**
	 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-an-administrator-looks-at-last-week
	 */
	it('leads with the counts of runs, dead letters, deliveries and open circuit breakers', () => {
		const counts = widgetsOf('Dashboard')
			.filter((widget) => widget.type === 'stats-block')
			.map((widget) => widget.dataSource.schema)

		expect(counts).toEqual(
			expect.arrayContaining([
				'synchronization_run',
				'sync_item_dead_letter',
				'event_message',
				'source',
			]),
		)
	})

	/**
	 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-an-administrator-looks-at-last-week
	 */
	it('counts the backlog in the lead counts, whatever the range', () => {
		const leads = widgetsOf('Dashboard').filter((widget) =>
			[
				'kpi-failed-runs',
				'kpi-dead-letters',
				'kpi-undelivered-events',
				'kpi-open-breakers',
			].includes(widget.id),
		)

		expect(leads).toHaveLength(4)
		for (const lead of leads) {
			expect(lead.dataSource.bucket, lead.id).toBeUndefined()
			expect(lead.dataSource.aggregate, lead.id).toBe('count')
			expect(Object.keys(lead.dataSource.filter ?? {}), lead.id).toHaveLength(
				1,
			)
		}
	})
})

describe('the operational health page shows how all integrations are doing', () => {
	const schemasOf = () =>
		widgetsOf('OperationalHealth').map((widget) => widget.dataSource.schema)

	/**
	 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-an-administrator-checks-how-things-are-going
	 */
	it('brings runs, traces, deliveries and dead letters into one page', () => {
		expect(page('OperationalHealth').type).toBe('dashboard')
		expect(schemasOf()).toEqual(
			expect.arrayContaining([
				'synchronization_run',
				'execution_trace',
				'event_message',
				'sync_item_dead_letter',
			]),
		)
	})

	/**
	 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-an-administrator-checks-how-things-are-going
	 */
	it('groups runs and deliveries by status, so failed runs and pending deliveries sit next to the others', () => {
		const byId = Object.fromEntries(
			widgetsOf('OperationalHealth').map((widget) => [widget.id, widget]),
		)

		expect(byId['run-outcomes'].dataSource.schema).toBe('synchronization_run')
		expect(byId['run-outcomes'].dataSource.aggregate.groupBy).toBe('status')
		expect(byId['delivery-outcomes'].dataSource.schema).toBe('event_message')
		expect(byId['delivery-outcomes'].dataSource.aggregate.groupBy).toBe('status')
	})

	/**
	 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-an-administrator-checks-how-things-are-going
	 */
	it('charts the failed runs over the chosen period', () => {
		const failedRuns = widgetsOf('OperationalHealth').find(
			(widget) => widget.id === 'failed-runs-daily',
		)

		expect(failedRuns.dataSource.schema).toBe('synchronization_run')
		expect(failedRuns.dataSource.filter).toEqual({ status: 'failed' })
		expect(page('OperationalHealth').config.dateRange.enabled).toBe(true)
	})

	/**
	 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-an-administrator-checks-how-things-are-going
	 */
	it('has a card on the reports page that opens it', () => {
		const cards = JSON.stringify(manifest).match(
			/"id":\s*"OperationalHealth"[^}]*?"route":\s*"OperationalHealth"/,
		)

		expect(cards).not.toBeNull()
	})
})
