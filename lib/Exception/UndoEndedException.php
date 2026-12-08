<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Exception;

/**
 * A unit change that can no longer be undone, and what ended its undo, so a client can say which
 * (docs/api.md#the-unit-change). The reason stays `not_undoable`.
 */
class UndoEndedException extends RefusedException {
	/** A new row holds a value in one of the vehicle's units. */
	public const ENTRY = 'entry';
	/** A value in one of the vehicle's units changed on a row that was there. */
	public const EDIT = 'edit';
	/** The vehicle's units or tank were edited. */
	public const VEHICLE = 'vehicle';

	/**
	 * @param self::ENTRY|self::EDIT|self::VEHICLE $ended
	 */
	public function __construct(
		string $message,
		public readonly string $ended,
	) {
		parent::__construct($message, 'not_undoable');
	}

	public function answer(): array {
		return parent::answer() + ['ended' => $this->ended];
	}
}
