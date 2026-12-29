<?php

namespace DnsManager\Admin;

use DnsManager\Backend\Capabilities;
use DnsManager\Dns;
use DnsManager\Exception\DnsException;
use DnsManager\Exception\ValidationException;
use DnsManager\Html;
use DnsManager\Input;
use DnsManager\Lang;
use DnsManager\Record;
use DnsManager\RecordForm;
use DnsManager\Zone;

/** The records of a zone as one form: any number of them is changed, added and deleted with one save. */
final class RecordEditor
{
    private const FIELDS = ['name', 'type', 'priority', 'content', 'ttl'];

    // form fields
    private const EDITED = 'records';
    private const ADDED = 'new';
    private const REMOVED = 'remove';
    private const END = 'complete';

    /** @var array<string, array> RecordForm::rows() by record id */
    private readonly array $rows;

    private readonly Lang $lang;

    public function __construct(private readonly Zone $zone, private readonly Capabilities $backend, private readonly int $defaultTtl)
    {
        $this->rows = array_column(RecordForm::rows(Dns::records($zone)->all(), $zone->name, $backend), null, 'id');
        $this->lang = new Lang(Lang::FALLBACK);
    }

    /** Writes what was posted, all of it or nothing, and says what was done. */
    public function save(string $source): string
    {
        // PHP drops the fields above max_input_vars without a word
        if (Input::post(self::END) !== '1') {
            throw new DnsException('These are too many changes at once for this server (max_input_vars of PHP). Nothing was changed. Save in smaller parts, or import a zone file.');
        }
        $removed = Input::postList(self::REMOVED);
        $edited = array_filter(
            Input::postRows(self::EDITED, self::FIELDS),
            fn (array $input, string $id): bool => !in_array($id, $removed, true) && $this->differs($id, $input),
            ARRAY_FILTER_USE_BOTH
        );
        $edited = array_map($this->read(...), $edited);
        $added = array_map($this->read(...), $this->postedNew());
        if (!$edited && !$added && !$removed) {
            return 'There was nothing to save.';
        }
        Dns::records($this->zone)->change($edited, $removed, $added, $source);

        return 'Saved: ' . count($edited) . ' changed, ' . count($added) . ' added, ' . count($removed) . ' deleted.';
    }

    /** @param bool $again after an error: with what was entered */
    public function html(bool $again): string
    {
        $posted = $again ? Input::postRows(self::EDITED, self::FIELDS) : [];
        $removed = $again ? Input::postList(self::REMOVED) : [];
        $body = '';
        foreach ($this->rows as $id => $row) {
            $body .= $row['editable'] ? $this->row($id, $posted[$id] ?? $row, $row, in_array($id, $removed, true)) : self::fixedRow($row);
        }
        foreach ($again ? array_values($this->postedNew()) : [] as $number => $input) {
            $body .= $this->newRow((string) $number, $input);
        }

        return '<table class="datatable dnsmanager-records" width="100%"><thead><tr><th width="22%">Name</th><th width="100">Type</th><th>Content</th><th width="130">TTL</th>'
            . '<th width="80"><label><input type="checkbox" data-all> Delete</label></th></tr></thead><tbody>' . $body . '</tbody></table>'
            . '<template>' . $this->newRow('NUMBER', RecordForm::blank($this->defaultTtl)) . '</template>'
            . '<p style="margin-top:10px"><button type="button" class="btn btn-default" data-add>Add record</button> '
            . '<span class="text-muted">@ is the zone itself. Records of the same name and type share one TTL.</span></p>'
            . '<div class="dnsmanager-save"><span data-count></span> <button type="submit" class="btn btn-success">Save Changes</button> '
            . '<a class="btn btn-default" data-cancel href="">Cancel</a></div>'
            . '<input type="hidden" name="' . self::END . '" value="1">' . self::script();
    }

    /** @return array<string, array<string, string>> the new rows in which something was entered */
    private function postedNew(): array
    {
        return array_filter(Input::postRows(self::ADDED, self::FIELDS), static fn (array $input): bool => trim($input['name'] . $input['content']) !== '');
    }

