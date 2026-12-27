<?php

namespace DnsManager;

use DnsManager\Exception\BackendUnavailable;
use WHMCS\Database\Capsule;

/**
 * One writer per zone at a time: a change reads a record set, and writes it back whole. The database
 * releases the lock if the process dies.
 */
class Lock
{
    private const WAIT_SECONDS = 10;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function zone(string $zone, callable $work): mixed
    {
        $done = $this->hold('zone ' . $zone, self::WAIT_SECONDS, $work)
            ?? throw new BackendUnavailable("Another change of the zone $zone is still running");

        return $done[0];
    }

    /** Runs a job unless another process is at it already. */
    public function job(string $job, callable $work): void
    {
        $this->hold('job ' . $job, 0, $work);
    }

    /** @return array{0: mixed}|null the result of $work, or null when the lock was not free */
    private function hold(string $subject, int $wait, callable $work): ?array
    {
        // lock names are server-wide and at most 64 characters: the database is part of the hash
        $connection = Capsule::connection();
        $name = 'dnsmanager:' . substr(hash('sha256', $connection->getDatabaseName() . "\0" . $subject), 0, 40);
        $got = $connection->selectOne('SELECT GET_LOCK(?, ?) AS got', [$name, $wait], false);
        if ((int) ($got->got ?? 0) !== 1) {
            return null;
        }
        try {
            return [$work()];
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name], false);
        }
    }
}
