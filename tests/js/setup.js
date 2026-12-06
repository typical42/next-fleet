/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { config } from '@vue/test-utils'

// The entry sheet's fields by kind render under a shallow mount of the sheet (docs/development.md).
config.global.stubs = {
	...config.global.stubs,
	TripFields: false,
	EnergyFields: false,
	MaintenanceFields: false,
	ExpenseFields: false,
	OdometerFields: false,
}
