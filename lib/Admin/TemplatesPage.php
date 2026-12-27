<?php

namespace DnsManager\Admin;

use DnsManager\Exception\ValidationException;
use DnsManager\Html;
use DnsManager\Input;
use DnsManager\Templates;
use WHMCS\Database\Capsule;

/** The records new zones start with, see Templates. */
final class TemplatesPage extends Page
{
    public function post(string $action): array
    {
        $templates = new Templates();
        $id = (int) Input::post('product');
        if (!ctype_digit(Input::post('product')) || $id !== Templates::DEFAULT && !Capsule::table('tblproducts')->where('id', $id)->exists()) {
            throw new ValidationException('INVALID_PRODUCT', 'Choose a product', 'product');
        }
        if ($action === 'delete') {
            $templates->delete($id);

            return ['The template was deleted.', ['templates']];
        }
        if ($action === 'save') {
            $templates->save($id, Input::post('records'));

            return ['The template was saved.', ['templates']];
        }

        return parent::post($action);
    }

    public function show(): void
    {
        $all = (new Templates())->all();
        $products = Capsule::table('tblproducts')->orderBy('name')->pluck('name', 'id')->map(Html::decode(...))->all();
        echo self::info('One record per line, as in a zone file: name, optional TTL, type, content. {domain} is the zone, {ip} the address of the service; lines with {ip} are left out when there is no service. SOA and NS records are made by themselves.');

        $new = $products === [] ? [] : array_diff_key($products, $all);
        $this->template(Templates::DEFAULT, 'Default: for domains, and products without a template', $all[Templates::DEFAULT] ?? '');
        foreach (array_diff_key($all, [Templates::DEFAULT => 1]) as $id => $records) {
            $this->template($id, $products[$id] ?? "Product #$id (deleted)", $records);
        }

        echo self::heading('Product with a DNS zone');
        echo self::info('Ordering a product with a template creates a zone for its domain, even if the template is empty.');
        echo $this->form(['templates'], ['action' => 'save'], self::select('product', ['' => 'Choose a product'] + $new, $this->failed('save') ? Input::post('product') : '', 'aria-label="Product"')
            . self::textarea('records', isset($new[(int) Input::post('product')]) ? Input::post('records') : '', 4, 'placeholder="@ MX 10 mail.example.com" aria-label="Records"') . '<br>' . self::submit('Add template'));
    }

    private function template(int $id, string $title, string $records): void
    {
        echo self::heading($title);
        $text = $this->failed('save') && Input::post('product') === (string) $id ? Input::post('records') : $records;
        echo $this->form(['templates'], ['action' => 'save', 'product' => $id], self::textarea('records', $text, max(3, substr_count($text, "\n") + 2), 'placeholder="No records" aria-label="Records"') . '<br>' . self::submit('Save'));
        if ($id !== Templates::DEFAULT) {
            echo $this->form(['templates'], ['action' => 'delete', 'product' => $id], '<br>' . self::submit('Delete template', 'btn-danger btn-sm'), 'Delete the template? The product will not get DNS zones any more.');
        }
    }

    /** Whether the page is shown again because this form was wrong. */
    private function failed(string $action): bool
    {
        return Input::isPost() && Input::post('action') === $action;
    }
}
