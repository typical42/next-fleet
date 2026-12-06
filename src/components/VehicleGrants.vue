<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import { computed, nextTick, onMounted, ref } from 'vue'

import { addGrant, changeGrant, listGrants, revokeGrant, searchGrantees } from '../services/api.js'
import { may } from '../utils/access.js'
import { ROLES, roleWord } from '../utils/words.js'
import { t } from '../utils/l10n.js'
import { latestSearch } from '../utils/search.js'
import { placeDropdown } from '../utils/dropdown.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/** Whether the sheet around it is mid-save. */
	disabled: { type: Boolean, default: false },
	/**
	 * Whether the vehicle's bookings wait for an answer, as the sheet's choice now says: Take it
	 * now is a driver's to block only then.
	 */
	approval: { type: Boolean, default: false },
})

// `granted`: somebody else has access from now on, which the vehicle screen shows Bookings by.
const emit = defineEmits(['granted', 'revoked'])

/**
 * Only the owner reads or writes access, so for anyone else the section is not there at all. Its
 * heading is the edit sheet's (VehicleSheet.vue).
 */
const owns = computed(() => may(props.vehicle, 'own'))

/**
 * The list as the server last answered, or null while it is unread or could not be read.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Grant[]|null>}
 */
const grants = ref(null)
const { found, search } = latestSearch(searchGrantees)
/** @type {import('vue').Ref<{ id: string }|null>} */
const picked = ref(null)
const writing = ref(false)
const failure = ref('')
/** Why the list is not there; it stands under the sheet's heading, which would otherwise head nothing. */
const unread = ref('')
/**
 * The grant whose removal is asked about, or null. Asked once: a removed person needs the owner to
 * find them and grant again.
 *
 * @type {import('vue').Ref<string|null>}
 */
const asking = ref(null)
/** @type {import('vue').Ref<HTMLElement|null>} */
const root = ref(null)

const roles = computed(() => ROLES.map((id) => ({ id, label: roleWord(id) })))
// A car is lent to be driven; viewing alone is the rarer wish.
const role = ref(roles.value.find((one) => one.id === 'driver'))

/**
 * @param {{ grantee: string, grantee_type: string, display_name: string }} one - a user or a group
 * @return {object} it as the picker shows it. The id carries the type: a group may share its name
 *   with an account. The grantee is the subname: the picker filters on what it shows.
 */
function option(one) {
	return one.grantee_type === 'group'
		? { id: `group:${one.grantee}`, displayName: one.display_name, subname: t('nextfleet', 'Group {group}', { group: one.grantee }), isNoUser: true, grantee: one }
		: { id: `user:${one.grantee}`, displayName: one.display_name, subname: one.grantee, user: one.grantee, grantee: one }
}

const options = computed(() => found.value.map(option))

onMounted(async () => {
	if (!owns.value) {
		return
	}
	try {
		grants.value = await listGrants(props.vehicle.uuid)
	} catch (error) {
		grants.value = null
		unread.value = t('nextfleet', 'The list could not be read: {reason}', { reason: error.message })
	}
})

/**
 * GrantService's refusals a person can run into, by its English words; the rest show as sent.
 *
 * @type {Record<string, () => string>}
 */
const REFUSALS = {
	'grantee is no user you may grant to': () => t('nextfleet', 'You cannot give this account access.'),
	'grantee is no group you may grant to': () => t('nextfleet', 'You cannot give this group access.'),
}

/**
 * One write; the list shown is the one the server answered with, and a refusal leaves it as it was.
 *
 * @param {() => Promise<import('../services/api.types.js').Grant[]>} work - the write
 * @return {Promise<boolean>} whether it went through
 */
async function write(work) {
	writing.value = true
	failure.value = ''
	try {
		grants.value = await work()
		return true
	} catch (error) {
		failure.value = REFUSALS[error.message]?.() ?? t('nextfleet', 'Access was not changed: {reason}', { reason: error.message })
		return false
	} finally {
		writing.value = false
	}
}

/** Grants the pick its role, and clears the pick for the next one. */
async function give() {
	if (await write(() => addGrant(props.vehicle.uuid, picked.value.grantee, role.value.id))) {
		picked.value = null
		found.value = []
		emit('granted')
	}
}

/**
 * @param {import('../services/api.types.js').Grant} grant - the row
 * @param {{ id: string }|null} chosen - the role picked for it
 */
function recast(grant, chosen) {
	if (chosen !== null && chosen.id !== grant.role) {
		write(() => changeGrant(props.vehicle.uuid, grant.uuid, chosen.id))
	}
}

/**
 * @param {import('../services/api.types.js').Grant} grant - the row
 * @param {boolean} allowed - whether its Take it now skips approval
 */
function allow(grant, allowed) {
	write(() => changeGrant(props.vehicle.uuid, grant.uuid, grant.role, allowed))
}

/**
 * Opens or closes the question on one row, and moves focus into it or back to the row's Remove,
 * as LeaveVehicle does: the buttons are swapped out from under the keyboard otherwise.
 *
 * @param {string|null} uuid - the grant asked about, or null to close
 */
