<?php

namespace DnsManager;

use WHMCS\Database\Capsule;

/** Who changed what. */
class Audit
{
    /** Never throws: the change it is about has been made already. */
    public function log(string $zone, string $action, string $source, array $details = []): void
    {
        try {
            Capsule::table(Schema::AUDIT)->insert([
                'zone' => $zone,
                'action' => $action,
                'source' => mb_substr($source, 0, 64),
                'actor' => self::actor(),
                'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'created_at' => time(),
            ]);
        } catch (\Throwable $e) {
            logActivity("DNS Manager: the change \"$action\" of the zone $zone could not be logged: " . $e->getMessage());
        }
    }

    private static function actor(): string
    {
        return match (true) {
            PHP_SAPI === 'cli' => 'system',
            !empty($_SESSION['adminid']) => 'admin:' . (int) $_SESSION['adminid'],
            !empty($_SESSION['uid']) => 'client:' . (int) $_SESSION['uid'],
            default => 'system',
        };
    }
}
