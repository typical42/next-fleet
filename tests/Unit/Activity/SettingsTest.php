<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Activity;

use OCA\NextFleet\Activity\AccessSetting;
use OCA\NextFleet\Activity\BookingSetting;
use OCA\NextFleet\Activity\EntrySetting;
use OCA\NextFleet\Activity\Filter;
use OCA\NextFleet\Activity\Provider;
use OCA\NextFleet\Activity\ReminderSetting;
use OCA\NextFleet\Activity\Setting;
use OCA\NextFleet\Activity\StatusSetting;
use OCA\NextFleet\Tests\Stub\Untranslated;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a reader can choose in the Activity app's settings, and the one filter in its sidebar.
 */
class SettingsTest extends TestCase {
	/** @return array<string, array{class-string<Setting>, string, string}> */
	public static function settings(): array {
		return [
			'bookings' => [BookingSetting::class, 'nextfleet_bookings', 'Bookings'],
			'entries' => [EntrySetting::class, 'nextfleet_entries', 'Entries'],
			'reminders' => [ReminderSetting::class, 'nextfleet_reminders', 'Reminders'],
			'access' => [AccessSetting::class, 'nextfleet_access', 'Access'],
			'status' => [StatusSetting::class, 'nextfleet_status', 'Vehicle status'],
		];
	}

	/**
	 * In the stream always; by mail only if the reader asks; never as a push, which the Booking
	 * Notices already are.
	 *
	 * @param class-string<Setting> $class
	 */
	#[DataProvider('settings')]
	public function testEachTypeShowsInTheStreamAndMailsOnlyOnRequest(string $class, string $type, string $name): void {
		$setting = new $class(new Untranslated());

		$this->assertSame($type, $setting->getIdentifier());
		$this->assertSame($name, $setting->getName());
		$this->assertSame('nextfleet', $setting->getGroupIdentifier());
		$this->assertSame('NextFleet', $setting->getGroupName());
		$this->assertTrue($setting->isDefaultEnabledStream());
		$this->assertFalse($setting->canChangeStream());
		$this->assertTrue($setting->canChangeMail());
		$this->assertFalse($setting->isDefaultEnabledMail());
		$this->assertFalse($setting->canChangeNotification());
		$this->assertFalse($setting->isDefaultEnabledNotification());
	}

	public function testTheFilterShowsEveryType(): void {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('imagePath')->willReturn('/apps/nextfleet/img/app-dark.svg');
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud' . $path);
		$filter = new Filter($urls);

		$this->assertSame('nextfleet', $filter->getIdentifier());
		$this->assertSame('NextFleet', $filter->getName());
		$this->assertSame('https://cloud/apps/nextfleet/img/app-dark.svg', $filter->getIcon());
		$this->assertSame(['nextfleet'], $filter->allowedApps());
		$this->assertSame(
			['nextfleet_bookings', 'nextfleet_entries', 'nextfleet_reminders', 'nextfleet_access', 'nextfleet_status'],
			$filter->filterTypes(['file_changed', 'nextfleet_bookings', 'nextfleet_entries', 'nextfleet_reminders', 'nextfleet_access', 'nextfleet_status']),
		);
	}

	/** The Activity app finds them only through info.xml. */
	public function testInfoXmlRegistersEachOne(): void {
		$info = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');
		$this->assertNotFalse($info);
		$activity = $info->activity;

		$this->assertSame(array_column(self::settings(), 0), array_map('strval', iterator_to_array($activity->settings->setting, false)));
		$this->assertSame([Filter::class], array_map('strval', iterator_to_array($activity->filters->filter, false)));
		$this->assertSame([Provider::class], array_map('strval', iterator_to_array($activity->providers->provider, false)));
	}
}
