/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { BookingConflictError, ChangedError, ConflictError, ForbiddenError, ImportRefusedError, LockedError, NotFoundError, OfflineError, OutageConflictError, RefusedError, SessionError, TooManyError, UnansweredError, UnitsChangedError } from '../services/api.js'
import { t } from './l10n.js'

/**
 * The words of a failure any screen can meet, by its class (src/services/api.js). The server's
 * messages are English, for a log, so none of them is shown bare. A screen that knows more says it
 * first: the entry sheet names a deleted entry, a sheet offers "Save anyway" on a ConflictError.
 *
 * @param {unknown} error - what the request threw
 * @return {string|null} the words, or null for a refusal only its message names
 */
function known(error) {
	if (error instanceof OfflineError) {
		// Worded by api.js already.
		return error.message
	}
	if (error instanceof SessionError) {
		return t('nextfleet', 'Your session has ended. Reload the page to sign in again.')
	}
	if (error instanceof ForbiddenError) {
		return t('nextfleet', 'Your access to this vehicle does not cover this. It may have changed since the page was loaded.')
	}
	if (error instanceof NotFoundError) {
		return t('nextfleet', 'This is no longer there: it was deleted somewhere else, or your access to it ended.')
	}
	if (error instanceof UnansweredError) {
		return t('nextfleet', 'The server did not answer. Try again in a moment.')
	}
	if (error instanceof UnitsChangedError) {
		return t('nextfleet', 'The units of the vehicle changed meanwhile.')
	}
	if (error instanceof ConflictError || error instanceof ChangedError) {
		return t('nextfleet', 'This was changed somewhere else meanwhile.')
	}
	if (error instanceof TooManyError) {
		return t('nextfleet', 'That was too many requests in a short time. Try again in a minute.')
	}
	if (error instanceof LockedError) {
		return t('nextfleet', 'Somebody is saving this file right now. Try again in a moment.')
	}

	return null
}

/**
 * What a failed request tells the person, for a screen with no words of its own for it.
 * A refusal only its message names (a field the screen should have caught) keeps that message
 * inside a translated sentence. An error the client threw itself, such as a field it could not
 * read, is in the person's words already.
 *
 * @param {unknown} error - what the request threw
 * @return {string} the words to show
 */
export function failureWords(error) {
	const words = known(error)
	if (words !== null) {
		return words
	}
	if (error instanceof RefusedError || error instanceof ImportRefusedError || error instanceof BookingConflictError || error instanceof OutageConflictError) {
		return t('nextfleet', 'The server refused this: {reason}', { reason: error.message })
	}

	return error instanceof Error ? error.message : String(error)
}

/**
 * What a failed write may have left on the server, so a screen knows whether the same click is
 * safe (docs/ui.md#the-entry-sheet-in-detail):
 * - `untaken`: the server took nothing and takes the same request later: the rate limit, a file
 *   being written, and the classes the caller names, as a 412 after it read the token anew.
 * - `unsure`: the answer was lost. A connection can drop after the request went out, and a proxy
 *   can answer for a server that wrote, so the write may have landed.
 * - `refused`: the server wrote nothing and would refuse the same request again.
 *
 * @param {unknown} error - what the write threw
 * @param {Function[]} [untaken] - further error classes that took nothing, for this caller
 * @return {'untaken'|'unsure'|'refused'} which of the three
 */
export function failureKind(error, untaken = []) {
	if (error instanceof OfflineError || error instanceof UnansweredError) {
		return 'unsure'
	}

	return [TooManyError, LockedError, ...untaken].some((kind) => error instanceof kind) ? 'untaken' : 'refused'
}

/**
 * failureWords() for a sentence that frames the reason itself ("The list could not be read:
 * {reason}"), so a refusal only its message names is not framed twice.
 *
 * @param {unknown} error - what the request threw
 * @return {string} the reason to put into the sentence
 */
export function failureReason(error) {
	return known(error) ?? (error instanceof Error ? error.message : String(error))
}
