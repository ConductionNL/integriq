<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  ApprovalsIndex — the Pending Approvals operations view (manifest
  `type: custom`, `component: ApprovalsIndex`).

  Why a custom page rather than a plain CnIndexPage: the Approvals surface is
  a *filtered* operational view over approval_request backed by a dedicated
  two-layer-authorized endpoint (`GET /api/approvals`, which returns only the
  rows the caller may act on), with a status filter
  (pending/approved/rejected/expired/dead_letter) and per-row navigation into
  a detail page whose Approve/Reject verbs hit the bespoke
  `/api/approvals/{id}/approve|reject` routes — not the generic OR object CRUD
  a CnIndexPage drives. Mirrors the established EventDeliveriesPage precedent.

  @spec openspec/specs/approval-workflow/spec.md
-->
<template>
	<div class="approvals">
		<div class="approvals__header">
			<h2>{{ t('integriq', 'Approvals') }}</h2>
			<div class="approvals__filters">
				<NcSelect
					:modelValue="statusFilterOption"
					:inputLabel="t('integriq', 'Status')"
					:options="statusOptions"
					@update:modelValue="onStatusFilter" />
			</div>
		</div>

		<NcLoadingIcon v-if="loading" :size="32" class="approvals__loading" />

		<NcEmptyContent
			v-else-if="!rows.length"
			data-testid="empty-state"
			:name="t('integriq', 'No approval requests')"
			:description="
				t('integriq', 'There are no approval requests matching this filter.')
			">
			<template #icon>
				<CheckboxMarkedCircleOutline :size="48" />
			</template>
		</NcEmptyContent>

		<table v-else class="approvals__table" data-testid="approvals-table">
			<thead>
				<tr>
					<th scope="col">{{ t('integriq', 'Status') }}</th>
					<th scope="col">{{ t('integriq', 'Approver group') }}</th>
					<th scope="col">{{ t('integriq', 'Requester') }}</th>
					<th scope="col">{{ t('integriq', 'Created') }}</th>
					<th scope="col">{{ t('integriq', 'Expires') }}</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in rows" :key="row.id">
					<td>
						<span
							class="approvals__badge"
							:class="`approvals__badge--${row.status}`">
							{{ approvalLabel(row.status) }}
						</span>
					</td>
					<td>{{ row.approverGroup }}</td>
					<td>{{ row.requester || '—' }}</td>
					<td>{{ row.createdAt || '—' }}</td>
					<td>{{ row.expiresAt || '—' }}</td>
					<td>
						<NcButton variant="tertiary" @click="openDetail(row)">
							{{ t('integriq', 'Open') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcEmptyContent, NcLoadingIcon, NcSelect } from '@nextcloud/vue'
import CheckboxMarkedCircleOutline from 'vue-material-design-icons/CheckboxMarkedCircleOutline.vue'
import { approvalLabel, approvalStatusOptions } from './approvalLabels.js'

export default {
	name: 'ApprovalsIndex',

	components: {
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		NcSelect,
		CheckboxMarkedCircleOutline,
	},

	data() {
		return {
			rows: [],
			loading: false,
			statusFilter: 'pending',
			statusOptions: approvalStatusOptions(),
		}
	},

	computed: {
		/**
		 * The option object NcSelect shows for the stored status id.
		 *
		 * @return {{id: string, label: string}|null} The selected option.
		 * @spec openspec/changes/archive/2026-11-29-approvals-verification-pack/tasks.md
		 */
		statusFilterOption() {
			return (
				this.statusOptions.find((option) => option.id === this.statusFilter)
				?? null
			)
		},
	},

	mounted() {
		this.reload()
	},

	methods: {
		t,
		approvalLabel,
		/**
		 * Keep the status id from the picked option and reload.
		 *
		 * @param {{id: string}|string|null} value The picked option, or null when cleared.
		 * @spec openspec/changes/archive/2026-11-29-approvals-verification-pack/tasks.md
		 */
		onStatusFilter(value) {
			this.statusFilter =
				typeof value === 'string' ? value : (value?.id ?? null)
			this.reload()
		},

		/**
		 * Navigate to a request's detail page.
		 *
		 * @param {object} row Approval request row.
		 * @spec openspec/specs/approval-workflow/spec.md
		 */
		openDetail(row) {
			this.$router.push(`/approvals/${row.id}`)
		},

		/**
		 * Fetch the caller-visible approval requests from the two-layer-authorized endpoint.
		 *
		 * @spec openspec/specs/approval-workflow/spec.md
		 */
		async reload() {
			this.loading = true
			try {
				const params = {}
				if (this.statusFilter) {
					params.status = this.statusFilter
				}
				const res = await axios.get(
					generateUrl('/apps/integriq/api/approvals'),
					{ params },
				)
				this.rows = res.data?.results || []
			} catch (err) {
				showError(t('integriq', 'Failed to load approval requests'))
				this.rows = []
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped>
.approvals {
	padding: 20px;
}

.approvals__header {
	display: flex;
	justify-content: space-between;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
	margin-bottom: 16px;
}

.approvals__filters {
	display: flex;
	gap: 12px;
	align-items: flex-end;
}

.approvals__table {
	width: 100%;
	border-collapse: collapse;
}

.approvals__table th,
.approvals__table td {
	text-align: start;
	padding: 6px 10px;
	border-bottom: 1px solid var(--color-border);
}

.approvals__badge {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
}

.approvals__badge--pending {
	background: var(--color-warning, #ffeec5);
	/* The paired text colour: the primary text colour is white and unreadable on the light status backgrounds. */
	color: var(--color-warning-text, #664700);
}

.approvals__badge--approved {
	background: var(--color-success, #d8f3da);
	/* The paired text colour: the primary text colour is white and unreadable on the light status backgrounds. */
	color: var(--color-success-text, #005416);
}

.approvals__badge--rejected,
.approvals__badge--dead_letter {
	background: var(--color-error, #ffe7e7);
	/* The paired text colour: the primary text colour is white and unreadable on the light status backgrounds. */
	color: var(--color-error-text, #8a0000);
}

.approvals__badge--expired {
	background: var(--color-text-maxcontrast);
	color: var(--color-main-background);
}

.approvals__loading {
	margin: 32px auto;
}
</style>
