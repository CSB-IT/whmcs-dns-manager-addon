<?php

namespace DnsManager;

use WHMCS\Database\Capsule;

/** The module's tables. They are only ever created, never dropped. Times are Unix timestamps. */
final class Schema
{
    public const BACKENDS = 'mod_dnsmanager_backends';
    public const ZONES = 'mod_dnsmanager_zones';
    public const SNAPSHOTS = 'mod_dnsmanager_snapshots';
    public const AUDIT = 'mod_dnsmanager_audit';
    public const TEMPLATES = 'mod_dnsmanager_templates';
    public const JOBS = 'mod_dnsmanager_jobs';

    public static function install(): void
    {
        self::create(self::BACKENDS, static function ($table): void {
            $table->increments('id');
            $table->string('name', 100);
            $table->string('type', 32);
            $table->text('config');                    // JSON, encrypted by WHMCS
            $table->text('nameservers');               // JSON list
            $table->boolean('is_default')->default(false);
        });
        self::create(self::ZONES, static function ($table): void {
            $table->increments('id');
            $table->string('zone', 253)->unique();
            $table->unsignedInteger('backend_id');
            $table->string('owner_type', 10);          // Owner::TYPES
            $table->unsignedInteger('owner_id')->default(0);
            $table->unsignedInteger('created_at');
            $table->index(['owner_type', 'owner_id'], 'dnsmanager_owner');
        });
        self::create(self::SNAPSHOTS, static function ($table): void {
            $table->increments('id');
            $table->string('zone', 253)->index();
            $table->unsignedInteger('backend_id');
            $table->string('owner_type', 10);
            $table->unsignedInteger('owner_id')->default(0);
            $table->mediumText('records');             // JSON
            $table->string('reason', 100);
            $table->unsignedInteger('created_at');
            $table->unsignedInteger('expires_at')->index();
        });
        self::create(self::AUDIT, static function ($table): void {
            $table->increments('id');
            $table->string('zone', 253)->index();
            $table->string('action', 32);
            $table->string('source', 64);              // the module or page that asked for the change
            $table->string('actor', 32);               // admin:1, client:2, system
            $table->mediumText('details');             // JSON
            $table->unsignedInteger('created_at')->index();
        });
        self::create(self::TEMPLATES, static function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('product_id')->unique();    // 0: the default template
            $table->text('records');                   // zone file lines, see Templates
        });
        self::create(self::JOBS, static function ($table): void {
            $table->increments('id');
            $table->string('zone', 253)->unique();
            $table->string('owner_type', 10);
            $table->unsignedInteger('owner_id');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('tries')->default(0);
            $table->unsignedInteger('due_at');
            $table->text('error');
        });
    }

    private static function create(string $name, callable $define): void
    {
        $schema = Capsule::schema();
        if ($schema->hasTable($name)) {
            return;
        }
        $schema->create($name, static function ($table) use ($define): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $define($table);
        });
    }
}
