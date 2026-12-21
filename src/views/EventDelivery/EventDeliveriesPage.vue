<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  EventDeliveriesPage — the dead-letter operations view in the Cloud events
  section (manifest `type: custom`, `component: EventDeliveriesPage`).

  Why a custom page rather than a plain CnIndexPage: the dead-letter surface
  is a *filtered* operational view over event_message (default failed +
  abandoned) backed by a dedicated admin-only endpoint
  (`GET /api/events/dead-letter`), with bulk selection and per-row Replay /
  Discard verbs that hit the bespoke `/api/events/dead-letter/*` routes — not
  the generic OR object CRUD a CnIndexPage drives. It owns:

    - status / subscription filters,
    - loading + empty states,
    - a per-message detail modal (EventDeliveryDetailModal, its own file
      under src/modals/ per the modal-isolation gate),
    - bulk Replay / Discard with a confirmation step and per-item feedback.

  @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-4
-->
<template>
	<div class="eventDeliveries">
		<div class="eventDeliveries__header">
			<h2>{{ t('integriq', 'Event deliveries') }}</h2>
			<div class="eventDeliveries__filters">
				<NcSelect
					v-model="statusFilter"
					:inputLabel="t('integriq', 'Status')"
					:options="statusOptions"
					@update:modelValue="reload" />
				<NcTextField
					v-model="subscriptionFilter"
					:label="t('integriq', 'Subscription')"
					@update:modelValue="reloadDebounced" />
				<NcCheckboxRadioSwitch
					:modelValue="nextcloudOnly"
					type="switch"
					data-testid="nextcloud-event-filter"
					@update:modelValue="(value) => (nextcloudOnly = value)">
					{{ t('integriq', 'Nextcloud event') }}
				</NcCheckboxRadioSwitch>
			</div>
		</div>

		<DeadLetterBulkBar
			v-if="selected.length"
			block="eventDeliveries"
			:count="selected.length"
			:confirming="bulkConfirm"
			:busy="busy"
			:replayPrompt="
				n(
					'integriq',
					'Replay %n message now?',
					'Replay %n messages now?',
					selected.length,
				)
			"
			:discardPrompt="
				n(
					'integriq',
					'Discard %n message?',
					'Discard %n messages?',
					selected.length,
				)
			"
			@confirm="(verb) => (bulkConfirm = verb)"
			@commit="commitBulk" />

		<NcLoadingIcon v-if="loading" :size="32" class="eventDeliveries__loading" />

		<p
			v-else-if="!filteredRows.length"
			class="eventDeliveries__empty"
			data-testid="empty-state">
			{{ t('integriq', 'No dead-lettered event deliveries') }}
		</p>

		<table v-else class="eventDeliveries__table" data-testid="deliveries-table">
			<thead>
				<tr>
					<th />
					<th scope="col">{{ t('integriq', 'Event') }}</th>
					<th scope="col">{{ t('integriq', 'Subscription') }}</th>
					<th scope="col">{{ t('integriq', 'Action') }}</th>
					<th scope="col">{{ t('integriq', 'Status') }}</th>
					<th scope="col">{{ t('integriq', 'Retries') }}</th>
					<th scope="col">{{ t('integriq', 'Last attempt') }}</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in filteredRows" :key="row.uuid || row.id">
					<td>
						<NcCheckboxRadioSwitch
							:modelValue="isSelected(row)"
							:aria-label="
								t('integriq', 'Select delivery {id}', {
									id: row.uuid || row.id,
								})
							"
							@update:modelValue="toggleSelect(row)" />
					</td>
					<td>{{ rowEventType(row) }}</td>
					<td>{{ row.subscription }}</td>
					<td>
						<span
							class="eventDeliveries__actionBadge"
							data-testid="action-kind-badge">
							{{ row.actionKind || 'webhook' }}
						</span>
					</td>
					<td>
						<span
							class="eventDeliveries__badge"
							:class="`eventDeliveries__badge--${row.status}`">
							{{ row.status }}
						</span>
					</td>
					<td>{{ row.retryCount || 0 }}</td>
					<td>{{ row.lastAttempt }}</td>
					<td>
						<NcButton variant="tertiary" @click="openDetail(row)">
							{{ t('integriq', 'Inspect') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>

		<EventDeliveryDetailModal
			:open="detail.open"
			:message="detail.message"
			@close="closeDetail"
			@changed="reload" />
	</div>
</template>

<script>
import { translatePlural as n, translate as t } from '@nextcloud/l10n'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcSelect,
	NcTextField,
} from '@nextcloud/vue'
import DeadLetterBulkBar from '../../components/DeadLetterBulkBar.vue'
import EventDeliveryDetailModal from '../../modals/EventDelivery/EventDeliveryDetailModal.vue'
import bulkSelection from '../../mixins/bulkSelection.js'
import deadLetterList from '../../mixins/deadLetterList.js'

export default {
	name: 'EventDeliveriesPage',

	components: {
		DeadLetterBulkBar,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcSelect,
		NcTextField,
		EventDeliveryDetailModal,
	},

	mixins: [bulkSelection, deadLetterList],

	data() {
		return {
			statusFilter: 'failed,abandoned',
			subscriptionFilter: '',
			statusOptions: ['failed,abandoned', 'failed', 'abandoned', 'discarded'],
			// Nextcloud-event provenance filter (dead-letter-replay REQ-DLR-007):
			// client-side toggle over the already-fetched page — the backend
			// enriches every row with `nextcloudEvent` (derived from
			// `event.source` starting with `/nextcloud/`, NOT `event.type`,
			// because the pre-existing OR-object producer shares the
			// `com.nextcloud.` type prefix with these new producers).
			nextcloudOnly: false,
			detail: { open: false, message: null },
		}
	},

	computed: {
		/**
		 * The visible rows after applying the Nextcloud-event provenance
		 * filter on top of the server-side status/subscription filters.
		 *
		 * @return {object[]}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-dead-letter-listing-and-detail-must-surface-action-kind-and-nextcloud-event-provenance-req-dlr-013
		 */
		filteredRows() {
			if (!this.nextcloudOnly) return this.rows
			return this.rows.filter((row) => row.nextcloudEvent === true)
		},
	},

	methods: {
		n,
		t,

		/**
		 * @return {string} The list endpoint.
		 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-4
		 */
		listPath() {
			return '/apps/integriq/api/events/dead-letter'
		},

		/**
		 * @return {string} The detail modal prop that carries the row.
		 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-4
		 */
		detailKey() {
			return 'message'
		},

		/**
		 * The query of the current filters.
		 *
		 * @return {object} The list parameters.
		 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-4
		 */
		listParams() {
			const params = { status: this.statusFilter }
			if (this.subscriptionFilter) {
				params.subscriptionId = this.subscriptionFilter
			}
			return params
		},

		/**
		 * The toast when listing fails.
		 *
		 * @return {string} The translated text.
		 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-4
		 */
		listFailedText() {
			return t('integriq', 'Failed to load event deliveries')
		},

		/**
		 * The path of the bulk endpoint for a verb.
		 *
		 * @param {string} verb The bulk verb, `replay` or `discard`.
		 * @return {string} The path.
		 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-4
		 */
		bulkUrl(verb) {
			return `/apps/integriq/api/events/dead-letter/${verb}`
		},

		/**
		 * The toast after a bulk run without failures.
		 *
		 * @param {number} ok How many ids were processed.
		 * @return {string} The toast text.
		 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-4
		 */
		bulkSuccessText(ok) {
			return n('integriq', '%n message processed', '%n messages processed', ok)
		},

		/**
		 * Resolve a row's CloudEvent type for the list column.
		 *
		 * @param {object} row Dead-letter message row.
		 * @return {string}
		 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-4
		 */
		rowEventType(row) {
			return row?.payload?.type || row?.payload?.data?.type || '—'
		},
	},
}
</script>

<style scoped>
.eventDeliveries {
	padding: 20px;
}

.eventDeliveries__header {
	display: flex;
	justify-content: space-between;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
	margin-bottom: 16px;
}

.eventDeliveries__filters {
	display: flex;
	gap: 12px;
	align-items: flex-end;
}

.eventDeliveries__bulk {
	display: flex;
	gap: 8px;
	align-items: center;
	padding: 8px 12px;
	margin-bottom: 12px;
	background: var(--color-background-hover);
	border-radius: var(--border-radius);
}

.eventDeliveries__table {
	width: 100%;
	border-collapse: collapse;
}

.eventDeliveries__table th,
.eventDeliveries__table td {
	text-align: start;
	padding: 6px 10px;
	border-bottom: 1px solid var(--color-border);
}

.eventDeliveries__badge {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
}

.eventDeliveries__actionBadge {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-darker, var(--color-background-dark));
	color: var(--color-text-maxcontrast);
	text-transform: capitalize;
}

.eventDeliveries__badge--failed {
	background: var(--color-warning, #e9a13b);
	color: var(--color-primary-text);
}

.eventDeliveries__badge--abandoned {
	background: var(--color-error, #e9322d);
	color: var(--color-primary-text);
}

.eventDeliveries__badge--discarded {
	background: var(--color-text-maxcontrast);
	color: var(--color-main-background);
}

.eventDeliveries__loading,
.eventDeliveries__empty {
	margin: 32px auto;
	text-align: center;
	color: var(--color-text-maxcontrast);
}
</style>
