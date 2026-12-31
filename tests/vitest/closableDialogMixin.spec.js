/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The close relay of the dialogs that ModalHost opens: NcDialog reports its
 * open state and a dialog that closes asks the host to close it.
 *
 * @spec openspec/specs/connector-catalog/spec.md#requirement-catalog-detail-modal-offers-an-authorized-enable-or-instantiate-action-req-002
 */

import { describe, expect, it, vi } from 'vitest'
import closableDialog from '../../src/mixins/closableDialog.js'

/**
 * An instance stand-in: the mixin's methods bound to a plain object with an emit spy.
 *
 * @return {object} the instance
 */
function instance() {
	const vm = { $emit: vi.fn() }
	for (const [name, method] of Object.entries(closableDialog.methods)) {
		vm[name] = method.bind(vm)
	}
	return vm
}

describe('closableDialog mixin', () => {
	it('asks the host to close when NcDialog reports it closed', () => {
		const vm = instance()
		vm.onOpenChanged(false)
		expect(vm.$emit).toHaveBeenCalledTimes(1)
		expect(vm.$emit).toHaveBeenCalledWith('close')
	})

	it('does not close when NcDialog reports it open', () => {
		const vm = instance()
		vm.onOpenChanged(true)
		expect(vm.$emit).not.toHaveBeenCalled()
	})

	it('close emits the close event with no payload', () => {
		const vm = instance()
		vm.close()
		expect(vm.$emit).toHaveBeenCalledWith('close')
		expect(vm.$emit.mock.calls[0]).toHaveLength(1)
	})
})
