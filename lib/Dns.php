<?php

namespace DnsManager;

use DnsManager\Backend\DnssecBackend;
use DnsManager\Backend\DnssecStatus;
use DnsManager\Exception\BackendRejected;
use WHMCS\Database\Capsule;

/**
 * The internal API, for other WHMCS modules and hooks:
 *
 *     if (class_exists(\DnsManager\Dns::class) && Dns::available()) {
 *         $zone = Dns::zones()->findFor('mail.example.com');
 *         if ($zone !== null) {
 *             Dns::records($zone)->ensure([Record::txt('_dmarc.example.com', 'v=DMARC1; p=none')], 'mymodule');
 *         }
 *     }
 *
 * Everything that goes wrong is an exception below DnsManager\Exception\DnsException.
 */
final class Dns
{
    private static ?self $instance = null;

    public readonly Zones $zones;
    public readonly Snapshots $snapshots;

    public function __construct(
        public readonly Backends $backends = new Backends(),
        public readonly Settings $settings = new Settings(),
        public readonly Ownership $ownership = new Ownership(),
        public readonly Lock $lock = new Lock(),
        public readonly Audit $audit = new Audit(),
    ) {
        $this->snapshots = new Snapshots($settings, $ownership);
        $this->zones = new Zones($backends, $ownership, $this->snapshots, $settings, $lock, $audit);
    }

    /** Whether the module is set up. Says nothing about the backend being reachable. */
    public static function available(): bool
    {
        try {
            return Capsule::schema()->hasTable(Schema::BACKENDS) && self::instance()->backends->ids() !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    public static function zones(): Zones
    {
        return self::instance()->zones;
    }

    public static function records(Zone $zone): Records
    {
        $dns = self::instance();

        return new Records($zone, $dns->backends->get($zone->backendId), $dns->lock, $dns->audit);
    }

    public static function ownership(): Ownership
    {
        return self::instance()->ownership;
    }

    public static function snapshots(): Snapshots
    {
        return self::instance()->snapshots;
    }

    public static function dnssec(Zone $zone): DnssecStatus
    {
        $backend = self::instance()->backends->get($zone->backendId);

        return $backend instanceof DnssecBackend ? $backend->dnssec($zone->remote) : new DnssecStatus(false);
    }

    public static function enableDnssec(Zone $zone, string $source): DnssecStatus
    {
        $dns = self::instance();

        return $dns->lock->zone($zone->name, static function () use ($dns, $zone, $source): DnssecStatus {
            $status = self::signer($zone)->enableDnssec($zone->remote);
            $dns->audit->log($zone->name, 'DNSSEC enabled', $source, ['ds' => $status->ds]);

            return $status;
        });
    }

    public static function disableDnssec(Zone $zone, string $source): void
    {
        $dns = self::instance();
        $dns->lock->zone($zone->name, static function () use ($dns, $zone, $source): void {
            self::signer($zone)->disableDnssec($zone->remote);
            $dns->audit->log($zone->name, 'DNSSEC disabled', $source);
        });
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** For the tests, and after the settings were changed (null: read them again). */
    public static function use(?self $instance): void
    {
        self::$instance = $instance;
    }

    private static function signer(Zone $zone): DnssecBackend
    {
        $backend = self::instance()->backends->get($zone->backendId);

        return $backend instanceof DnssecBackend ? $backend : throw new BackendRejected('This DNS backend cannot sign zones');
    }
}
