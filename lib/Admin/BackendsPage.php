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
        $type = Input::post('type');
        $class = Backends::TYPES[$type] ?? throw new DnsException('Unknown type');
        $old = $id === null ? [] : $this->dns->backends->settings($id)['config'];
        $config = [];
        foreach ($class::fields() as $key => $field) {
            $value = trim(Input::post("config_$key"));
            $config[$key] = match (true) {
                $value !== '' => $value,
                $field['secret'] => $old[$key] ?? '',
                default => $field['default'],
            };
            if ($config[$key] === '') {
                throw new ValidationException('EMPTY_SETTING', "{$field['label']} is missing", $key);
            }
        }
        $nameservers = preg_split('/[\s,]+/', Input::post('nameservers'), -1, PREG_SPLIT_NO_EMPTY);
        if (!$nameservers) {
            throw new ValidationException('NS_REQUIRED', 'Give at least one nameserver', 'nameservers');
        }
        (new $class($config))->check();
        $name = trim(Input::post('name')) ?: $type;
        $this->dns->backends->save($name, $type, $config, $nameservers, $this->dns->backends->ids() === [] || Input::post('default') === '1', $id);

        return ["The DNS server \"$name\" answers, and was saved.", ['backends']];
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
        $this->server(null, ['name' => '', 'type' => array_key_first(Backends::TYPES), 'config' => [], 'nameservers' => [], 'default' => false]);
    }

    /** @param array{name: string, type: string, config: array, nameservers: list<string>, default: bool} $server */
    private function server(?int $id, array $server): void
    {
        // shown again because of an error: with what was entered, except the secrets
        $again = Input::isPost() && Input::post('action') === 'save' && Input::post('id') === (string) $id;
        $value = static fn (string $field, string $saved): string => $again ? Input::post($field) : $saved;
        $unchanged = $id === null ? '' : ' placeholder="unchanged"';
        $rows = ['Name' => self::input('name', $value('name', $server['name']))];
        foreach (Backends::TYPES[$server['type']]::fields() as $key => $field) {
            $rows[$field['label']] = $field['secret']
                ? '<input type="password" name="' . Html::e("config_$key") . '" class="form-control input-inline" autocomplete="new-password"' . $unchanged . '> ' . Html::e($field['help'])
                : self::input("config_$key", $value("config_$key", $server['config'][$key] ?? $field['default']), 'size="40"') . ' ' . Html::e($field['help']);
        }
        $rows['Nameservers'] = self::textarea('nameservers', $value('nameservers', implode("\n", $server['nameservers'])), 3, 'placeholder="ns1.example.com"') . ' One per line, the primary first. For the NS records of new zones.';
        if ($id !== null) {
            $rows['New zones'] = '<label class="checkbox-inline"><input type="checkbox" name="default" value="1"' . ($server['default'] ? ' checked' : '') . '> are created here</label>';
        }

        echo self::heading($id === null ? 'New DNS server' : $server['name']);
        echo $this->form(['backends'], ['action' => 'save', 'id' => $id ?? '', 'type' => $server['type']], self::fields($rows) . self::submit($id === null ? 'Add' : 'Save'));
        if ($id !== null) {
            echo '<br>' . $this->form(['backends'], ['action' => 'test', 'id' => $id], self::submit('Test', 'btn-default btn-sm'));
        }
    }
}
