<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service;

/**
 * Every class under lib/Service, for the checks that read each service's constants or source.
 * The namespace follows the folder, so a new area needs no entry here.
 */
final class ServiceFiles {
	private const ROOT = __DIR__ . '/../../../lib/Service';

	/** @return array<string, class-string> file => class, by file */
	public static function all(): array {
		$classes = [];
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			$path = (string)$file;
			if (!str_ends_with($path, '.php')) {
				continue;
			}
			$relative = substr($path, strlen(self::ROOT) + 1, -strlen('.php'));
			/** @var class-string $class */
			$class = 'OCA\\NextFleet\\Service\\' . str_replace('/', '\\', $relative);
			$classes[$path] = $class;
		}
		ksort($classes);

		return $classes;
	}
}
