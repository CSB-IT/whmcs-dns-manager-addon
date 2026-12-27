<?php

namespace DnsManager;

use DnsManager\Backend\Backend;
use DnsManager\Backend\Cloudflare;
use DnsManager\Backend\PowerDns;
use DnsManager\Backend\Route53;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\DnsException;
use WHMCS\Database\Capsule;

/** The configured backends. */
class Backends
{
    /** A new backend is a class and a line here. */
    public const TYPES = ['powerdns' => PowerDns::class, 'route53' => Route53::class, 'cloudflare' => Cloudflare::class];

    /** @var array<int, Backend> */
    private array $open = [];

    /** @return list<int> the default one first */
    public function ids(): array
    {
        return Capsule::table(Schema::BACKENDS)->orderByDesc('is_default')->orderBy('id')->pluck('id')
            ->map(static fn ($id): int => (int) $id)->all();
    }

    public function defaultId(): int
    {
        return $this->ids()[0] ?? throw new BackendUnavailable('No DNS backend is set up');
    }

    public function get(int $id): Backend
    {
        return $this->open[$id] ??= $this->open($this->row($id));
    }

    /** @return list<string> the nameservers new zones of the backend get, the primary first; none if the provider picks them */
    public function nameservers(int $id): array
    {
        return json_decode((string) $this->row($id)->nameservers, true) ?: [];
    }

    /**
     * Adds a backend, or changes the one with this id.
     *
     * @param array<string, string> $config
     * @param string[] $nameservers
     */
    public function save(string $name, string $type, array $config, array $nameservers, bool $default = false, ?int $id = null): int
    {
        if (!isset(self::TYPES[$type])) {
            throw new DnsException("Unknown backend type \"$type\"");
        }
        $values = [
            'name' => $name,
            'type' => $type,
            'config' => encrypt(json_encode($config, JSON_THROW_ON_ERROR)),
            'nameservers' => json_encode(array_values(array_map(Name::host(...), $nameservers)), JSON_THROW_ON_ERROR),
        ];
        if ($id === null) {
            $id = (int) Capsule::table(Schema::BACKENDS)->insertGetId($values);
        } else {
            $this->row($id);
            Capsule::table(Schema::BACKENDS)->where('id', $id)->update($values);
        }
        if ($default) {
            Capsule::table(Schema::BACKENDS)->update(['is_default' => Capsule::raw('CASE WHEN id = ' . $id . ' THEN 1 ELSE 0 END')]);
        }
        unset($this->open[$id]);

        return $id;
    }

    /** @return array{name: string, type: string, config: array<string, string>, nameservers: list<string>, default: bool} */
    public function settings(int $id): array
    {
        $row = $this->row($id);

        return ['name' => $row->name, 'type' => $row->type, 'config' => self::config($row), 'nameservers' => $this->nameservers($id), 'default' => (bool) $row->is_default];
    }

    private function open(object $row): Backend
    {
        $class = self::TYPES[$row->type] ?? throw new BackendUnavailable("Unknown backend type \"{$row->type}\"");

        return new $class(self::config($row));
    }

    /** @return array<string, string> */
    private static function config(object $row): array
    {
        $config = json_decode((string) decrypt($row->config), true);
        if (!is_array($config)) {
            throw new BackendUnavailable("The settings of the DNS backend \"{$row->name}\" cannot be decrypted");
        }

        return $config;
    }

    private function row(int $id): object
    {
        return Capsule::table(Schema::BACKENDS)->where('id', $id)->first()
            ?? throw new BackendUnavailable("There is no DNS backend #$id");
    }
}
