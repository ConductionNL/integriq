<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  SyncDeadLetterDetailModal — dead-lettered sync-item inspection + per-item
  Replay / Discard actions.

  Lives in its own file under src/modals/ per the modal-isolation hydra gate.
  It is page-local (driven by the parent SyncDeadLetterPage open and entry
  props rather than the shared modalBus) because the detail is only ever
  opened from the dead-letter list and carries the resolved payload of that row.

  Shows: the raw source payload (pretty-printed), the full attempt timeline
  (REQ-DLR-008), and the replay/discard audit stamps when present. The
  Replay / Discard buttons are guarded by an inline confirmation step before
  any request is sent.

  @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-ui-in-the-synchronizations-section-req-dlr-012
-->
<template>
	<CnDialog
		v-if="open"
		:name="t('integriq', 'Sync dead letter')"
		size="normal"
		data-testid="sync-dead-letter-detail-modal"
		@closing="$emit('close')">
		<div class="deadLetterDetail">
			<div v-if="entry" class="deadLetterDetail__body">
				<div class="deadLetterDetail__meta">
					<span class="deadLetterDetail__badge" :class="badgeClass">{{
						entry.status
					}}</span>
					<span class="deadLetterDetail__retry">
						{{
							t('integriq', 'Attempts: {count}', {
								count: attempts.length,
							})
						}}
					</span>
				</div>

				<div
					v-if="entry.replayedBy || entry.discardedBy"
					class="deadLetterDetail__audit">
					<p v-if="entry.replayedBy">
						{{
							t('integriq', 'Replayed by {who} at {when}', {
								who: entry.replayedBy,
								when: entry.replayedAt,
							})
						}}
					</p>
					<p v-if="entry.discardedBy">
						{{
							t('integriq', 'Discarded by {who} at {when}', {
								who: entry.discardedBy,
								when: entry.discardedAt,
							})
						}}
					</p>
				</div>

				<p v-if="entry.synchronization" class="deadLetterDetail__origin" data-testid="dead-letter-synchronization">
					{{ t('integriq', 'Synchronization') }}:
					<a :href="synchronizationUrl">{{ entry.synchronizationName || entry.synchronization }}</a>
				</p>

				<h3>{{ t('integriq', 'Error') }}</h3>
				<p class="deadLetterDetail__error">{{ errorMessage }}</p>
				<details v-if="entry.error && errorMessage !== entry.error">
					<summary>{{ t('integriq', 'Details') }}</summary>
					<p class="deadLetterDetail__error">{{ entry.error }}</p>
				</details>

				<h3>{{ t('integriq', 'Attempt timeline') }}</h3>
				<ol
					v-if="attempts.length"
					class="deadLetterDetail__timeline"
					data-testid="attempt-timeline">
					<li v-for="(attempt, idx) in attempts" :key="idx">
						<span class="deadLetterDetail__time">{{ formatTime(attempt.at) }}</span>
						<span
							v-if="attempt.error"
							class="deadLetterDetail__attemptError"
							>{{ attempt.error }}</span
						>
						<span v-else class="deadLetterDetail__attemptOk">{{
							t('integriq', 'OK')
						}}</span>
					</li>
				</ol>
				<p v-else class="deadLetterDetail__empty">
					{{ t('integriq', 'No attempts recorded yet') }}
				</p>

				<h3>{{ t('integriq', 'Payload') }}</h3>
				<pre
					class="deadLetterDetail__payload"
					data-testid="payload-viewer"
					>{{ prettyPayload }}</pre>
			</div>
		</div>
		<template #actions>
			<template v-if="confirming">
				<span class="deadLetterDetail__confirm">
					{{
						confirming === 'replay'
							? t('integriq', 'Replay this item now?')
							: t(
									'integriq',
									'Discard this item? It will not be deleted.',
								)
					}}
				</span>
				<NcButton variant="primary" :disabled="busy" @click="commit">
					{{ t('integriq', 'Confirm') }}
				</NcButton>
				<NcButton :disabled="busy" @click="confirming = null">
					{{ t('integriq', 'Cancel') }}
				</NcButton>
			</template>
			<template v-else>
				<NcButton
					variant="primary"
					:disabled="!canAct || busy"
					@click="confirming = 'replay'">
					{{ t('integriq', 'Replay') }}
				</NcButton>
				<NcButton
					:disabled="!canAct || busy"
					@click="confirming = 'discard'">
					{{ t('integriq', 'Discard') }}
				</NcButton>
			</template>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'
