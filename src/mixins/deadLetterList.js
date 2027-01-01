// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'

/**
 * Shared listing of the dead-letter pages: the rows, the loading flag, the
 * detail modal of one row, and the list request. The page provides the
 * methods `listPath()`, `detailKey()`, `listParams()` (the query of the
 * current filters) and `listFailedText()` (the toast when listing fails).
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
 */
export default {
	data() {
		return {
			rows: [],
			loading: false,
			total: 0,
			offset: 0,
			pageSize: 50,
		}
	},

	mounted() {
		this.reload()
	},

	computed: {
		/**
		 * @return {boolean} Whether an earlier page exists.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		hasPrevious() {
			return this.offset > 0
		},

		/**
		 * @return {boolean} Whether a later page exists.
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		hasNext() {
			return this.offset + this.rows.length < this.total
		},
	},

	methods: {
		/**
		 * Show another page of the listing.
		 *
		 * @param {number} step -1 for the previous page, 1 for the next.
		 * @return {Promise<void>}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		async goToPage(step) {
			this.offset = Math.max(0, this.offset + step * this.pageSize)
			await this.loadRows()
		},

		/**
		 * Open the detail modal on one row.
		 *
		 * @param {object} row The dead-letter row.
		 * @return {void}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-ui-in-the-synchronizations-section-req-dlr-012
		 */
		openDetail(row) {
			this.detail = { open: true, [this.detailKey()]: row }
		},

		/**
		 * Close the detail modal.
		 *
		 * @return {void}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-ui-in-the-synchronizations-section-req-dlr-012
		 */
		closeDetail() {
			this.detail = { open: false, [this.detailKey()]: null }
		},

		/**
		 * Fetch the rows for the current filters from the admin-only
		 * endpoint; the selection is cleared first.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		async reload() {
			this.offset = 0
			await this.loadRows()
		},

		/**
		 * Take the rows and the total from a list answer.
		 *
		 * @param {object|null} data The answer, or null for an empty list.
		 * @return {void}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		applyList(data) {
			this.rows = data?.results || []
			this.total = data?.total || this.rows.length
		},

		/**
		 * Fetch the rows of the current page.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
		 */
		async loadRows() {
			this.loading = true
			this.selected = []
			try {
				const res = await axios.get(generateUrl(this.listPath()), {
					params: {
						...this.listParams(),
						limit: this.pageSize,
						offset: this.offset,
					},
				})
				this.applyList(res.data)
			} catch {
				showError(this.listFailedText())
				this.applyList(null)
			} finally {
				this.loading = false
			}
		},
	},
}
