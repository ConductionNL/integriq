<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  ApprovalDetail — a single approval_request's detail + approve/reject
  actions (manifest `type: custom`, `component: ApprovalDetail`, route
  `/approvals/:id`).

  Approve and Reject are standard NcButton components (not icon-only), so
  they are keyboard-reachable per WCAG AA. Reject reveals an inline required
  comment field and stays disabled until a non-empty comment is entered
  (approval-workflow REQ-004 / REQ-007). Approve's comment is optional. Both
  hit the bespoke two-layer-authorized `/api/approvals/{id}/{approve|reject}`
  routes. No inline NcModal/NcDialog is used, so the interaction stays within
  the page without tripping the modal-isolation gate.

  @spec openspec/specs/approval-workflow/spec.md
-->
<template>
	<div class="approvalDetail">
		<NcButton variant="tertiary" class="approvalDetail__back" @click="goBack">
			{{ t('integriq', 'Back to approvals') }}
		</NcButton>

		<NcLoadingIcon v-if="loading" :size="32" class="approvalDetail__loading" />

		<div v-else-if="request" class="approvalDetail__body">
			<div class="approvalDetail__meta">
				<h2>{{ t('integriq', 'Approval request') }}</h2>
				<span
					class="approvalDetail__badge"
					:class="`approvalDetail__badge--${request.status}`">
					{{ approvalLabel(request.status) }}
				</span>
			</div>

			<dl class="approvalDetail__fields">
				<dt>{{ t('integriq', 'Approver group') }}</dt>
				<dd>{{ request.approverGroup || '—' }}</dd>
				<dt>{{ t('integriq', 'Requester') }}</dt>
				<dd>{{ request.requester || '—' }}</dd>
				<dt>{{ t('integriq', 'Created') }}</dt>
				<dd>{{ request.createdAt || '—' }}</dd>
				<dt>{{ t('integriq', 'Expires') }}</dt>
				<dd>{{ request.expiresAt || '—' }}</dd>
				<dt>{{ t('integriq', 'On reject') }}</dt>
				<dd>{{ approvalLabel(request.onReject) || '—' }}</dd>
				<dt>{{ t('integriq', 'On timeout') }}</dt>
				<dd>{{ approvalLabel(request.onTimeout) || '—' }}</dd>
				<template v-if="request.snapshotPreview">
					<dt>{{ t('integriq', 'Request') }}</dt>
					<dd>
						{{ request.snapshotPreview.method || '—' }}
						{{ request.snapshotPreview.path || '' }}
					</dd>
				</template>
			</dl>

			<ApprovalChangeSet
				v-if="request.changeSet"
				:changeSet="request.changeSet" />

			<!-- Audit trail (visible for resolved requests) -->
			<div
				v-if="request.approverUserId || request.comment"
				class="approvalDetail__audit"
				data-testid="audit-trail">
				<h3>{{ t('integriq', 'Audit') }}</h3>
				<p v-if="request.approverUserId">
					{{
						t('integriq', 'Resolved by {who}', {
							who: request.approverUserId,
						})
					}}
					<span v-if="request.approvedAt">— {{ request.approvedAt }}</span>
					<span v-else-if="request.rejectedAt"
						>— {{ request.rejectedAt }}</span
					>
				</p>
				<p v-if="request.comment">
					<strong>{{ t('integriq', 'Comment') }}:</strong>
					{{ request.comment }}
				</p>
				<p v-if="request.resumeResult">
					<strong>{{ t('integriq', 'Resume result') }}:</strong>
					{{ approvalLabel(request.resumeResult) }}
				</p>
				<p v-if="request.supersededBy">
					<NcButton
						variant="tertiary"
						@click="openRequest(request.supersededBy)">
						{{
							t('integriq', 'Open the request that replaced this one')
						}}
					</NcButton>
				</p>
			</div>

			<!-- Actions (only while pending) -->
			<div v-if="request.status === 'pending'" class="approvalDetail__actions">
				<label
					class="approvalDetail__commentLabel"
					:for="'approval-comment-' + uid">
					{{
						t(
							'integriq',
							'Comment (required to reject, optional to approve)',
						)
					}}
				</label>
				<textarea
					:id="'approval-comment-' + uid"
					v-model="comment"
					class="approvalDetail__comment"
					rows="3"
					:placeholder="t('integriq', 'Add a note…')" />
				<div class="approvalDetail__buttons">
					<NcButton variant="primary" :disabled="busy" @click="approve">
						{{ t('integriq', 'Approve') }}
					</NcButton>
					<NcButton
						variant="error"
						:disabled="busy || !comment.trim()"
						data-testid="reject-button"
						@click="reject">
						{{ t('integriq', 'Reject') }}
					</NcButton>
				</div>
			</div>
		</div>

		<NcEmptyContent
			v-else
			:name="t('integriq', 'Approval request not found')"
			:description="
				t(
					'integriq',
					'It may have been removed or you are not authorized to view it.',
				)
			">
			<template #icon>
				<AlertCircleOutline :size="48" />
			</template>
		</NcEmptyContent>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import ApprovalChangeSet from '../../components/Approvals/ApprovalChangeSet.vue'
import { failureSuffix, supersededBy } from './approvalErrors.js'
import { approvalLabel } from './approvalLabels.js'

let uidCounter = 0

