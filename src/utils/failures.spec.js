/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { BookingConflictError, ChangedError, ConflictError, ForbiddenError, ImportRefusedError, LockedError, NotFoundError, OfflineError, OutageConflictError, RefusedError, SessionError, TooManyError, UnansweredError, UnitsChangedError } from '../services/api.js'
import { failureKind, failureReason, failureWords } from './failures.js'

describe('failureWords', () => {
	/** The server's English is for a log; the person reads words of the app's own. */
	it.each([
		['a session that ended', new SessionError('CSRF check failed'), 'Your session has ended. Reload the page to sign in again.'],
		['a role taken away', new ForbiddenError('Not yours'), 'Your access to this vehicle does not cover this. It may have changed since the page was loaded.'],
		['a record gone', new NotFoundError('No such vehicle or trip'), 'This is no longer there: it was deleted somewhere else, or your access to it ended.'],
		['a lost answer', new UnansweredError('The server answered 502'), 'The server did not answer. Try again in a moment.'],
		['a row moved on', new ConflictError('Changed since you read it'), 'This was changed somewhere else meanwhile.'],
		['units changed', new UnitsChangedError('The units of the vehicle changed since you read it'), 'The units of the vehicle changed meanwhile.'],
		['a file changed', new ChangedError('The file changed since the preview'), 'This was changed somewhere else meanwhile.'],
		['too many calls', new TooManyError('The server answered 429'), 'That was too many requests in a short time. Try again in a minute.'],
		['a file being written', new LockedError('Locked'), 'Somebody is saving this file right now. Try again in a moment.'],
	])('words %s', (_, error, words) => {
		expect(failureWords(error)).toBe(words)
	})

	it('keeps the words of a lost connection, which are the person\'s already', () => {
		expect(failureWords(new OfflineError('Kein Netz'))).toBe('Kein Netz')
	})

	/** A field the screen should have caught: only the server's message names it. */
	it('frames a refusal without words of its own', () => {
		expect(failureWords(new RefusedError('plate is too long', ''))).toBe('The server refused this: plate is too long')
		expect(failureWords(new ImportRefusedError('binary', 'binary', null))).toBe('The server refused this: binary')
		expect(failureWords(new BookingConflictError('booked', /** @type {any} */ ({})))).toBe('The server refused this: booked')
		expect(failureWords(new OutageConflictError('in the way', /** @type {any} */ ({})))).toBe('The server refused this: in the way')
	})

	/** A field the sheet could not read throws the person's words. */
	it('keeps the message of an error the client made', () => {
		expect(failureWords(new Error('Der Kilometerstand ist keine Zahl.'))).toBe('Der Kilometerstand ist keine Zahl.')
	})
})

describe('failureKind', () => {
	/**
	 * A lost connection may have dropped after the request went out, and a proxy may answer for a
	 * server that wrote: neither proves the write was not made (docs/ui.md#the-entry-sheet-in-detail).
	 */
	it.each([
		['a lost connection', new OfflineError('No connection'), 'unsure'],
		['a lost answer', new UnansweredError('The server answered 502'), 'unsure'],
		['the rate limit', new TooManyError('The server answered 429'), 'untaken'],
		['a file being written', new LockedError('Locked'), 'untaken'],
		['a row moved on', new ConflictError('Changed since you read it'), 'refused'],
		['a role taken away', new ForbiddenError('Not yours'), 'refused'],
		['a named refusal', new RefusedError('later', 'not_undoable'), 'refused'],
		['an error of the client', new Error('Der Kilometerstand ist keine Zahl.'), 'refused'],
	])('reads %s', (_, error, kind) => {
		expect(failureKind(error)).toBe(kind)
	})

	/** A refusal of the token alone, where the caller read the token anew. */
	it('counts what the caller names as not taken', () => {
		expect(failureKind(new ConflictError('Changed since you read it'), [ConflictError])).toBe('untaken')
		expect(failureKind(new ChangedError('Changed'), [ConflictError])).toBe('refused')
	})
})

describe('failureReason', () => {
	/** For a sentence that frames it already ("The list could not be read: {reason}"). */
	it('gives the words of a known failure, and the bare message of the rest', () => {
		expect(failureReason(new ForbiddenError('Not yours'))).toBe('Your access to this vehicle does not cover this. It may have changed since the page was loaded.')
		expect(failureReason(new RefusedError('plate is too long', ''))).toBe('plate is too long')
		expect(failureReason('down')).toBe('down')
	})
})
