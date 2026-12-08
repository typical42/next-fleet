/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'

import { ConflictError, NotFoundError, OfflineError, RefusedError, UnansweredError, UnitsChangedError } from '../services/api.js'
import { holds, retriedCreate, retriedEdit, retriedEdits } from './retried.js'

const ROW = { uuid: 'x-1', updated_at: 1 }
const EDITED = { uuid: 'x-1', updated_at: 2 }

describe('a retried create', () => {
	it('sends its uuid with every try, and edits nothing when no answer was lost', async () => {
		const creation = retriedCreate()
		const create = vi.fn().mockResolvedValue(ROW)
		const edit = vi.fn()

		expect(await creation.send({ a: 1 }, create, edit)).toBe(ROW)

		expect(create).toHaveBeenCalledWith({ a: 1, client_uuid: creation.uuid })
		expect(edit).not.toHaveBeenCalled()
		expect(creation.unsure.value).toBe(false)
	})

	it('takes the same values in another key order as the same try', async () => {
		const creation = retriedCreate()
		const create = vi.fn().mockRejectedValueOnce(new OfflineError('offline')).mockResolvedValue(ROW)
		const edit = vi.fn()

		await expect(creation.send({ a: 1, units: { odo_unit: 'km', volume_unit: 'l' } }, create, edit)).rejects.toThrow('offline')
		await creation.send({ units: { volume_unit: 'l', odo_unit: 'km' }, a: 1 }, create, edit)

		expect(edit).not.toHaveBeenCalled()
	})

	it('writes the correction over the row a retry answers, and answers the edited row', async () => {
		const creation = retriedCreate()
		const create = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockResolvedValue(ROW)
		const edit = vi.fn().mockResolvedValue(EDITED)

		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow('502')
		expect(creation.unsure.value).toBe(true)

		expect(await creation.send({ a: 2 }, create, edit)).toBe(EDITED)
		expect(edit).toHaveBeenCalledWith(ROW, { a: 2 })
		expect(creation.unsure.value).toBe(false)
	})

	it('stays unsure after a refusal, and still edits once an answer comes', async () => {
		const creation = retriedCreate()
		const create = vi.fn()
			.mockRejectedValueOnce(new UnansweredError('502'))
			.mockRejectedValueOnce(new RefusedError('no', 'end_below_start'))
			.mockResolvedValue(ROW)
		const edit = vi.fn().mockResolvedValue(EDITED)

		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
		await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('no')
		expect(creation.unsure.value).toBe(true)
		await creation.send({ a: 3 }, create, edit)

		expect(edit).toHaveBeenCalledWith(ROW, { a: 3 })
	})

	/** The row then holds the first try's values or the edit's: either may differ from the next. */
	it('edits on every retry after the edit itself lost its answer', async () => {
		const creation = retriedCreate()
		const create = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockResolvedValue(ROW)
		const edit = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockResolvedValue(EDITED)

		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
		await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow()
		await creation.send({ a: 1 }, create, edit)

		expect(edit.mock.calls.map(([, fields]) => fields)).toEqual([{ a: 2 }, { a: 1 }])
	})

	/**
	 * The person takes back their correction and taps Save anyway: what is on screen equals the
	 * lost try, but the refusal showed the row holds another's write since.
	 */
	it('writes the values on screen after a clash of the edit, though they equal a lost try', async () => {
		const creation = retriedCreate()
		const create = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockResolvedValue(ROW)
		const edit = vi.fn().mockRejectedValueOnce(new ConflictError('changed')).mockResolvedValue(EDITED)

		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
		await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('changed')

		expect(await creation.send({ a: 1 }, create, edit)).toBe(EDITED)
		expect(edit.mock.calls.map(([, fields]) => fields)).toEqual([{ a: 2 }, { a: 1 }])
	})

	/** The units went to miles and back while the sheet was open: two conversions may round. */
	it('writes the values on screen after a change of units, though units and values equal a lost try', async () => {
		const creation = retriedCreate()
		const km = { value: 100, units: { odo_unit: 'km' } }
		const create = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockResolvedValue(ROW)
		const edit = vi.fn().mockRejectedValueOnce(new UnitsChangedError('units')).mockResolvedValue(EDITED)

		await expect(creation.send(km, create, edit)).rejects.toThrow()
		await expect(creation.send({ value: 101, units: { odo_unit: 'km' } }, create, edit)).rejects.toThrow('units')

		expect(await creation.send(km, create, edit)).toBe(EDITED)
		expect(edit).toHaveBeenLastCalledWith(ROW, km)
	})

	it('keeps writing after a clash until an edit is answered, and not after', async () => {
		const creation = retriedCreate()
		const create = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockResolvedValue(ROW)
		const edit = vi.fn()
			.mockRejectedValueOnce(new ConflictError('changed'))
			.mockRejectedValueOnce(new RefusedError('no', 'invalid'))
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockResolvedValue(EDITED)

		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
		await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('changed')
		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow('no')
		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow('offline')
		await creation.send({ a: 1 }, create, edit)
		await creation.send({ a: 1 }, create, edit)

		expect(edit).toHaveBeenCalledTimes(4)
	})

	/** A refused create wrote nothing, so the row, if any, still holds a try's values. */
	it('edits nothing more after a clash on the create itself', async () => {
		const creation = retriedCreate()
		const create = vi.fn().mockRejectedValueOnce(new ConflictError('changed')).mockResolvedValue(ROW)
		const edit = vi.fn()

		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow('changed')
		await creation.send({ a: 1 }, create, edit)

		expect(edit).not.toHaveBeenCalled()
	})

	/** A retry does not undo a delete (docs/api.md#retried-creates): the row is gone, not saved. */
	it('takes a row deleted since as gone, edits nothing, and creates anew on the next try', async () => {
		const creation = retriedCreate()
		const first = creation.uuid
		const create = vi.fn()
			.mockRejectedValueOnce(new UnansweredError('502'))
			.mockResolvedValueOnce({ ...ROW, deleted_at: 5 })
			.mockResolvedValue(ROW)
		const edit = vi.fn()

		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
		await expect(creation.send({ a: 2 }, create, edit)).rejects.toBeInstanceOf(NotFoundError)

		expect(edit).not.toHaveBeenCalled()
		expect(creation.unsure.value).toBe(false)
		expect(creation.landed.value).toBe(false)
		expect(creation.uuid).not.toBe(first)
		expect(await creation.send({ a: 2 }, create, edit)).toBe(ROW)
		expect(create).toHaveBeenLastCalledWith({ a: 2, client_uuid: creation.uuid })
		expect(edit).not.toHaveBeenCalled()
	})

	it('takes a row deleted before the edit after the retry as gone too', async () => {
		const creation = retriedCreate()
		const first = creation.uuid
		const create = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockResolvedValue(ROW)
		const edit = vi.fn().mockRejectedValue(new NotFoundError('no such row'))

		await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
		await expect(creation.send({ a: 2 }, create, edit)).rejects.toBeInstanceOf(NotFoundError)

		expect(creation.landed.value).toBe(false)
		expect(creation.unsure.value).toBe(false)
		expect(creation.behind.value).toBe(false)
		expect(creation.uuid).not.toBe(first)
	})

	/** What a sheet says after a refusal (docs/ui.md#the-entry-sheet-in-detail). */
	describe('says the row stands without the last changes', () => {
		it.each([
			['a refusal', new RefusedError('no', 'invalid')],
			['a clash', new ConflictError('changed')],
			['a change of units', new UnitsChangedError('units')],
		])('after %s of the edit after the retry', async (_, refusal) => {
			const creation = retriedCreate()
			const create = vi.fn().mockRejectedValueOnce(new OfflineError('offline')).mockResolvedValue(ROW)
			const edit = vi.fn().mockRejectedValueOnce(refusal).mockResolvedValue(EDITED)

			await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
			expect(creation.behind.value).toBe(false)
			await expect(creation.send({ a: 2 }, create, edit)).rejects.toBe(refusal)
			expect(creation.behind.value).toBe(true)

			await creation.send({ a: 2 }, create, edit)
			expect(creation.behind.value).toBe(false)
		})

		it('and still after a retry whose own answer was lost, which wrote nothing', async () => {
			const creation = retriedCreate()
			const create = vi.fn()
				.mockRejectedValueOnce(new OfflineError('offline'))
				.mockResolvedValueOnce(ROW)
				.mockRejectedValueOnce(new OfflineError('offline'))
			const edit = vi.fn().mockRejectedValueOnce(new RefusedError('no', 'invalid'))

			await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
			await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('no')
			await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('offline')

			expect(creation.behind.value).toBe(true)
		})

		it('but not once the edit lost its answer, which may have written it', async () => {
			const creation = retriedCreate()
			const create = vi.fn().mockRejectedValueOnce(new OfflineError('offline')).mockResolvedValue(ROW)
			const edit = vi.fn()
				.mockRejectedValueOnce(new RefusedError('no', 'invalid'))
				.mockRejectedValueOnce(new UnansweredError('502'))

			await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
			await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('no')
			await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('502')

			expect(creation.landed.value).toBe(true)
			expect(creation.behind.value).toBe(false)
		})

		/** The create's route names the vehicle: the row went with it. */
		it('but not once the create finds nothing there', async () => {
			const creation = retriedCreate()
			const create = vi.fn()
				.mockRejectedValueOnce(new OfflineError('offline'))
				.mockResolvedValueOnce(ROW)
				.mockRejectedValueOnce(new NotFoundError('no such vehicle'))
			const edit = vi.fn().mockRejectedValueOnce(new RefusedError('no', 'invalid'))

			await expect(creation.send({ a: 1 }, create, edit)).rejects.toThrow()
			await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('no')
			await expect(creation.send({ a: 2 }, create, edit)).rejects.toThrow('no such vehicle')

			expect(creation.behind.value).toBe(false)
		})

		it('but not before any create was answered', async () => {
			const creation = retriedCreate()
			const create = vi.fn().mockRejectedValue(new RefusedError('no', 'invalid'))

			await expect(creation.send({ a: 1 }, create, vi.fn())).rejects.toThrow('no')

			expect(creation.behind.value).toBe(false)
		})
	})
})