    private function differs(string $id, array $input): bool
    {
        // a record that is gone counts as changed, and is refused later
        return array_diff_assoc($input, $this->rows[$id] ?? []) !== [];
    }

    private function read(array $input): Record
    {
        try {
            return RecordForm::read($this->zone->name, $input);
        } catch (ValidationException $e) {
            throw new ValidationException($e->reason, "{$input['type']} record \"" . (trim($input['name']) ?: '@') . "\": {$e->getMessage()}", $e->field);
        }
    }

    /**
     * @param array<string, string> $shown
     * @param array<string, string> $saved what the zone has
     */
    private function row(string $id, array $shown, array $saved, bool $removed): string
    {
        return '<tr>' . $this->cells(self::EDITED . "[$id]", $shown, $saved)
            . '<td align="center"><input type="checkbox" name="' . self::REMOVED . '[]" value="' . Html::e($id) . '" aria-label="Delete"' . ($removed ? ' checked' : '') . '></td></tr>';
    }

    private function newRow(string $number, array $shown): string
    {
        return '<tr data-new>' . $this->cells(self::ADDED . "[$number]", $shown, null)
            . '<td align="center"><button type="button" class="btn btn-default btn-sm" data-drop aria-label="Remove this new row">&times;</button></td></tr>';
    }

    private static function fixedRow(array $row): string
    {
        return '<tr><td class="break">' . Html::e($row['name']) . '</td><td>' . Html::e($row['type']) . '</td><td class="break">' . Html::e(trim($row['priority'] . ' ' . $row['content']))
            . self::disabled($row) . '</td><td>' . Html::e($row['ttl']) . '</td><td></td></tr>';
    }

    private function cells(string $prefix, array $shown, ?array $saved): string
    {
        $attributes = static fn (string $field, string $label): string => ' name="' . Html::e("{$prefix}[$field]") . '" aria-label="' . $label . '"'
            . ($saved === null ? '' : ' data-saved="' . Html::e($saved[$field]) . '"');
        $input = static fn (string $field, string $label, string $more = ''): string => '<input type="text" class="form-control" value="' . Html::e($shown[$field]) . '"'
            . $attributes($field, $label) . ' autocomplete="off" spellcheck="false" ' . $more . '>';
        $select = static function (string $field, string $label, array $options) use ($shown, $attributes): string {
            $html = '<select class="form-control"' . $attributes($field, $label) . '>';
            foreach ($options as $value => $text) {
                $html .= '<option value="' . Html::e($value) . '"' . ((string) $value === $shown[$field] ? ' selected' : '') . '>' . Html::e($text) . '</option>';
            }

            return $html . '</select>';
        };
        $types = RecordForm::types($this->backend->types, [$saved['type'] ?? '', $shown['type']]);
        $ttls = RecordForm::ttls([(int) ($saved['ttl'] ?? 0), (int) $shown['ttl']], $this->backend->maxTtl, $this->lang);

        return '<td>' . $input('name', 'Name', 'placeholder="@"') . '</td>'
            . '<td>' . $select('type', 'Type', array_combine($types, $types)) . '</td>'
            . '<td><div class="dnsmanager-content">' . $input('priority', 'Priority', 'inputmode="numeric" title="Priority"') . $input('content', 'Content') . self::disabled($saved ?? []) . '</div></td>'
            . '<td>' . $select('ttl', 'TTL', $ttls) . '</td>';
    }

    private static function disabled(array $row): string
    {
        return ($row['disabled'] ?? false) ? ' <span class="label label-default">disabled</span>' : '';
    }

