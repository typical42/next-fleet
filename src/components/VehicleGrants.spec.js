/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { addGrant, changeGrant, listGrants, revokeGrant, searchGrantees, UnansweredError } from '../services/api.js'
import VehicleGrants from './VehicleGrants.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	addGrant: vi.fn(),
	changeGrant: vi.fn(),
	listGrants: vi.fn(),
	revokeGrant: vi.fn(),
	searchGrantees: vi.fn(),
}))

const OWNED = { uuid: 'v-1', may: ['view', 'log', 'edit', 'delete', 'own'] }

/** @type {import('../services/api.types.js').Grant} */
const ANNA = { uuid: 'g-1', grantee: 'anna', grantee_type: 'user', display_name: 'Anna O\'Brien', role: 'driver', take_now: true }
/** @type {import('../services/api.types.js').Grant} */
const CREW = { uuid: 'g-2', grantee: 'crew', grantee_type: 'group', display_name: 'R&D', role: 'viewer', take_now: true }

/**
 * @param {object} [vehicle] - the vehicle the sheet edits
 * @param {boolean} [approval] - whether its bookings wait for an answer, as the sheet now says
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the section, once its list was read
 */
async function section(vehicle = OWNED, approval = false) {
	const wrapper = shallowMount(VehicleGrants, {
		props: { vehicle, approval },
		global: { renderStubDefaultSlot: true },
	})
	await flushPromises()
	return wrapper
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the section
 * @param {string} label - the select's label, visible or not
 * @return {any} the select
 */
function select(wrapper, label) {
	return wrapper.findAllComponents(NcSelect)
		.find((/** @type {any} */ one) => one.props('inputLabel') === label || one.props('ariaLabelCombobox') === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the section
 * @param {string} text - the button's words, or its label where it shows fewer
 * @return {any} the button
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text || one.props('ariaLabel') === text)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the section
 * @return {any[]} the Take it now switches, row by row
 */
function switches(wrapper) {
	return wrapper.findAllComponents(NcFormBoxSwitch)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the section
 * @return {string[]} each grant's line, as shown
 */
function rows(wrapper) {
	return wrapper.findAll('.grants__name').map((one) => one.text())
}

beforeEach(() => {
	vi.resetAllMocks()
	vi.mocked(listGrants).mockResolvedValue([ANNA, CREW])
	vi.mocked(searchGrantees).mockResolvedValue([])
})

describe('the Access section', () => {
	it('lists each grant with its name, its type and its role', async () => {
		const wrapper = await section()

		expect(listGrants).toHaveBeenCalledWith('v-1')
		expect(rows(wrapper)).toEqual(['Anna O\'Brien', 'R&D'])
		expect(wrapper.findAll('.grants__type').map((one) => one.text())).toEqual(['Account', 'Group'])
		expect(select(wrapper, 'Role of Anna O\'Brien').props('modelValue').label).toBe('Driver')
		expect(select(wrapper, 'Role of R&D').props('modelValue').label).toBe('Viewer')
	})

	it('shows nothing and asks nothing of somebody who does not own the vehicle', async () => {
		const wrapper = await section({ uuid: 'v-1', may: ['view', 'log', 'edit', 'delete'] })

		expect(listGrants).not.toHaveBeenCalled()
		expect(wrapper.html()).toBe('<!--v-if-->')
	})

	/** The heading above is the sheet's, so an unread list says why it is empty. */
	it('says so when the list cannot be read, and offers no change', async () => {
		vi.mocked(listGrants).mockRejectedValue(new Error('the server is down'))

		const wrapper = await section()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The list could not be read: the server is down')
		expect(button(wrapper, 'Give access')).toBeUndefined()
	})

	it('says when nobody else has access', async () => {
		vi.mocked(listGrants).mockResolvedValue([])

		const wrapper = await section()

		expect(wrapper.text()).toContain('Only you have access to this vehicle.')
	})

	it('offers the accounts and groups core finds, telling them apart', async () => {
		vi.mocked(searchGrantees).mockResolvedValue([
			{ grantee: 'ben', grantee_type: 'user', display_name: 'Ben' },
			{ grantee: 'r&d', grantee_type: 'group', display_name: 'Ben\'s team' },
		])
		const wrapper = await section()

		await wrapper.findComponent(NcSelectUsers).vm.$emit('search', 'ben')
		await flushPromises()

		expect(searchGrantees).toHaveBeenCalledWith('ben')
		const options = wrapper.findComponent(NcSelectUsers).props('options')
		expect(options.map((/** @type {any} */ one) => one.id)).toEqual(['user:ben', 'group:r&d'])
		expect(options[0]).toMatchObject({ displayName: 'Ben', user: 'ben' })
		expect(options[1]).toMatchObject({ displayName: 'Ben\'s team', subname: 'Group r&d', isNoUser: true })
	})

	it('keeps the matches for what was typed last, whichever answer comes last', async () => {
		/** @type {(found: any[]) => void} */
		let answerFirst = () => {}
		vi.mocked(searchGrantees)
			.mockReturnValueOnce(new Promise((resolve) => { answerFirst = resolve }))
			.mockResolvedValueOnce([{ grantee: 'anna', grantee_type: 'user', display_name: 'Anna' }])
		const wrapper = await section()

		await wrapper.findComponent(NcSelectUsers).vm.$emit('search', 'an')
		await wrapper.findComponent(NcSelectUsers).vm.$emit('search', 'anna')
		await flushPromises()
		answerFirst([{ grantee: 'andy', grantee_type: 'user', display_name: 'Andy' }])
		await flushPromises()

		expect(wrapper.findComponent(NcSelectUsers).props('options').map((/** @type {any} */ one) => one.id)).toEqual(['user:anna'])
	})

	it('gives the one picked access with the role chosen, and starts over', async () => {
		vi.mocked(searchGrantees).mockResolvedValue([{ grantee: 'crew', grantee_type: 'group', display_name: 'R&D' }])
		vi.mocked(listGrants).mockResolvedValue([ANNA])
		vi.mocked(addGrant).mockResolvedValue([ANNA, { ...CREW, role: 'manager' }])
		const wrapper = await section()
		expect(button(wrapper, 'Give access').props('disabled')).toBe(true)

		await wrapper.findComponent(NcSelectUsers).vm.$emit('search', 'cr')
		await flushPromises()
		await wrapper.findComponent(NcSelectUsers).vm.$emit('update:modelValue', wrapper.findComponent(NcSelectUsers).props('options')[0])
		await select(wrapper, 'Role').vm.$emit('update:modelValue', { id: 'manager', label: 'Manager' })
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()

		expect(addGrant).toHaveBeenCalledWith('v-1', expect.objectContaining({ grantee: 'crew', grantee_type: 'group' }), 'manager', expect.any(String))
		expect(rows(wrapper)).toEqual(['Anna O\'Brien', 'R&D'])
		expect(wrapper.findComponent(NcSelectUsers).props('modelValue')).toBeNull()
		expect(wrapper.emitted('granted')).toHaveLength(1)
	})

	it('offers a driver first, the role a car is lent for', async () => {
		const wrapper = await section()

		expect(select(wrapper, 'Role').props('modelValue').id).toBe('driver')
		expect(select(wrapper, 'Role').props('options').map((/** @type {any} */ one) => one.label)).toEqual(['Viewer', 'Driver', 'Manager'])
	})

	it('changes a role in place', async () => {
		vi.mocked(changeGrant).mockResolvedValue([{ ...ANNA, role: 'manager' }, CREW])
		const wrapper = await section()

		await select(wrapper, 'Role of Anna O\'Brien').vm.$emit('update:modelValue', { id: 'manager', label: 'Manager' })
		await flushPromises()

		expect(changeGrant).toHaveBeenCalledWith('v-1', 'g-1', 'manager')
		expect(select(wrapper, 'Role of Anna O\'Brien').props('modelValue').id).toBe('manager')
	})

	/**
	 * Only a driver's Take it now asks anybody: managers approve their own, viewers book nothing. The
	 * switch names its driver, as the row's other controls do, so a screen reader tells the rows apart.
	 */
	it('offers the Take it now switch on driver rows while approval applies', async () => {
		vi.mocked(listGrants).mockResolvedValue([ANNA, CREW, { ...CREW, uuid: 'g-3', role: 'manager' }])
		const wrapper = await section(OWNED, true)

		expect(switches(wrapper)).toHaveLength(1)
		expect(switches(wrapper)[0].props()).toMatchObject({
			label: 'Anna O\'Brien may take it now without approval',
			description: 'May take the car at once, without approval, if it is back by midnight.',
			modelValue: true,
		})
	})

	/** The value stays stored while hidden, and asks nothing of the vehicle. */
	it('offers no Take it now switch where no approval applies', async () => {
		const wrapper = await section(OWNED, false)

		expect(switches(wrapper)).toHaveLength(0)
	})

	it('blocks and allows Take it now in place, keeping the role', async () => {
		vi.mocked(listGrants).mockResolvedValue([{ ...ANNA, take_now: false }, CREW])
		vi.mocked(changeGrant).mockResolvedValue([ANNA, CREW])
		const wrapper = await section(OWNED, true)
		expect(switches(wrapper)[0].props('modelValue')).toBe(false)

		await switches(wrapper)[0].vm.$emit('update:modelValue', true)
		await flushPromises()

		expect(changeGrant).toHaveBeenCalledWith('v-1', 'g-1', 'driver', true)
		expect(switches(wrapper)[0].props('modelValue')).toBe(true)
	})

	/** Revoking may take people off the recipients, which the sheet shows beside this section. */
	it('asks once, then removes a grant and tells the sheet', async () => {
		vi.mocked(revokeGrant).mockResolvedValue([CREW])
		const wrapper = await section()

		await button(wrapper, 'Remove Anna O\'Brien').vm.$emit('click')
		await flushPromises()
		expect(revokeGrant).not.toHaveBeenCalled()
		expect(wrapper.find('.grants__question').text()).toBe('Anna O\'Brien loses access to this vehicle.')

		await button(wrapper, 'Remove access').vm.$emit('click')
		await flushPromises()

		expect(revokeGrant).toHaveBeenCalledWith('v-1', 'g-1')
		expect(rows(wrapper)).toEqual(['R&D'])
		expect(wrapper.emitted('revoked')).toHaveLength(1)
		expect(wrapper.find('.grants__question').exists()).toBe(false)
	})

	it('keeps the grant when the question is cancelled', async () => {
		const wrapper = await section()

		await button(wrapper, 'Remove Anna O\'Brien').vm.$emit('click')
		await button(wrapper, 'Cancel').vm.$emit('click')

		expect(wrapper.find('.grants__question').exists()).toBe(false)
		expect(button(wrapper, 'Remove Anna O\'Brien')).toBeDefined()
		expect(revokeGrant).not.toHaveBeenCalled()
	})

	it('says so when a change is refused and keeps the list as it was', async () => {
		vi.mocked(changeGrant).mockRejectedValue(new Error('role is one of viewer, driver, manager'))
		const wrapper = await section()

		await select(wrapper, 'Role of Anna O\'Brien').vm.$emit('update:modelValue', { id: 'owner', label: 'Owner' })
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('Access was not changed: role is one of viewer, driver, manager')
		expect(select(wrapper, 'Role of Anna O\'Brien').props('modelValue').id).toBe('driver')
	})

	/** Core's search can offer somebody the grant then refuses: gone since, or sharing narrowed. */
	it.each(/** @type {['user'|'group', string][]} */ ([
		['user', 'You cannot give this account access.'],
		['group', 'You cannot give this group access.'],
	]))('puts a refused %s into words', async (type, words) => {
		vi.mocked(searchGrantees).mockResolvedValue([{ grantee: 'ben', grantee_type: type, display_name: 'Ben' }])
		vi.mocked(addGrant).mockRejectedValue(new Error(`grantee is no ${type} you may grant to`))
		const wrapper = await section()

		await wrapper.findComponent(NcSelectUsers).vm.$emit('search', 'be')
		await flushPromises()
		await wrapper.findComponent(NcSelectUsers).vm.$emit('update:modelValue', wrapper.findComponent(NcSelectUsers).props('options')[0])
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe(words)
		expect(rows(wrapper)).toEqual(['Anna O\'Brien', 'R&D'])
	})
})

/** docs/api.md#retried-creates: a grant whose answer was lost is sent again under its uuid. */
describe('a grant whose answer was lost', () => {
	/**
	 * @param {import('@vue/test-utils').VueWrapper} wrapper - the section
	 * @param {string} [term] - what is typed to find the grantee
	 */
	async function give(wrapper, term = 'cr') {
		await wrapper.findComponent(NcSelectUsers).vm.$emit('search', term)
		await flushPromises()
		await wrapper.findComponent(NcSelectUsers).vm.$emit('update:modelValue', wrapper.findComponent(NcSelectUsers).props('options')[0])
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()
	}

	/** @return {(string|undefined)[]} the client_uuid of each grant sent */
	function sentUuids() {
		return vi.mocked(addGrant).mock.calls.map((call) => call[3])
	}

	/**
	 * @param {string|undefined} uuid - the uuid it was given under
	 * @param {any} role - its role, as a mock receives it
	 * @param {import('../services/api.types.js').Grant} [like] - whose grant it is
	 * @return {import('../services/api.types.js').Grant} the grant as the server answers it
	 */
	function granted(uuid, role, like = CREW) {
		return { ...like, uuid: String(uuid), role }
	}

	/** @type {import('../services/api.types.js').Grant} */
	const BEN = { uuid: 'g-3', grantee: 'ben', grantee_type: 'user', display_name: 'Ben', role: 'driver', take_now: true }

	beforeEach(() => {
		vi.mocked(listGrants).mockResolvedValue([ANNA])
		vi.mocked(searchGrantees).mockImplementation(async (term) => (term === 'be'
			? [{ grantee: 'ben', grantee_type: 'user', display_name: 'Ben' }]
			: [{ grantee: 'crew', grantee_type: 'group', display_name: 'R&D' }]))
	})

	it('is sent again under the same client_uuid, and the next grant under a new one', async () => {
		vi.mocked(addGrant)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockImplementation(async (vehicle, whom, role, clientUuid) => [ANNA, granted(clientUuid, role)])
		const wrapper = await section()

		await give(wrapper)
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(true)
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()
		await give(wrapper)

		const [first, again, next] = sentUuids()
		expect(first).toMatch(/^[0-9a-f-]{36}$/)
		expect(again).toBe(first)
		expect(next).not.toBe(first)
		expect(changeGrant).not.toHaveBeenCalled()
		expect(rows(wrapper)).toEqual(['Anna O\'Brien', 'R&D'])
	})

	it('follows the answer with a role change when the role was changed between the tries', async () => {
		vi.mocked(addGrant)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockImplementation(async (vehicle, whom, role, clientUuid) => [ANNA, granted(clientUuid, 'driver')])
		vi.mocked(changeGrant).mockImplementation(async (vehicle, grant, role) => [ANNA, granted(grant, role)])
		const wrapper = await section()

		await give(wrapper)
		await select(wrapper, 'Role').vm.$emit('update:modelValue', { id: 'manager', label: 'Manager' })
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()

		const [first, again] = sentUuids()
		expect(again).toBe(first)
		expect(changeGrant).toHaveBeenCalledWith('v-1', first, 'manager')
		expect(select(wrapper, 'Role of R&D').props('modelValue').id).toBe('manager')
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
		expect(wrapper.emitted('granted')).toHaveLength(1)
	})

	/** A grant's grantee is no field an edit changes, so the lost try cannot be corrected into it. */
	it('is not answered for somebody else picked since', async () => {
		vi.mocked(addGrant)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockImplementation(async (vehicle, whom, role, clientUuid) => [ANNA, CREW, granted(clientUuid, role, BEN)])
		const wrapper = await section()

		await give(wrapper)
		await give(wrapper, 'be')

		const [first, other] = sentUuids()
		expect(other).not.toBe(first)
		expect(vi.mocked(addGrant).mock.calls[1][1]).toEqual(expect.objectContaining({ grantee: 'ben' }))
		expect(changeGrant).not.toHaveBeenCalled()
	})

	/** The server stores the name as the account manager spells it (Names::spelled()). */
	it('finds the grant answered under the spelling the server stores', async () => {
		vi.mocked(searchGrantees).mockResolvedValue([{ grantee: 'Ben', grantee_type: 'user', display_name: 'Ben' }])
		vi.mocked(addGrant)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValue([ANNA, BEN])
		vi.mocked(changeGrant).mockImplementation(async (vehicle, grant, role) => [ANNA, granted(grant, role, BEN)])
		const wrapper = await section()

		await give(wrapper, 'be')
		await select(wrapper, 'Role').vm.$emit('update:modelValue', { id: 'manager', label: 'Manager' })
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()

		expect(changeGrant).toHaveBeenCalledWith('v-1', 'g-3', 'manager')
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
		expect(wrapper.emitted('granted')).toHaveLength(1)
	})

	/** A retry does not undo a revoke; a new grant is the person's to give. */
	it('says so when the grant was taken back before the retry, and gives a new one next time', async () => {
		vi.mocked(addGrant)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce([ANNA])
			.mockImplementation(async (vehicle, whom, role, clientUuid) => [ANNA, granted(clientUuid, role)])
		const wrapper = await section()

		await give(wrapper)
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()
		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('Access was not changed: This is no longer there: it was deleted somewhere else, or your access to it ended.')
		expect(wrapper.emitted('granted')).toBeUndefined()
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()

		const [first, again, fresh] = sentUuids()
		expect(again).toBe(first)
		expect(fresh).not.toBe(first)
		expect(rows(wrapper)).toEqual(['Anna O\'Brien', 'R&D'])
		expect(wrapper.emitted('granted')).toHaveLength(1)
	})

	it('says it was given already when the role change after it is refused, and shows it', async () => {
		vi.mocked(addGrant)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockImplementation(async (vehicle, whom, role, clientUuid) => [ANNA, granted(clientUuid, 'driver')])
		vi.mocked(changeGrant).mockRejectedValue(new Error('role is one of viewer, driver, manager'))
		const wrapper = await section()
		vi.mocked(listGrants).mockResolvedValue([ANNA, CREW])

		await give(wrapper)
		await select(wrapper, 'Role').vm.$emit('update:modelValue', { id: 'manager', label: 'Manager' })
		await button(wrapper, 'Give access').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('Access was not changed: role is one of viewer, driver, manager This was saved already, without your last changes.')
		expect(rows(wrapper)).toEqual(['Anna O\'Brien', 'R&D'])
		expect(wrapper.emitted('granted')).toHaveLength(1)
	})
})
