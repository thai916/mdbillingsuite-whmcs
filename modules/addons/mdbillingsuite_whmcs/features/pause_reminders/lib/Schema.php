<?php
/**
 * MD Pause Reminders - database schema (WHMCS Capsule).
 *
 * Only module-owned, namespaced tables are created. No WHMCS core table is
 * altered and no table is ever dropped by the module.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\PauseReminders;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class Schema
{
    const T_RECORDS = 'mod_md_pause_reminders';
    const T_SERVICES = 'mod_md_pause_reminder_services';
    const T_STATE = 'mod_md_pause_service_state';
    const T_LOGS = 'mod_md_pause_reminder_logs';

    public static function tables(): array
    {
        return array(self::T_RECORDS, self::T_SERVICES, self::T_STATE, self::T_LOGS);
    }

    public static function tablesExist(): bool
    {
        foreach (self::tables() as $table) {
            if (!Capsule::schema()->hasTable($table)) {
                return false;
            }
        }
        return true;
    }

    /** Idempotent: safe to call on activation, upgrade and repeated activation. */
    public static function install(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable(self::T_RECORDS)) {
            $schema->create(self::T_RECORDS, function ($table) {
                /** @var \Illuminate\Database\Schema\Blueprint $table */
                $table->engine = 'InnoDB';
                $table->increments('id');
                $table->unsignedInteger('invoice_id')->unique();
                $table->unsignedInteger('client_id')->index();
                // paused | resumed | completed
                $table->string('status', 16)->default('paused')->index();
                $table->tinyInteger('reminders_paused')->default(0);
                $table->date('original_due_date')->nullable();
                $table->date('resumed_due_date')->nullable();
                $table->text('reason')->nullable();
                $table->dateTime('paused_at')->nullable();
                $table->unsignedInteger('paused_by')->nullable();
                $table->dateTime('resumed_at')->nullable();
                $table->unsignedInteger('resumed_by')->nullable();
                $table->dateTime('completed_at')->nullable();
                $table->string('completed_reason', 32)->nullable();
                // immediate | date | paid | done (after a scheduled release ran)
                $table->string('hosting_release_mode', 16)->nullable();
                $table->date('hosting_release_date')->nullable();
                // sending | sent | failed
                $table->string('email_status', 16)->nullable();
                $table->string('email_error', 255)->nullable();
                $table->dateTime('email_attempted_at')->nullable();
                $table->string('resume_nonce', 64)->nullable();
                $table->tinyInteger('needs_review')->default(0);
                $table->string('review_note', 255)->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
            });
        }

        if (!$schema->hasTable(self::T_SERVICES)) {
            $schema->create(self::T_SERVICES, function ($table) {
                $table->engine = 'InnoDB';
                $table->increments('id');
                $table->unsignedInteger('invoice_id');
                $table->unsignedInteger('service_id');
                // pending | active | released | failed
                $table->string('protection_status', 16)->default('pending');
                $table->dateTime('protected_at')->nullable();
                $table->unsignedInteger('protected_by')->nullable();
                $table->dateTime('released_at')->nullable();
                $table->unsignedInteger('released_by')->nullable();
                $table->string('release_reason', 64)->nullable();
                $table->string('last_error', 255)->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
                $table->unique(array('invoice_id', 'service_id'), 'md_pr_inv_svc');
                $table->index(array('service_id', 'protection_status'), 'md_pr_svc_status');
            });
        }

        if (!$schema->hasTable(self::T_STATE)) {
            $schema->create(self::T_STATE, function ($table) {
                $table->engine = 'InnoDB';
                $table->unsignedInteger('service_id')->primary();
                $table->tinyInteger('original_override_status')->default(0);
                // Stored as text: MySQL strict mode rejects zero dates in DATE columns.
                $table->string('original_override_date', 10)->default('0000-00-00');
                $table->tinyInteger('module_applied_override_status')->default(1);
                $table->string('module_applied_override_date', 10)->default('0000-00-00');
                // applying | protected | restoring | restored | error | conflict
                $table->string('restoration_status', 16)->default('applying')->index();
                $table->text('details')->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
            });
        }

        if (!$schema->hasTable(self::T_LOGS)) {
            $schema->create(self::T_LOGS, function ($table) {
                $table->engine = 'InnoDB';
                $table->increments('id');
                $table->unsignedInteger('invoice_id')->nullable()->index();
                $table->unsignedInteger('service_id')->nullable()->index();
                $table->unsignedInteger('admin_id')->nullable();
                $table->string('action', 40)->index();
                $table->text('details')->nullable();
                $table->dateTime('created_at')->index();
            });
        }
    }

    /**
     * Run schema migrations after a module upgrade. Existing data is preserved.
     * Version 0.1 is the first release, so there is nothing to migrate yet;
     * install() is re-run so that any missing table is created.
     */
    public static function upgrade(string $fromVersion): void
    {
        self::install();
        // Future versions: add `if (version_compare($fromVersion, 'x.y', '<'))` steps here,
        // using Capsule::schema()->hasColumn() before adding columns.
    }
}