    /** Marks what is not saved yet, and posts only that. */
    private static function script(): string
    {
        $priority = json_encode(RecordForm::WITH_PRIORITY);

        return <<<HTML
            <style>
            .dnsmanager-records .form-control{width:100%;min-width:0;max-width:none}
            .dnsmanager-records label{margin:0;font-weight:inherit}
            .dnsmanager-content{display:flex;gap:4px;align-items:center}
            .dnsmanager-content [name$="[priority]"]{flex:0 0 70px;width:70px;text-align:center}
            .dnsmanager-records tr.is-changed td{background:#fff8e1}
            .dnsmanager-records tr.is-new td{background:#eaf6ea}
            .dnsmanager-records tr.is-removed td{background:#fbe9e7}
            .dnsmanager-records tr.is-removed .form-control{text-decoration:line-through;opacity:.6}
            .dnsmanager-save{position:sticky;bottom:0;z-index:5;margin-top:10px;padding:12px;background:#fff;border:1px solid #ddd;border-left:4px solid #5cb85c;text-align:right}
            .dnsmanager-save [data-count]{float:left;line-height:32px}
            .dnsmanager-save[hidden]{display:none}
            </style>
            <script>
            (function () {
                var form = document.currentScript.closest('form');
                var body = form.querySelector('.dnsmanager-records tbody');
                var bar = form.querySelector('.dnsmanager-save');
                var save = bar.querySelector('[type=submit]');
                var all = form.querySelector('[data-all]');
                var withPriority = $priority;
                var added = body.querySelectorAll('[data-new]').length;
                var unsaved = false;
                var fields = function (row) { return Array.prototype.slice.call(row.querySelectorAll('.form-control')); };
                var refresh = function () {
                    var count = {changed: 0, added: 0, deleted: 0};
                    Array.prototype.forEach.call(body.rows, function (row) {
                        var type = row.querySelector('[name$="[type]"]');
                        if (!type) {
                            return;
                        }
                        row.querySelector('[name$="[priority]"]').style.display = withPriority.includes(type.value) ? '' : 'none';
                        var remove = row.querySelector('[type=checkbox]');
                        var isNew = row.hasAttribute('data-new');
                        var isRemoved = !!remove && remove.checked;
                        var isChanged = !isNew && !isRemoved && fields(row).some(function (field) { return field.value !== field.getAttribute('data-saved'); });
                        row.className = isNew ? 'is-new' : isRemoved ? 'is-removed' : isChanged ? 'is-changed' : '';
                        count.added += isNew;
                        count.deleted += isRemoved;
                        count.changed += isChanged;
                    });
                    unsaved = count.changed + count.added + count.deleted > 0;
                    bar.hidden = !unsaved;
                    bar.querySelector('[data-count]').textContent = 'Not saved yet: ' + count.changed + ' changed, ' + count.added + ' new, ' + count.deleted + ' to delete';
                };
                form.addEventListener('input', refresh);
                form.addEventListener('change', function (event) {
                    if (event.target === all) {
                        Array.prototype.forEach.call(body.querySelectorAll('[type=checkbox]'), function (box) { box.checked = all.checked; });
                    }
                    refresh();
                });
                form.addEventListener('click', function (event) {
                    if (event.target.closest('[data-add]')) {
                        var holder = document.createElement('tbody');
                        holder.innerHTML = form.querySelector('template').innerHTML.replace(/\[NUMBER\]/g, '[' + added++ + ']');
                        var row = body.appendChild(holder.rows[0]);
                        refresh();
                        fields(row)[0].focus();
                    } else if (event.target.closest('[data-drop]')) {
                        event.target.closest('tr').remove();
                        refresh();
                    } else if (event.target.closest('[data-cancel]')) {
                        unsaved = false;
                    }
                });
                form.addEventListener('submit', function () {
                    unsaved = false;
                    save.disabled = true;
                    Array.prototype.forEach.call(body.rows, function (row) {
                        if (!row.className || row.className === 'is-removed') {
                            fields(row).forEach(function (field) { field.disabled = true; });
                        }
                    });
                });
                window.addEventListener('beforeunload', function (event) {
                    if (unsaved) {
                        event.preventDefault();
                    }
                });
                window.addEventListener('pageshow', function () {
                    save.disabled = false;
                    Array.prototype.forEach.call(body.rows, function (row) { fields(row).forEach(function (field) { field.disabled = false; }); });
                    refresh();
                });
                refresh();
            })();
            </script>
            HTML;
    }
}
