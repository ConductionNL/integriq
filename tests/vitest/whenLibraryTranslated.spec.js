import { describe, expect, it, vi } from 'vitest'
import { whenLibraryTranslated } from '../../src/utils/whenLibraryTranslated.js'

describe('whenLibraryTranslated', () => {
	it('mounts at once when the library returned nothing', () => {
		const mount = vi.fn()
		whenLibraryTranslated(undefined, mount)
		expect(mount).toHaveBeenCalledTimes(1)
	})

	it("mounts after the reader's catalogue is registered", async () => {
		let resolve
		const ready = new Promise((r) => {
			resolve = r
		})
		const mount = vi.fn()
		whenLibraryTranslated(ready, mount)
		expect(mount).not.toHaveBeenCalled()
		resolve()
		await ready
		expect(mount).toHaveBeenCalledTimes(1)
	})

	it('still mounts when the catalogue could not be fetched', async () => {
		const ready = Promise.reject(new Error('offline'))
		const mount = vi.fn()
		whenLibraryTranslated(ready, mount)
		await ready.catch(() => {})
		await Promise.resolve()
		expect(mount).toHaveBeenCalledTimes(1)
	})
})
