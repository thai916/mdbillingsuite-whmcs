<?php
/**
 * MD Billing Suite - small key/value table (feature states, schema versions, heartbeat)
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
final class Kv
{
    const TABLE = 'mod_md_bsuite_kv';
    private static $cache = null;
    private static $exists = null;

    public static function install(): void
    {
        $s = \WHMCS\Database\Capsule::schema();
        if (!$s->hasTable(self::TABLE)) {
            $s->create(self::TABLE, function ($t) {
                $t->engine = 'InnoDB';
                $t->charset = 'utf8mb4';
                $t->collation = 'utf8mb4_unicode_ci';
                $t->string('k', 64)->primary();
                $t->text('v');
                $t->dateTime('updated_at')->nullable();
            });
        }
        self::flush();
    }

    public static function flush(): void
    {
        self::$cache = null;
        self::$exists = null;
    }

    public static function tableExists(): bool
    {
        if (self::$exists === null) {
            try {
                self::$exists = \WHMCS\Database\Capsule::schema()->hasTable(self::TABLE);
            } catch (\Throwable $e) {
                self::$exists = false;
            }
        }
        return self::$exists;
    }

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = array();
            if (self::tableExists()) {
                foreach (\WHMCS\Database\Capsule::table(self::TABLE)->get(array('k', 'v')) as $row) {
                    self::$cache[(string) $row->k] = (string) $row->v;
                }
            }
        }
        return self::$cache;
    }

    public static function get(string $key, string $default = ''): string
    {
        $all = self::all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public static function set(string $key, string $value): void
    {
        $now = date('Y-m-d H:i:s');
        $q = \WHMCS\Database\Capsule::table(self::TABLE);
        if ($q->where('k', $key)->exists()) {
            \WHMCS\Database\Capsule::table(self::TABLE)->where('k', $key)->update(array('v' => $value, 'updated_at' => $now));
        } else {
            \WHMCS\Database\Capsule::table(self::TABLE)->insertOrIgnore(array('k' => $key, 'v' => $value, 'updated_at' => $now));
            \WHMCS\Database\Capsule::table(self::TABLE)->where('k', $key)->update(array('v' => $value, 'updated_at' => $now));
        }
        self::$cache = null;
    }
}