export default {
	name: 'ApprovalDetail',

	components: {
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		AlertCircleOutline,
		ApprovalChangeSet,
	},

	data() {
		return {
			uid: ++uidCounter,
			request: null,
			loading: false,
			busy: false,
			comment: '',
		}
	},

	computed: {
		/** @spec openspec/specs/approval-workflow/spec.md */
		requestId() {
			return this.$route?.params?.id
		},
	},

	watch: {
		/**
		 * Opening the request that replaced this one reuses this page.
		 *
		 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-accepting-writes-the-previewed-change-set-or-asks-again-req-inav-004
		 */
		requestId() {
			this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,
		approvalLabel,
		/**
		 * Navigate back to the approvals list.
		 *
		 * @spec openspec/specs/approval-workflow/spec.md
		 */
		goBack() {
			this.$router.push('/approvals')
		},

		/**
		 * Open another approval request, such as the one that replaced this.
		 *
		 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-accepting-writes-the-previewed-change-set-or-asks-again-req-inav-004
		 * @param {string} id The approval_request id.
		 */
		openRequest(id) {
			this.$router.push(`/approvals/${id}`)
		},

		/**
		 * Say that the source changed after the preview, and open the request
		 * that carries the new change set.
		 *
		 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-accepting-writes-the-previewed-change-set-or-asks-again-req-inav-004
		 * @param {string} id The replacing approval_request id.
		 */
		openReplacement(id) {
			showWarning(
				t(
					'integriq',
					'The source changed after this preview. Nothing was written. A new request shows the new changes.',
				),
			)
			this.openRequest(id)
		},

		/**
		 * Fetch this request's detail from the two-layer-authorized endpoint.
		 *
		 * @spec openspec/specs/approval-workflow/spec.md
		 */
		async load() {
			this.loading = true
			try {
				const res = await axios.get(
					generateUrl(`/apps/integriq/api/approvals/${this.requestId}`),
				)
				this.request = res.data
			} catch (err) {
				this.request = null
			} finally {
				this.loading = false
			}
		},

		/**
		 * Approve the request (optional comment), resuming the suspended chain.
		 *
		 * @spec openspec/specs/approval-workflow/spec.md
		 */
		async approve() {
			this.busy = true
			try {
				await axios.post(
					generateUrl(
						`/apps/integriq/api/approvals/${this.requestId}/approve`,
					),
					{ comment: this.comment },
				)
				showSuccess(t('integriq', 'Approved'))
				await this.load()
			} catch (err) {
				// The source changed after the preview (REQ-INAV-004): nothing
				// was written and a new request carries the new change set.
				const replacedBy = supersededBy(err)
				if (replacedBy) {
					this.openReplacement(replacedBy)
					return
				}
				showError(t('integriq', 'Approve failed') + failureSuffix(err))
			} finally {
				this.busy = false
			}
		},

		/**
		 * Reject the request with a mandatory comment.
		 *
		 * @spec openspec/specs/approval-workflow/spec.md
		 */
		async reject() {
			if (!this.comment.trim()) {
				return
			}
			this.busy = true
			try {
				await axios.post(
					generateUrl(
						`/apps/integriq/api/approvals/${this.requestId}/reject`,
					),
					{ comment: this.comment },
				)
				showSuccess(t('integriq', 'Rejected'))
				await this.load()
			} catch (err) {
				showError(t('integriq', 'Reject failed') + failureSuffix(err))
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.approvalDetail {
	padding: 20px;
	max-width: 720px;
}

.approvalDetail__back {
	margin-bottom: 16px;
}

.approvalDetail__meta {
	display: flex;
	gap: 12px;
	align-items: center;
	margin-bottom: 16px;
}

.approvalDetail__badge {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
	font-weight: 600;
}

.approvalDetail__badge--pending {
	background: var(--color-warning, #ffeec5);
	/* The paired text colour: the primary text colour is white and unreadable on the light status backgrounds. */
	color: var(--color-warning-text, #664700);
}

.approvalDetail__badge--approved {
	background: var(--color-success, #d8f3da);
	/* The paired text colour: the primary text colour is white and unreadable on the light status backgrounds. */
	color: var(--color-success-text, #005416);
}

.approvalDetail__badge--rejected,
.approvalDetail__badge--dead_letter {
	background: var(--color-error, #ffe7e7);
	/* The paired text colour: the primary text colour is white and unreadable on the light status backgrounds. */
	color: var(--color-error-text, #8a0000);
}

.approvalDetail__badge--expired {
	background: var(--color-text-maxcontrast);
	color: var(--color-main-background);
}

.approvalDetail__fields {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 6px 16px;
	margin-bottom: 20px;
}

.approvalDetail__fields dt {
	font-weight: bold;
	color: var(--color-text-maxcontrast);
}

.approvalDetail__audit {
	margin-bottom: 20px;
	padding: 12px;
	background: var(--color-background-hover);
	border-radius: var(--border-radius);
}

.approvalDetail__commentLabel {
	display: block;
	font-weight: bold;
	margin-bottom: 6px;
}

.approvalDetail__comment {
	width: 100%;
	padding: 8px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	resize: vertical;
	margin-bottom: 12px;
}

.approvalDetail__buttons {
	display: flex;
	gap: 8px;
}

.approvalDetail__loading {
	margin: 32px auto;
}
</style>
