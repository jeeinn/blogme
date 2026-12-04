<?php

declare(strict_types=1);

namespace Blogme\Tests;

use PHPUnit\Framework\TestCase;

final class AdminThemeI18nTest extends TestCase
{
    private const LOCALES = ['zh-cn', 'zh-tw', 'en-us', 'fr-fr'];

    private const KEYS = [
        'admin_theme_group',
        'admin_theme_auto',
        'admin_theme_light',
        'admin_theme_dark',
    ];

    public function testAllLocalesContainNonEmptyAdminThemeKeys(): void
    {
        $root = dirname(__DIR__);

        foreach (self::LOCALES as $locale) {
            $path = $root . '/resources/locales/' . $locale . '.json';
            self::assertFileExists($path);

            $contents = file_get_contents($path);
            self::assertIsString($contents);

            $data = json_decode($contents, true);
            self::assertIsArray($data, $locale . ' locale JSON must be valid.');

            foreach (self::KEYS as $key) {
                self::assertArrayHasKey($key, $data, $locale . ' is missing key: ' . $key);
                $value = $data[$key];
                self::assertIsString($value, $locale . '.' . $key . ' must be a string.');
                self::assertNotSame('', trim($value), $locale . '.' . $key . ' must not be empty.');
            }
        }
    }
}
