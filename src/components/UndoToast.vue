<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import { computed, ref, watch } from 'vue'

import { ChangedError, RefusedError, UnitsChangedError } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { formatCount, nameOf } from '../utils/format.js'
import { t } from '../utils/l10n.js'

const store = useVehiclesStore()

/**
 * Why the way back did not work, if it did not. Held here rather than in the store, which reports
 * a refusal to whoever asked for the write and keeps no view of it.
 */
const failure = ref('')
/** An undo in flight. The second click would be checked against a row that is no longer deleted. */
const undoing = ref(false)

// A refusal is about its own row. The next delete is another row and token, so it gets a fresh
// offer: one arriving already refused would strand a restorable row.
watch([() => store.deleted, () => store.struck, () => store.imported, () => store.detached, () => store.saved, () => store.reunited], () => {
	failure.value = ''
})

/** How long a "Saved." with nothing to take back stays: long enough to read on the move. */
const BRIEF = 4000

watch(() => store.saved, (now) => {
	if (now !== null && now.before === null) {
		setTimeout(() => {
			if (store.saved === now) {
				store.forget()
			}
		}, BRIEF)
	}
}, { immediate: true })

const offered = computed(() => store.deleted !== null || store.struck !== null || store.imported !== null || store.detached !== null || store.saved !== null || store.reunited !== null)

// An import that created nothing, and a new Entry, have nothing to take back.
const undoable = computed(() => !(store.imported !== null && store.imported.created.length === 0)
	&& !(store.saved !== null && store.saved.before === null))

const message = computed(() => {
	if (store.saved !== null) {
		return failure.value
			? t('nextfleet', 'The change could not be undone: {reason}', { reason: failure.value })
			: t('nextfleet', 'Saved.')
	}

	// The import's result is this toast (docs/ui.md, "Importing"). Counts as "label: number",
	// because the catalogue has no plurals.
	if (store.imported !== null) {
		if (failure.value) {
			return failure.value
		}
		const { new: fresh, creates, duplicate, unreadable } = store.imported.counts
		// Duplicates the request included were created, not skipped.
		const skipped = fresh + duplicate - creates
		return [
			t('nextfleet', 'Entries imported: {count}.', { count: formatCount(creates) }),
			skipped > 0 ? t('nextfleet', 'Rows already there, skipped: {count}.', { count: formatCount(skipped) }) : '',
			unreadable > 0 ? t('nextfleet', 'Rows not readable: {count}.', { count: formatCount(unreadable) }) : '',
		].filter(Boolean).join(' ')
	}

	if (store.reunited !== null) {
		const name = nameOf(store.byUuid.get(store.reunited.vehicle) ?? { uuid: store.reunited.vehicle })

		return failure.value || t('nextfleet', 'The units of {name} were changed.', { name })
	}

	if (store.deleted !== null) {
		const name = nameOf(store.deleted)

		return failure.value
			? t('nextfleet', '{name} could not be brought back: {reason}', { name, reason: failure.value })
			: t('nextfleet', '{name} was deleted.', { name })
	}

	if (store.detached !== null) {
		return failure.value
			? t('nextfleet', 'The document could not be brought back: {reason}', { reason: failure.value })
			: t('nextfleet', 'The document was removed.')
	}

	// An Entry has no name of its own the way a vehicle has, and its row is gone with it.
	const struck = store.struck
	if (struck?.type === 'reminder') {
		return failure.value
			? t('nextfleet', 'The reminder could not be brought back: {reason}', { reason: failure.value })
			: t('nextfleet', 'The reminder was deleted.')
	}
	if (failure.value) {
		return t('nextfleet', 'The entry could not be brought back: {reason}', { reason: failure.value })
	}
	// Under Logbook Mode a trip is voided rather than deleted (docs/architecture.md#logbook-mode).
	return struck?.type === 'trip' && store.byUuid.get(struck.vehicle)?.logbook_mode === true
		? t('nextfleet', 'The trip was voided.')
		: t('nextfleet', 'The entry was deleted.')
})

/**
 * The way back. A restored vehicle is still the selected one, so its screen returns with it; an
 * Entry's timeline reads itself again off the store.
 */
async function undo() {
	if (undoing.value) {
		return
	}

	undoing.value = true
	failure.value = ''
	try {
		await store.restore()
	} catch (error) {
		// The row moved on since the delete, so the token matches nothing and the row is still
		// deleted. Closing here would claim an undo that did not happen.
		failure.value = error instanceof UnitsChangedError
			? t('nextfleet', 'the units of this vehicle changed since.')
			: error.message
		if (store.reunited !== null) {
			failure.value = error instanceof RefusedError && error.reason === 'not_undoable'
				? unitUndoEnded(error.ended)
				: t('nextfleet', 'The unit change could not be undone: {reason}', { reason: error.message })
		}
		if (store.imported !== null) {
			failure.value = error instanceof ChangedError
				? t('nextfleet', 'This import can no longer be undone as a whole, because some of its entries were deleted since. Delete the rest one by one instead.')
				: t('nextfleet', 'The import could not be undone: {reason}', { reason: error.message })
		}
	} finally {
		undoing.value = false
	}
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
	store.forget()
}
</script>

<template>
	<!-- The region stays in the page and the toast comes and goes inside it: a live region
	     inserted already full is not announced. Polite: the user just asked for the deletion. -->
	<div class="toast-region" role="status" aria-live="polite">
		<div v-if="offered" class="toast">
			<p class="toast__message">
				{{ message }}
			</p>
			<!-- A refused undo is refused for the row's sake and not for the click's, so the same
			     click would be refused the same way: only the way out is left. -->
			<NcButton v-if="!failure && undoable"
				variant="tertiary"
				:disabled="undoing"
				@click="undo">
				{{ t('nextfleet', 'Undo') }}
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