describe('a retried edit', () => {
	const READ = { uuid: 'x-1', updated_at: 2, a: 1, note: 'kept' }

	it('takes the row as answered when a retry is refused and the row holds what it sends', async () => {
		const edit = retriedEdit()
		const write = vi.fn().mockRejectedValueOnce(new OfflineError('offline')).mockRejectedValueOnce(new ConflictError('moved'))
		const reread = vi.fn().mockResolvedValue(READ)

		await expect(edit.send({ a: 1, note: ' kept ' }, ROW, write, reread)).rejects.toThrow('offline')
		expect(await edit.send({ a: 1, note: ' kept ' }, ROW, write, reread)).toBe(READ)

		expect(write).toHaveBeenCalledTimes(2)
	})

	/** A handover: who wrote it says whether the lost try landed, whatever the numbers became since. */
	it('takes the row as answered when the edit\'s own test says a lost try wrote it', async () => {
		const edit = retriedEdit((row) => row.out_by === 'me')
		const write = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockRejectedValueOnce(new ConflictError('moved'))
		const read = { ...READ, a: 3, out_by: 'me' }
		const reread = vi.fn().mockResolvedValue(read)

		await expect(edit.send({ a: 1 }, ROW, write, reread)).rejects.toThrow('502')
		expect(await edit.send({ a: 2 }, ROW, write, reread)).toBe(read)
	})

	it('keeps the refusal when the edit\'s own test says somebody else wrote the row', async () => {
		const edit = retriedEdit((row) => row.out_by === 'me')
		const write = vi.fn().mockRejectedValueOnce(new UnansweredError('502')).mockRejectedValue(new ConflictError('moved'))
		const reread = vi.fn().mockResolvedValue({ ...READ, out_by: 'anna' })

		await expect(edit.send({ a: 1 }, ROW, write, reread)).rejects.toThrow('502')
		await expect(edit.send({ a: 1 }, ROW, write, reread)).rejects.toBeInstanceOf(ConflictError)
		expect(write).toHaveBeenCalledTimes(2)
	})

	it('writes a correction over the row a lost try left, under the token read back', async () => {
		const edit = retriedEdit()
		const write = vi.fn()
			.mockRejectedValueOnce(new UnansweredError('502'))
			.mockRejectedValueOnce(new ConflictError('moved'))
			.mockResolvedValueOnce(EDITED)
		const reread = vi.fn().mockResolvedValue(READ)

		await expect(edit.send({ a: 1 }, ROW, write, reread)).rejects.toThrow('502')
		expect(await edit.send({ a: 2 }, ROW, write, reread)).toBe(EDITED)

		expect(write).toHaveBeenLastCalledWith(READ, { a: 2 })
	})

	it('keeps the refusal when the row holds neither try, as somebody else wrote it', async () => {
		const edit = retriedEdit()
		const write = vi.fn().mockRejectedValueOnce(new OfflineError('offline')).mockRejectedValue(new ConflictError('moved'))
		const reread = vi.fn().mockResolvedValue({ ...READ, a: 3 })

		await expect(edit.send({ a: 1 }, ROW, write, reread)).rejects.toThrow('offline')
		await expect(edit.send({ a: 1 }, ROW, write, reread)).rejects.toBeInstanceOf(ConflictError)

		expect(write).toHaveBeenCalledTimes(2)
	})

	/** Its lost try stood as sent nowhere, so it explains no later 412 either. */
	it('forgets a lost try once a refusal stood', async () => {
		const edit = retriedEdit()
		const write = vi.fn().mockRejectedValueOnce(new OfflineError('offline')).mockRejectedValue(new ConflictError('moved'))
		const reread = vi.fn().mockResolvedValueOnce({ ...READ, a: 3 }).mockResolvedValue(READ)

		await expect(edit.send({ a: 1 }, ROW, write, reread)).rejects.toThrow('offline')
		await expect(edit.send({ a: 2 }, ROW, write, reread)).rejects.toBeInstanceOf(ConflictError)
		await expect(edit.send({ a: 2 }, ROW, write, reread)).rejects.toBeInstanceOf(ConflictError)

		expect(write).toHaveBeenCalledTimes(3)
		expect(reread).toHaveBeenCalledTimes(1)
	})

	it('reads nothing back on a refusal with no lost answer before it', async () => {
		const edit = retriedEdit()
		const reread = vi.fn().mockResolvedValue(READ)

		await expect(edit.send({ a: 1 }, ROW, vi.fn().mockRejectedValue(new ConflictError('moved')), reread)).rejects.toBeInstanceOf(ConflictError)

		expect(reread).not.toHaveBeenCalled()
	})

	it('forgets a lost try once an answer came', async () => {
		const edit = retriedEdit()
		const write = vi.fn()
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockResolvedValueOnce(EDITED)
			.mockRejectedValueOnce(new ConflictError('moved'))
		const reread = vi.fn().mockResolvedValue(READ)

		await expect(edit.send({ a: 1 }, ROW, write, reread)).rejects.toThrow('offline')
		await edit.send({ a: 1 }, ROW, write, reread)
		await expect(edit.send({ a: 1 }, EDITED, write, reread)).rejects.toBeInstanceOf(ConflictError)

		expect(reread).not.toHaveBeenCalled()
	})

	it('keeps the refusal when the row cannot be read back', async () => {
		const edit = retriedEdit()
		const write = vi.fn().mockRejectedValueOnce(new OfflineError('offline')).mockRejectedValue(new ConflictError('moved'))

		await expect(edit.send({ a: 1 }, ROW, write, vi.fn().mockResolvedValue(READ))).rejects.toThrow('offline')
		await expect(edit.send({ a: 1 }, ROW, write, vi.fn().mockRejectedValue(new OfflineError('offline')))).rejects.toBeInstanceOf(ConflictError)
	})

	it('keeps each row\'s lost tries to that row', async () => {
		const edition = retriedEdits()
		const write = vi.fn().mockRejectedValueOnce(new OfflineError('offline')).mockRejectedValue(new ConflictError('moved'))
		const reread = vi.fn().mockResolvedValue(READ)

		await expect(edition('x-1').send({ a: 1 }, ROW, write, reread)).rejects.toThrow('offline')
		await expect(edition('x-2').send({ a: 1 }, ROW, write, reread)).rejects.toBeInstanceOf(ConflictError)
		expect(await edition('x-1').send({ a: 1 }, ROW, write, reread)).toBe(READ)

		expect(edition('x-1')).toBe(edition('x-1'))
	})

	it('compares lists and objects in any key order, and ignores the units the server checked', () => {
		expect(holds({ b: [1, 2], c: { x: 1, y: 2 } }, { c: { y: 2, x: 1 }, b: [1, 2], units: { odo_unit: 'mi' } })).toBe(true)
		expect(holds({ b: [1, 2] }, { b: [2, 1] })).toBe(false)
		expect(holds({ a: null }, { a: '  ' })).toBe(true)
		expect(holds({ a: '' }, { a: '' })).toBe(true)
		expect(holds({ a: 1 }, { a: '1' })).toBe(false)
		expect(holds({ a: null }, { a: [] })).toBe(true)
		expect(holds({ a: null }, { a: ['x'] })).toBe(false)
		expect(holds({}, { a: 1 })).toBe(false)
		expect(holds({ a: '1' }, { a: 1 })).toBe(false)
	})

	/** The server keeps a zone only where it knows it and it gives the offset (Field::momentZone()). */
	it('takes a zone the server stored as none for the one sent', () => {
		expect(holds({ done_at_tz: null }, { done_at_tz: 'Europe/Kyiv' })).toBe(true)
		expect(holds({ done_at_tz: 'Europe/Lisbon' }, { done_at_tz: 'Europe/Kyiv' })).toBe(false)
	})
})
