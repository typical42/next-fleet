<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import { computed, ref, watch } from 'vue'

import { ChangedError, ConflictError, RefusedError, UnitsChangedError } from '../services/api.js'
import { UnsettledUndoError, useVehiclesStore } from '../store/index.js'
import { formatCount } from '../utils/numbers.js'
import { nameOf } from '../utils/words.js'
import { t } from '../utils/l10n.js'
import { failureKind, failureReason } from '../utils/failures.js'
import { outageRefusal } from '../utils/status.js'

const store = useVehiclesStore()

/**
 * Why the way back did not work, if it did not. Held here rather than in the store, which reports
 * a refusal to whoever asked for the write and keeps no view of it.
 */
const failure = ref('')
/**
 * The failure was the click's and not the row's, or its answer was lost and the store could not
 * see the undo made: the same click may go through, and the store reads before it sends again.
 */
const retry = ref(false)
/**
 * The offer whose undo is in flight. A second click would be checked against a row that is no
 * longer deleted. An offer that came meanwhile is another row, so its click goes through.
 *
 * @type {import('vue').Ref<import('../store/index.js').Offer|null>}
 */
const undoing = ref(null)

/**
 * Why *Back to Ready* did not work, and on which outage. A sentence of its own, beside whatever the
 * offer says and whichever vehicle the button is for by now.
 *
 * @type {import('vue').Ref<{words: string, outage: string|undefined}|null>}
 */
const readyFailure = ref(null)
const readying = ref(false)

// A refusal is about its own row. The next delete is another row and token, so it gets a fresh
// offer: one arriving already refused would strand a restorable row.
watch(() => store.offer, (now) => {
	failure.value = ''
	retry.value = false
	if (now !== null) {
		readyFailure.value = null
	}
})

/** How long a "Saved." with nothing to take back stays: long enough to read on the move. */
const BRIEF = 4000

/** The "Saved." that may leave on its own: nothing beside it waits for an answer. */
const brief = computed(() => (store.offer?.kind === 'save' && store.offer.before === null
	&& store.ready === null && readyFailure.value === null && !readying.value
	? store.offer
	: null))
watch(brief, (now, before, onCleanup) => {
	if (now !== null) {
		const leaving = setTimeout(() => store.forget(), BRIEF)
		onCleanup(() => clearTimeout(leaving))
	}
}, { immediate: true })

const offered = computed(() => store.offer !== null || store.ready !== null || readyFailure.value !== null)

/** What the toast says of the vehicle out of use, after the offer's own words. */
const readyWords = computed(() => {
	const failed = readyFailure.value
	const waiting = store.ready !== null && store.ready.status?.outage !== failed?.outage
		? t('nextfleet', '{name} is still out of use.', { name: nameOf(store.ready) })
		: ''

	return [failed?.words, waiting].filter(Boolean).join(' ')
})

// An import that created nothing, and a new Entry, have nothing to take back.
const undoable = computed(() => store.offer !== null
	&& !(store.offer.kind === 'import' && store.offer.created.length === 0)
	&& !(store.offer.kind === 'save' && store.offer.before === null))

/** The words for UnsettledUndoError: a whole sentence, not a reason. */
const UNSETTLED = t('nextfleet', 'The change may have been undone already, or the entry was changed somewhere else meanwhile. The timeline shows it as it is now.')

const message = computed(() => {
	const offer = store.offer
	switch (offer?.kind) {
	case 'save':
		if (failure.value === UNSETTLED) {
			return UNSETTLED
		}
		return failure.value
			? t('nextfleet', 'The change could not be undone: {reason}', { reason: failure.value })
			: t('nextfleet', 'Saved.')

	// The import's result is this toast (docs/ui.md#importing). Counts as "label: number",
	// because the catalogue has no plurals.
	case 'import': {
		if (failure.value) {
			return failure.value
		}
		const { new: fresh, creates, duplicate, unreadable } = offer.counts
		// Duplicates the request included were created, not skipped.
		const skipped = fresh + duplicate - creates
		return [
			t('nextfleet', 'Entries imported: {count}.', { count: formatCount(creates) }),
			skipped > 0 ? t('nextfleet', 'Rows already there, skipped: {count}.', { count: formatCount(skipped) }) : '',
			unreadable > 0 ? t('nextfleet', 'Rows not readable: {count}.', { count: formatCount(unreadable) }) : '',
		].filter(Boolean).join(' ')
	}

	case 'units': {
		const name = nameOf(store.byUuid.get(offer.vehicle) ?? { uuid: offer.vehicle })

		return failure.value || t('nextfleet', 'The units of {name} were changed.', { name })
	}

	case 'vehicle': {
		const name = nameOf(offer.deleted)

		return failure.value
			? t('nextfleet', '{name} could not be brought back: {reason}', { name, reason: failure.value })
			: t('nextfleet', '{name} was deleted.', { name })
	}

	case 'paper':
		return failure.value
			? t('nextfleet', 'The document could not be brought back: {reason}', { reason: failure.value })
			: t('nextfleet', 'The document was removed.')

	case 'outage':
		return failure.value
			? t('nextfleet', 'The status could not be brought back: {reason}', { reason: failure.value })
			: t('nextfleet', 'The status was deleted.')

	case 'entry':
		return entryMessage(offer)

	default:
		return ''
	}
})

