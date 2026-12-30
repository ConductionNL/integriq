<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  SyncDeadLetterPage — the sync-item dead-letter operations view in the
  Synchronizations section (manifest `type: custom`, `component:
  SyncDeadLetterPage`).

  Mirrors EventDeliveriesPage exactly, adapted for `sync_item_dead_letter`:
  a *filtered* operational view (default failed) backed by the admin-only
  `GET /api/sync-dead-letter` endpoint, with bulk selection and per-row
  Replay / Discard verbs hitting the `/api/sync-dead-letter/*` routes. It
  owns:

    - status / synchronization / time filters,
    - loading + empty states,
    - a per-entry detail modal (SyncDeadLetterDetailModal, its own file under
      src/modals/ per the modal-isolation gate),
    - bulk Replay / Discard with a confirmation step and per-item feedback.

  @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-ui-in-the-synchronizations-section-req-dlr-012
-->
<template>
	<div class="syncDeadLetters">
		<div class="syncDeadLetters__header">
			<h2>{{ t('integriq', 'Sync dead letters') }}</h2>
			<div class="syncDeadLetters__filters">
				<NcSelect
					v-model="statusFilter"
					:inputLabel="t('integriq', 'Status')"
					:options="statusOptions"
					@update:modelValue="reload" />
				<NcTextField
					v-model="synchronizationFilter"
					:label="t('integriq', 'Synchronization')"
					@update:modelValue="reloadDebounced" />
			</div>
		</div>

		<DeadLetterBulkBar
			v-if="selected.length"
			block="syncDeadLetters"
			:count="selected.length"
			:confirming="bulkConfirm"
			:busy="busy"
			:replayPrompt="
				n(
					'integriq',
					'Replay %n item now?',
					'Replay %n items now?',
					selected.length,
				)
			"
			:discardPrompt="
				n(
					'integriq',
					'Discard %n item?',
					'Discard %n items?',
					selected.length,
				)
			"
			@confirm="(verb) => (bulkConfirm = verb)"
			@commit="commitBulk" />

		<NcLoadingIcon v-if="loading" :size="32" class="syncDeadLetters__loading" />

		<p
			v-else-if="!rows.length"
			class="syncDeadLetters__empty"
			data-testid="empty-state">
			{{ t('integriq', 'No dead-lettered sync items') }}
		</p>

		<table
			v-else
			class="syncDeadLetters__table"
			data-testid="dead-letters-table">
			<thead>
				<tr>
					<th />
					<th scope="col">{{ t('integriq', 'Synchronization') }}</th>
					<th scope="col">{{ t('integriq', 'Origin ID') }}</th>
					<th scope="col">{{ t('integriq', 'Status') }}</th>
					<th scope="col">{{ t('integriq', 'Retries') }}</th>
					<th scope="col">{{ t('integriq', 'Created') }}</th>
					<th scope="col">{{ t('integriq', 'Error') }}</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in rows" :key="row.uuid || row.id">
					<td>
						<NcCheckboxRadioSwitch
							:modelValue="isSelected(row)"
							:aria-label="
								t('integriq', 'Select dead letter {id}', {
									id: row.uuid || row.id,
								})
							"
							@update:modelValue="toggleSelect(row)" />
					</td>
					<td>{{ row.synchronizationName || row.synchronization }}</td>
					<td>{{ row.originId || '—' }}</td>
					<td>
						<span
							class="syncDeadLetters__badge"
							:class="`syncDeadLetters__badge--${row.status}`">
							{{ row.status }}
						</span>
					</td>
					<td>{{ row.retryCount || 0 }}</td>
					<td>{{ formatTime(row.created) }}</td>
					<td class="syncDeadLetters__errorCell">
						{{ row.errorPreview || row.error }}
					</td>
					<td>
						<NcButton variant="tertiary" @click="openDetail(row)">
							{{ t('integriq', 'Inspect') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>

		<div v-if="!loading && rows.length" class="syncDeadLetters__paging" data-testid="dead-letters-paging">
			<span>
				{{
					t('integriq', '{from} to {to} of {total}', {
						from: offset + 1,
						to: offset + rows.length,
						total,
					})
				}}
			</span>
			<NcButton :disabled="!hasPrevious" @click="goToPage(-1)">
				{{ t('integriq', 'Previous') }}
			</NcButton>
			<NcButton :disabled="!hasNext" @click="goToPage(1)">
				{{ t('integriq', 'Next') }}
			</NcButton>
		</div>

		<SyncDeadLetterDetailModal
			:open="detail.open"
			:entry="detail.entry"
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
import SyncDeadLetterDetailModal from '../../modals/Synchronization/SyncDeadLetterDetailModal.vue'
import bulkSelection from '../../mixins/bulkSelection.js'
import deadLetterList from '../../mixins/deadLetterList.js'

export default {
	name: 'SyncDeadLetterPage',

	components: {
		DeadLetterBulkBar,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcSelect,
		NcTextField,
		SyncDeadLetterDetailModal,
	},

	mixins: [bulkSelection, deadLetterList],

	data() {
		return {
			statusFilter: 'failed',
			synchronizationFilter: '',
			statusOptions: ['failed', 'replayed', 'discarded'],
			detail: { open: false, entry: null },
		}
	},

	methods: {
		n,
		t,

		/**
		 * A timestamp in the reader's locale.
		 *
		 * @param {string|null} value An ISO 8601 timestamp.
		 * @return {string} The localized time, or a dash when there is none.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-ui-in-the-synchronizations-section-req-dlr-012
		 */
		formatTime(value) {
			const date = new Date(value)
			if (!value) {
				return '—'
			}
			return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString()
		},

		/**
		 * @return {string} The list endpoint.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		listPath() {
			return '/apps/integriq/api/sync-dead-letter'
		},

		/**
		 * @return {string} The detail modal prop that carries the row.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		detailKey() {
			return 'entry'
		},

		/**
		 * The query of the current filters.
		 *
		 * @return {object} The list parameters.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		listParams() {
			const params = { status: this.statusFilter }
			if (this.synchronizationFilter) {
				params.synchronizationId = this.synchronizationFilter
			}
			return params
		},

		/**
		 * The toast when listing fails.
		 *
		 * @return {string} The translated text.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		listFailedText() {
			return t('integriq', 'Failed to load sync dead letters')
		},

		/**
		 * The path of the bulk endpoint for a verb.
		 *
		 * @param {string} verb The bulk verb, `replay` or `discard`.
		 * @return {string} The path.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-bulk-replay-and-discard-for-sync-item-dead-letters-req-dlr-011
		 */
		bulkUrl(verb) {
			return `/apps/integriq/api/sync-dead-letter/${verb}`
		},

		/**
		 * The toast after a bulk run without failures.
		 *
		 * @param {number} ok How many ids were processed.
		 * @return {string} The toast text.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-bulk-replay-and-discard-for-sync-item-dead-letters-req-dlr-011
		 */
		bulkSuccessText(ok) {
			return n('integriq', '%n item processed', '%n items processed', ok)
		},
	},
}
</script>

<style scoped>
.syncDeadLetters__paging {
	display: flex;
	align-items: center;
	gap: 12px;
	margin-top: 12px;
}

.syncDeadLetters {
	padding: 20px;
}

.syncDeadLetters__header {
	display: flex;
	justify-content: space-between;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
	margin-bottom: 16px;
}

.syncDeadLetters__filters {
	display: flex;
	gap: 12px;
	align-items: flex-end;
}

.syncDeadLetters__bulk {
	display: flex;
	gap: 8px;
	align-items: center;
	padding: 8px 12px;
	margin-bottom: 12px;
	background: var(--color-background-hover);
	border-radius: var(--border-radius);
}

.syncDeadLetters__table {
	width: 100%;
	border-collapse: collapse;
}

.syncDeadLetters__table th,
.syncDeadLetters__table td {
	text-align: start;
	padding: 6px 10px;
	border-bottom: 1px solid var(--color-border);
}

.syncDeadLetters__errorCell {
	max-width: 320px;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.syncDeadLetters__badge {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
}

.syncDeadLetters__badge--failed {
	background: var(--color-warning, #e9a13b);
	color: var(--color-primary-text);
}

.syncDeadLetters__badge--replayed {
	background: var(--color-success, #46ba61);
	color: var(--color-primary-text);
}

.syncDeadLetters__badge--discarded {
	background: var(--color-text-maxcontrast);
	color: var(--color-main-background);
}

.syncDeadLetters__loading,
.syncDeadLetters__empty {
	margin: 32px auto;
	text-align: center;
	color: var(--color-text-maxcontrast);
}
</style>
