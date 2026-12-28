<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller;

use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\AlreadyCreatedException;
use OCA\NextFleet\Exception\BookingConflictException;
use OCA\NextFleet\Exception\OutageConflictException;
use OCA\NextFleet\Exception\RefusedException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Exception\UnitsChangedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;

/**
 * What the internal controllers of a vehicle and its rows answer alike: the refusals a service
 * throws, as the status each one means, and the token an edit, a delete or an undo is checked
 * against.
 *
 * Wants `$request` (Controller's) and an `IUserSession $session` on the class that uses it.
 */
trait EntryAnswers {
	use RequestValues;
	use SessionUser;

	/**
	 * @param \Closure(): DataResponse $call
	 */
	private function answer(\Closure $call): DataResponse {
		try {
			return $call();
		} catch (AlreadyCreatedException $e) {
			// A retried create: what the first one wrote, as it stands (Service\Entries\Once).
			return new DataResponse($e->answer);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => $this->missing()], Http::STATUS_NOT_FOUND);
		} catch (AccessDeniedException) {
			return new DataResponse(['message' => 'Not yours'], Http::STATUS_FORBIDDEN);
		} catch (BookingConflictException $e) {
			// The booking in the way travels with the refusal, so the sheet names it.
			return new DataResponse(['message' => $e->getMessage(), 'booking' => $e->booking], Http::STATUS_CONFLICT);
		} catch (OutageConflictException $e) {
			return new DataResponse(['message' => $e->getMessage(), 'outage' => $e->outage], Http::STATUS_CONFLICT);
		} catch (UnitsChangedException $e) {
			return new DataResponse(
				['message' => 'The units of the vehicle changed since you read it', 'conflict' => true, 'reason' => $e->reason],
				Http::STATUS_PRECONDITION_FAILED,
			);
		} catch (StaleUpdateException) {
			// `conflict` sets this apart from a failed CSRF check (docs/architecture.md#concurrency).
			return new DataResponse(
				['message' => 'Changed since you read it', 'conflict' => true],
				Http::STATUS_PRECONDITION_FAILED,
			);
		} catch (RefusedException $e) {
			return new DataResponse($e->answer(), Http::STATUS_BAD_REQUEST);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * What a 404 says. A controller whose routes name a record of their own overrides it, so a
	 * record gone elsewhere is not worded as a vehicle gone.
	 */
	private function missing(): string {
		return 'No such vehicle';
	}

	/**
	 * A write checked against the `updated_at` the client read (RequestValues::token()).
	 *
	 * @param \Closure(int): (array<string, mixed>|object) $write given the token
	 */
	private function checked(\Closure $write): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse($write($this->token())));
	}
}