import deadLetterDetail from '../../mixins/deadLetterDetail.js'

export default {
	name: 'SyncDeadLetterDetailModal',

	components: { CnDialog, NcButton },

	mixins: [deadLetterDetail],

	props: {
		open: {
			type: Boolean,
			default: false,
		},

		entry: {
			type: Object,
			default: null,
		},
	},

	emits: ['close', 'changed'],

	computed: {
		/**
		 * The dead-letter row the shared detail behaviour reads.
		 *
		 * @return {object|null}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-inspection-req-dlr-008
		 */
		record() {
			return this.entry
		},

		/**
		 * Whether replay/discard verbs are permitted on this entry.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
		 */
		canAct() {
			return this.entry?.status === 'failed'
		},

		/**
		 * Status-badge CSS modifier class.
		 *
		 * @return {string}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-ui-in-the-synchronizations-section-req-dlr-012
		 */
		badgeClass() {
			return `deadLetterDetail__badge--${this.entry?.status || 'unknown'}`
		},

		/**
		 * The error without the PHP exception class and file prefix.
		 *
		 * @return {string}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-inspection-req-dlr-008
		 */
		errorMessage() {
			return String(this.entry?.error || '').replace(/^(?:[\\\w]+\\)+\w+:\s*/, '').replace(/\s+in\s+\S+\.php:\d+.*$/s, '')
		},

		/**
		 * Link to the synchronization the entry came from.
		 *
		 * @return {string}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-inspection-req-dlr-008
		 */
		synchronizationUrl() {
			return generateUrl(`/apps/integriq/synchronizations/${this.entry?.synchronization}`)
		},
	},

	methods: {
		t,
		/**
		 * A timestamp in the reader's locale.
		 *
		 * @param {string|null} value An ISO 8601 timestamp.
		 * @return {string}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-inspection-req-dlr-008
		 */
		formatTime(value) {
			const date = new Date(value)
			if (!value) {
				return '—'
			}
			return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString()
		},

		/**
		 * The app-relative URL of a verb on one sync dead letter.
		 *
		 * @param {string|number} id the entry uuid or id
		 * @param {string} verb 'replay' or 'discard'
		 * @return {string} the URL
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
		 */
		verbPath(id, verb) {
			return `/apps/integriq/api/sync-dead-letter/${id}/${verb}`
		},

		/**
		 * The toast after a verb went through.
		 *
		 * @param {string} verb 'replay' or 'discard'
		 * @return {string} the translated text
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
		 */
		doneText(verb) {
			return verb === 'replay'
				? t('integriq', 'Item replayed')
				: t('integriq', 'Item discarded')
		},
	},
}
</script>

<style scoped>
.deadLetterDetail {
	min-width: 480px;
}

.deadLetterDetail__meta {
	display: flex;
	gap: 12px;
	align-items: center;
	margin-bottom: 12px;
}

.deadLetterDetail__badge {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
	font-weight: 600;
}

.deadLetterDetail__badge--failed {
	background: var(--color-warning, #e9a13b);
	color: var(--color-primary-text);
}

.deadLetterDetail__badge--replayed {
	background: var(--color-success, #46ba61);
	color: var(--color-primary-text);
}

.deadLetterDetail__badge--discarded {
	background: var(--color-text-maxcontrast);
	color: var(--color-main-background);
}

.deadLetterDetail__error {
	color: var(--color-error);
	margin: 0 0 12px;
}

.deadLetterDetail__timeline {
	margin: 0 0 16px;
	padding-inline-start: 18px;
}

.deadLetterDetail__timeline li {
	display: flex;
	gap: 12px;
	padding: 2px 0;
}

.deadLetterDetail__attemptError {
	color: var(--color-error);
}

.deadLetterDetail__payload {
	max-height: 240px;
	overflow: auto;
	background: var(--color-background-dark);
	padding: 12px;
	border-radius: var(--border-radius);
	font-family: monospace;
	white-space: pre;
}

.deadLetterDetail__confirm {
	margin-inline-end: auto;
}
</style>
