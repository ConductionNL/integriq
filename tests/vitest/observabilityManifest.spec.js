/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The observability block OpenRegister's AppHost engine reads for
 * /api/metrics and /api/health (prometheus-metrics REQ-PROM-003 and
 * REQ-PROM-010). Without `upFollowsHealth` the engine reports `integriq_up`
 * as 1 whatever the health checks say, so a lost database would still read
 * as up.
 *
 * @spec openspec/specs/prometheus-metrics/spec.md#requirement-application-up-gauge-req-prom-003
 */

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = join(__dirname, '..', '..')
const health = JSON.parse(readFileSync(join(root, 'src/manifest.json'), 'utf8'))
	.observability.health

describe('observability health block', () => {
	it('makes integriq_up follow the health status', () => {
		expect(health.upFollowsHealth).toBe(true)
	})

	it('answers by the ADR-006 policy, so a failed database check is a 503', () => {
		expect(health.statusCodePolicy).toBe('adr006')
	})

	it('checks the database as critical and OpenRegister as degraded', () => {
		expect(
			health.checks.map((check) => [check.id, check.type, check.severity]),
		).toEqual([
			['database', 'database', 'critical'],
			['openregister', 'orAvailable', 'degraded'],
		])
	})
})