/**
 * An Entry has no name of its own the way a vehicle has, and its row is gone with it.
 *
 * @param {{vehicle: string, type: import('../services/api.types.js').Written}} offer - the deleted Entry's offer
 * @return {string} the toast's words
 */
function entryMessage(offer) {
	if (offer.type === 'reminder') {
		return failure.value
			? t('nextfleet', 'The reminder could not be brought back: {reason}', { reason: failure.value })
			: t('nextfleet', 'The reminder was deleted.')
	}
	if (failure.value) {
		return t('nextfleet', 'The entry could not be brought back: {reason}', { reason: failure.value })
	}
	// Under Logbook Mode a trip is voided rather than deleted (docs/architecture.md#logbook-mode).
	return offer.type === 'trip' && store.byUuid.get(offer.vehicle)?.logbook_mode === true
		? t('nextfleet', 'The trip was voided.')
		: t('nextfleet', 'The entry was deleted.')
}

/**
 * The way back. A restored vehicle is still the selected one, so its screen returns with it; an
 * Entry's timeline reads itself again off the store.
 */
async function undo() {
	const taken = store.offer
	if (undoing.value === taken) {
		return
	}

	undoing.value = taken
	failure.value = ''
	retry.value = false
	try {
		await store.undo()
	} catch (error) {
		// A newer offer took the toast meanwhile. The refusal is not about it, and the one it is
		// about is no longer shown.
		if (store.offer !== taken) {
			return
		}
		// Closing here would claim an undo that did not happen. A lost answer that landed the
		// store counted as done already.
		failure.value = error instanceof UnitsChangedError
			? t('nextfleet', 'the units of this vehicle changed since.')
			: failureReason(error)
		// A 412 on a unit change came after the store read the vehicle again, so the same click
		// carries its token now. An import's undo names its entries and no token: a write that
		// raced it is no reason to stop.
		const tokenless = taken?.kind === 'units' || taken?.kind === 'import'
		retry.value = failureKind(error, tokenless ? [ConflictError] : []) !== 'refused'
		if (taken?.kind === 'units') {
			failure.value = unitUndoRefused(error)
		}
		if (taken?.kind === 'import') {
			failure.value = importUndoRefused(error)
		}
		if (taken?.kind === 'outage') {
			failure.value = outageRefusal(error) ?? failure.value
		}
		if (error instanceof UnsettledUndoError) {
			failure.value = UNSETTLED
		}
	} finally {
		if (undoing.value === taken) {
			undoing.value = null
		}
	}
}

/** Ends the outage the new record may have been for. */
async function backToReady() {
	const vehicle = store.ready
	if (vehicle === null || readying.value) {
		return
	}

	readying.value = true
	readyFailure.value = null
	try {
		await store.backToReady()
	} catch (error) {
		const name = nameOf(vehicle)
		// A vehicle read with another status, or this one changed: whatever failed, the news is that
		// somebody else was first. Without such a read the page is no newer than the click.
		const held = store.byUuid.get(vehicle.uuid)
		const changed = held !== undefined
			&& (held.status?.outage !== vehicle.status?.outage || held.status?.updated_at !== vehicle.status?.updated_at)
		const words = changed
			? t('nextfleet', 'The status of {name} was changed somewhere else meanwhile. The vehicle page shows it as it is now.', { name })
			: t('nextfleet', '{name} could not be set to Ready: {reason}', { name, reason: outageRefusal(error) ?? failureReason(error) })
		readyFailure.value = { words, outage: vehicle.status?.outage }
	} finally {
		readying.value = false
	}
}

