<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller\Ocs;

use OCA\NextFleet\Controller\RequestValues;
use OCA\NextFleet\Controller\SessionUser;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\AlreadyCreatedException;
use OCA\NextFleet\Exception\BookingConflictException;
use OCA\NextFleet\Exception\OutageConflictException;
use OCA\NextFleet\Exception\RefusedException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Exception\UnitsChangedException;
use OCA\NextFleet\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;

/**
 * What every OCS controller answers alike: the refusals a service throws, each the status and the
 * body its internal twin answers with (docs/api.md). 403 and 404 are Nextcloud's own OCS
 * exceptions, so the envelope's status says them; the refusals a client acts on keep their body.
 *
 * Wants `$request` (Controller's) and an `IUserSession $session` on the class that uses it.
 *
 * A method names each field its route takes as a `mixed $field = null` parameter, typed in the
 * docblock, so the OpenAPI document can list it - and then hands the service the request whole,
 * as its twin does, since a field left out and a field sent empty differ there. `mixed` and
 * optional, so a wrong or missing field reaches the service's 400 and never a framework error
 * (tests/Unit/OcsRoutesTest.php).
 *
 * @psalm-import-type NextFleetRefusal from ResponseDefinitions
 * @psalm-import-type NextFleetConflict from ResponseDefinitions
 * @psalm-import-type NextFleetBookingConflict from ResponseDefinitions
 * @psalm-import-type NextFleetOutageConflict from ResponseDefinitions
 */
trait OcsAnswers {
	use RequestValues;
	use SessionUser;

	/**
	 * The refusals any route can meet. Split from write()'s so a read's type does not promise a
	 * 409 or a 412 it cannot give; the OpenAPI document is read from these types.
	 *
	 * @template T of DataResponse
	 * @param \Closure(): T $call
	 * @return T|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>
	 * @throws OCSForbiddenException
	 * @throws OCSNotFoundException
	 */
	private function read(\Closure $call): DataResponse {
		try {
			return $call();
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException($this->missing());
		} catch (AccessDeniedException) {
			throw new OCSForbiddenException('Not yours');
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
	 * The refusals any write can meet: read()'s, and a 412 for a token, its own or a row it
	 * follows, that lost the race.
	 *
	 * @template T of DataResponse
	 * @param \Closure(): T $call
	 * @return T|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException
	 * @throws OCSNotFoundException
	 */
	private function write(\Closure $call): DataResponse {
		try {
			return $this->read($call);
		} catch (UnitsChangedException $e) {
			return new DataResponse(['message' => 'The units of the vehicle changed since you read it', 'conflict' => true, 'reason' => $e->reason], Http::STATUS_PRECONDITION_FAILED);
		} catch (StaleUpdateException) {
			// `conflict` sets this apart from a failed CSRF check (docs/architecture.md#concurrency).
			return new DataResponse(['message' => 'Changed since you read it', 'conflict' => true], Http::STATUS_PRECONDITION_FAILED);
		}
	}

	/**
	 * The refusals of a write that can meet a booking in the way, a booking's own or a trip logged
	 * from one: write()'s, and a 409 that names the booking.
	 *
	 * @template T of DataResponse
	 * @param \Closure(): T $call
	 * @return T|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_CONFLICT, NextFleetBookingConflict, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException
	 * @throws OCSNotFoundException
	 */
	private function booked(\Closure $call): DataResponse {
		try {
			return $this->write($call);
		} catch (BookingConflictException $e) {
			// The booking in the way travels with the refusal, so a client can name it.
			return new DataResponse(['message' => $e->getMessage(), 'booking' => $e->booking], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * The refusals of a write that can meet an outage in the way: write()'s, and a 409 that names
	 * the outage.
	 *
	 * @template T of DataResponse
	 * @param \Closure(): T $call
	 * @return T|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_CONFLICT, NextFleetOutageConflict, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException
	 * @throws OCSNotFoundException
	 */
	private function outOfUse(\Closure $call): DataResponse {
		try {
			return $this->write($call);
		} catch (OutageConflictException $e) {
			return new DataResponse(['message' => $e->getMessage(), 'outage' => $e->outage], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * A create's answer: the row under `$status`, or - for a create sent again under the client
	 * uuid of a row it wrote - that row under 200 (Service\Entries\Once). Inside read(), write(),
	 * booked() or outOfUse(), which answer the refusals.
	 *
	 * @template S of Http::STATUS_CREATED|Http::STATUS_OK
	 * @template B of array
	 * @param \Closure(): B $create the row in its wire form
	 * @param S $status what a create is answered with
	 * @return DataResponse<S, B, array{}>|DataResponse<Http::STATUS_OK, B, array{}>
	 */
	private function created(\Closure $create, int $status): DataResponse {
		try {
			return new DataResponse($create(), $status);
		} catch (AlreadyCreatedException $e) {
			// The service's answer, which the closure would have put in wire form the same way.
			/** @var B $body */
			$body = $e->answer instanceof \JsonSerializable ? $e->answer->jsonSerialize() : $e->answer;

			return new DataResponse($body);
		}
	}
}
