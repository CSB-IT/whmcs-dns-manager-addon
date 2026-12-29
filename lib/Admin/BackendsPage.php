<?php

namespace DnsManager\Admin;

use DnsManager\Backends;
use DnsManager\Exception\DnsException;
use DnsManager\Exception\ValidationException;
use DnsManager\Html;
use DnsManager\Input;

/** The DNS servers the zones are on. */
final class BackendsPage extends Page
{
    public function post(string $action): array
    {
        $id = (int) Input::post('id') ?: null;
        if ($action === 'test' && $id !== null) {
            $this->dns->backends->get($id)->check();

            return ['The DNS server answers, and has ' . count($this->dns->backends->get($id)->zones()) . ' zone(s).', ['backends']];
        }
        if ($action !== 'save') {
            return parent::post($action);
        }
        $saved = $id === null ? null : $this->dns->backends->settings($id);
        $type = $saved['type'] ?? Input::post('type');
        $class = Backends::TYPES[$type] ?? throw new DnsException('Unknown type');
        $config = self::postedConfig($class, $saved['config'] ?? []);
        $nameservers = preg_split('/[\s,]+/', Input::post('nameservers'), -1, PREG_SPLIT_NO_EMPTY);
        $backend = new $class($config);
        if ($backend->capabilities()->assignsNameservers) {
            $nameservers = [];
        } elseif (!$nameservers) {
            throw new ValidationException('NS_REQUIRED', 'Give at least one nameserver', 'nameservers');
        }
        $backend->check();
        $lost = $id === null ? [] : array_diff($this->dns->ownership->zonesOn($id), array_column($backend->zones(), 'name'));
        $name = trim(Input::post('name')) ?: $class::label();
        $this->dns->backends->save($name, $type, $config, $nameservers, $this->dns->backends->ids() === [] || Input::post('default') === '1', $id);

        $warning = $lost ? ' But it does not have, or does not show, ' . count($lost) . ' of the zones that WHMCS has there: '
            . implode(', ', array_slice($lost, 0, 5)) . (count($lost) > 5 ? '...' : '') . '. Check the account and the rights.' : '';

        return ["The DNS server \"$name\" answers, and was saved.$warning", ['backends']];
    }

    /**
     * @param class-string<\DnsManager\Backend\Backend> $class
     * @param array<string, string> $old
     * @return array<string, string>
     */
    private static function postedConfig(string $class, array $old): array
    {
        $config = [];
        foreach ($class::fields() as $key => $field) {
            $value = trim(Input::post("config_$key"));
            $config[$key] = match (true) {
                $value !== '' => $value,
                $field['secret'] => $old[$key] ?? '',
                default => $field['default'],
            };
            if ($config[$key] === '' && !($field['optional'] ?? false)) {
                throw new ValidationException('EMPTY_SETTING', "{$field['label']} is missing", $key);
            }
            if (isset($field['options']) && !in_array($config[$key], self::options($field, $old[$key] ?? null), true)) {
                throw new ValidationException('INVALID_SETTING', "{$field['label']} is not one of the choices", $key);
            }
        }

        return $config;
    }

    public function show(): void
    {
        $ids = $this->dns->backends->ids();
        if (!$ids) {
            echo self::info('Set up the DNS server first. Its settings are tested before they are saved.');
        }
        foreach ($ids as $id) {
            $this->server($id, $this->dns->backends->settings($id));
        }
        $type = Input::isPost() && Input::post('id') === '' ? Input::post('type') : Input::get('type');
        $type = isset(Backends::TYPES[$type]) ? $type : array_key_first(Backends::TYPES);
        $this->server(null, ['name' => '', 'type' => $type, 'config' => [], 'nameservers' => [], 'default' => false]);
    }

    /** @param array{name: string, type: string, config: array, nameservers: list<string>, default: bool} $server */
    private function server(?int $id, array $server): void
    {
        // shown again because of an error: with what was entered, except the secrets
        $again = Input::isPost() && Input::post('action') === 'save' && Input::post('id') === (string) $id;
        $value = static fn (string $field, string $saved): string => $again ? Input::post($field) : $saved;
        $unchanged = $id === null ? '' : ' placeholder="unchanged"';
        $class = Backends::TYPES[$server['type']];
        $fields = $class::fields();
        $rows = ['Type' => $id === null ? $this->types($server['type']) : Html::e($class::label()), 'Name' => self::input('name', $value('name', $server['name']))];
        foreach ($fields as $key => $field) {
            $saved = $server['config'][$key] ?? null;
            $shown = $value("config_$key", $saved ?? $field['default']);
            $options = self::options($field, $saved);
            $rows[$field['label']] = match (true) {
                $field['secret'] => '<input type="password" name="' . Html::e("config_$key") . '" class="form-control input-inline" autocomplete="new-password"' . $unchanged . '>',
                (bool) $options => self::select("config_$key", array_combine($options, $options), $shown),
                default => self::input("config_$key", $shown, 'size="40"'),
            } . ' ' . Html::e($field['help']);
        }
        $rows['Nameservers'] = (new $class($server['config'] + array_map(static fn (array $field): string => $field['default'], $fields)))->capabilities()->assignsNameservers
            ? 'The provider picks them, for each zone. The page of a zone shows them.'
            : self::textarea('nameservers', $value('nameservers', implode("\n", $server['nameservers'])), 3, 'placeholder="ns1.example.com"') . ' One per line, the primary first. For the NS records of new zones.';
        if ($id !== null) {
            $rows['New zones'] = '<label class="checkbox-inline"><input type="checkbox" name="default" value="1"' . ($server['default'] ? ' checked' : '') . '> are created here</label>';
        }

        echo self::heading($id === null ? 'New DNS server' : $server['name']);
        echo $this->form(['backends'], ['action' => 'save', 'id' => $id ?? '', 'type' => $server['type']], self::fields($rows) . self::submit($id === null ? 'Add' : 'Save'));
        if ($id !== null) {
            echo '<br>' . $this->form(['backends'], ['action' => 'test', 'id' => $id], self::submit('Test', 'btn-default btn-sm'));
        }
    }

    /**
     * What can be chosen for a setting, none if it is free text. A saved value that is not among
     * the choices stays one, so that saving the form does not change it unnoticed.
     *
     * @return list<string>
     */
    private static function options(array $field, ?string $saved): array
    {
        return isset($field['options']) ? array_values(array_unique([...$field['options'], $saved ?? $field['default']])) : [];
    }

    /** The types a new server can have, as links to the form of each. */
    private function types(string $chosen): string
    {
        $links = [];
        foreach (Backends::TYPES as $type => $class) {
            $links[] = $type === $chosen ? '<strong>' . Html::e($class::label()) . '</strong>' : $this->link($class::label(), 'backends', ['type' => $type]);
        }

        return implode(' | ', $links);
    }
}