/**
 * @param {unknown} error - what the undo of a unit change was refused with
 * @return {string} the toast's words
 */
function unitUndoRefused(error) {
	if (error instanceof RefusedError && error.reason === 'not_undoable') {
		return unitUndoEnded(error.ended)
	}
	if (error instanceof ConflictError) {
		return t('nextfleet', 'The unit change could not be undone: the vehicle was changed somewhere else meanwhile. Try again.')
	}

	return t('nextfleet', 'The unit change could not be undone: {reason}', { reason: failureReason(error) })
}

/**
 * @param {unknown} error - what the undo of an import was refused with
 * @return {string} the toast's words
 */
function importUndoRefused(error) {
	if (error instanceof ChangedError) {
		return t('nextfleet', 'This import can no longer be undone as a whole, because some of its entries were deleted since. Delete the rest one by one instead.')
	}
	if (error instanceof ConflictError) {
		return t('nextfleet', 'The import could not be undone: another write to this vehicle came at the same moment. Nothing was deleted. Try again.')
	}

	return t('nextfleet', 'The import could not be undone: {reason}', { reason: failureReason(error) })
}

/**
 * Why a unit change can no longer be undone, by what the server says ended it.
 *
 * @param {'entry'|'edit'|'vehicle'|null} ended - RefusedError's `ended`
 * @return {string} the toast's words
 */
function unitUndoEnded(ended) {
	switch (ended) {
	case 'entry':
		return t('nextfleet', 'The unit change can no longer be undone: a new entry holds a value in the new units. Change the units again instead.')
	case 'edit':
		return t('nextfleet', 'The unit change can no longer be undone: a value in the new units was changed after it. Change the units again instead.')
	case 'vehicle':
		return t('nextfleet', 'The unit change can no longer be undone: the units or the tank size of the vehicle were changed after it. Change the units again instead.')
	default:
		return t('nextfleet', 'The unit change can no longer be undone. Change the units again instead.')
	}
}

/** The answer that takes nothing back. */
function dismiss() {
	failure.value = ''
	retry.value = false
	readyFailure.value = null
	store.forget()
}
</script>

<template>
	<!-- The region stays in the page and the toast comes and goes inside it: a live region
	     inserted already full is not announced. Polite: the user just asked for the deletion. -->
	<div class="toast-region" role="status" aria-live="polite">
		<div v-if="offered" class="toast">
			<p class="toast__message">
				{{ [message, readyWords].filter(Boolean).join(' ') }}
			</p>
			<!-- A refused undo is mostly refused for the row's sake and not for the click's, so the
			     same click would be refused the same way: only the way out is left. `retry` marks
			     a failure that took nothing or whose answer was lost (see undo()). -->
			<NcButton v-if="(!failure || retry) && undoable"
				variant="tertiary"
				:disabled="undoing === store.offer"
				@click="undo">
				{{ t('nextfleet', 'Undo') }}
			</NcButton>
			<NcButton v-if="store.ready"
				variant="tertiary"
				:disabled="readying"
				@click="backToReady">
				{{ t('nextfleet', 'Back to Ready') }}
			</NcButton>
			<NcButton variant="tertiary" @click="dismiss">
				{{ t('nextfleet', 'Dismiss') }}
			</NcButton>
		</div>
	</div>
</template>

<style scoped>
/* Out of the flow, so the app shell never lays it out; in the page, so it can announce. */
.toast-region {
	position: absolute;
}

/*
 * No timer on an offer: the undo token is untimed (docs/architecture.md#concurrency), and a way
 * back that leaves on a clock is a time limit on it. A "Saved." with no token leaves (BRIEF).
 */
.toast {
	position: fixed;
	z-index: 10000;
	inset-block-end: calc(var(--default-grid-baseline) * 4);
	inset-inline: calc(var(--default-grid-baseline) * 2);
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: center;
	gap: calc(var(--default-grid-baseline) * 2);
	max-width: 40em;
	margin-inline: auto;
	padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-element, var(--border-radius-large));
	background-color: var(--color-main-background);
	box-shadow: 0 0 10px var(--color-box-shadow);
}

.toast__message {
	/* Takes the row on a phone and shares it when there is room, so both buttons stay reachable at
	   320 px without cutting the text. */
	flex: 1 1 12em;
}
</style>