async function ask(uuid) {
	const was = asking.value
	asking.value = uuid
	await nextTick()
	const row = root.value?.querySelector(`[data-grant="${uuid ?? was}"]`)
	row?.querySelector(uuid ? '.grants__answers button' : '.grants__remove')?.focus()
}

/** @param {import('../services/api.types.js').Grant} grant - the row */
async function revoke(grant) {
	if (await write(() => revokeGrant(props.vehicle.uuid, grant.uuid))) {
		asking.value = null
		emit('revoked')
	}
}
</script>

<template>
	<div v-if="owns && grants !== null" ref="root" class="grants">
		<NcNoteCard v-if="failure" type="error" :text="failure" />
		<ul v-if="grants.length > 0" class="grants__list">
			<li v-for="grant in grants"
				:key="grant.uuid"
				class="grants__row"
				:data-grant="grant.uuid">
				<div class="grants__who">
					<span class="grants__name">{{ grant.display_name }}</span>
					<span class="grants__type">{{ grant.grantee_type === 'group' ? t('nextfleet', 'Group') : t('nextfleet', 'Account') }}</span>
				</div>
				<NcSelect class="grants__role"
					:model-value="roles.find((one) => one.id === grant.role) ?? null"
					:options="roles"
					:aria-label-combobox="t('nextfleet', 'Role of {name}', { name: grant.display_name })"
					:disabled="disabled || writing"
					:clearable="false"
					label="label"
					:searchable="false"
					:calculate-position="placeDropdown"
					@update:model-value="recast(grant, $event)" />
				<!-- Managers approve their own bookings, and viewers book nothing; hidden, the value stays. -->
				<NcFormBoxSwitch v-if="approval && grant.role === 'driver'"
					class="grants__take-now"
					:model-value="grant.take_now !== false"
					:label="t('nextfleet', '{name} may take it now without approval', { name: grant.display_name })"
					:description="t('nextfleet', 'May take the car at once, without approval, if it is back by midnight.')"
					:disabled="disabled || writing"
					@update:model-value="allow(grant, $event)" />
				<div v-if="asking === grant.uuid" class="grants__ask">
					<p class="grants__question">
						{{ t('nextfleet', '{name} loses access to this vehicle.', { name: grant.display_name }) }}
					</p>
					<div class="grants__answers">
						<NcButton :disabled="writing" @click="ask(null)">
							{{ t('nextfleet', 'Cancel') }}
						</NcButton>
						<NcButton variant="warning" :disabled="disabled || writing" @click="revoke(grant)">
							{{ t('nextfleet', 'Remove access') }}
						</NcButton>
					</div>
				</div>
				<NcButton v-else
					class="grants__remove"
					variant="tertiary"
					:aria-label="t('nextfleet', 'Remove {name}', { name: grant.display_name })"
					:disabled="disabled || writing"
					@click="ask(grant.uuid)">
					{{ t('nextfleet', 'Remove') }}
				</NcButton>
			</li>
		</ul>
		<p v-else class="grants__none">
			{{ t('nextfleet', 'Only you have access to this vehicle.') }}
		</p>
		<div class="grants__add">
			<NcSelectUsers v-model="picked"
				class="grants__whom"
				:options="options"
				:input-label="t('nextfleet', 'Give access to')"
				:disabled="disabled || writing"
				:calculate-position="placeDropdown"
				@search="search" />
			<NcSelect v-model="role"
				class="grants__role"
				:options="roles"
				:input-label="t('nextfleet', 'Role')"
				:disabled="disabled || writing"
				:clearable="false"
				:searchable="false"
				:calculate-position="placeDropdown"
				label="label" />
			<NcButton :disabled="disabled || writing || picked === null" @click="give">
				{{ t('nextfleet', 'Give access') }}
			</NcButton>
		</div>
	</div>
	<NcNoteCard v-else-if="unread" type="error" :text="unread" />
</template>

<style scoped>
.grants {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
}

.grants__list {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
}

/* Name, role and Remove on one line where they fit; on a phone the name takes a line of its own
   and the role keeps Remove beside it. */
.grants__row,
.grants__add {
	display: flex;
	flex-wrap: wrap;
	align-items: end;
	gap: calc(var(--default-grid-baseline) * 2);
}

.grants__who {
	display: grid;
	flex: 1 1 14em;
	min-width: 0;
}

.grants__name {
	overflow-wrap: anywhere;
}

.grants__type,
.grants__none {
	color: var(--color-text-maxcontrast);
}

.grants__whom {
	flex: 1 1 14em;
}

.grants__role {
	flex: 1 1 8em;
}

/* The question and the switch each take the row's full width under the name and role. */
.grants__ask,
.grants__take-now {
	flex: 1 1 100%;
}

.grants__question {
	overflow-wrap: anywhere;
}

.grants__answers {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}

/* NcSelect asks for 260px, which leaves no room for Remove beside it at 320px. Its rule has three
   classes, so this one needs as many to win. */
.grants .grants__row .grants__role {
	min-width: 0;
}
</style>
