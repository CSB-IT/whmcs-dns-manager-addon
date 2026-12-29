{* DNS Manager client area page. Variables: see lib/Client/Controller.php. Every value is plain text. *}
{* The fields of a record that is edited in the list. They belong to the form dnsmanagerEdit, as they are inside of another one. *}
{function name=dnsmanagerEditRow}
    <tr class="dnsmanager-edit">
        <td><input type="hidden" name="id" form="dnsmanagerEdit" value="{$record.id|escape:'html'}"></td>
        <td><input type="text" name="name" form="dnsmanagerEdit" class="form-control form-control-sm input-sm" value="{$record.name|escape:'html'}" placeholder="@" autocapitalize="none" spellcheck="false" autocomplete="off" aria-label="{$L.name|escape:'html'}"></td>
        <td>
            <select name="type" form="dnsmanagerEdit" class="form-control form-control-sm input-sm" aria-label="{$L.type|escape:'html'}">
                {foreach $editTypes as $type}<option value="{$type|escape:'html'}"{if $type == $record.type} selected{/if}>{$type|escape:'html'}</option>{/foreach}
            </select>
        </td>
        <td><input type="number" name="priority" form="dnsmanagerEdit" class="form-control form-control-sm input-sm" min="0" max="65535" value="{$record.priority|escape:'html'}" aria-label="{$L.priority|escape:'html'}"></td>
        <td>
            {if $record.id && $error}<div class="text-danger small mb-1" role="alert">{$error|escape:'html'}</div>{/if}
            <textarea name="content" form="dnsmanagerEdit" class="form-control form-control-sm input-sm" rows="1" autocapitalize="none" spellcheck="false" aria-label="{$L.content|escape:'html'}" required>{$record.content|escape:'html'}</textarea>
            <small class="form-text text-muted" data-dnsmanager-edit-help>{if $record.type && isset($help[$record.type])}{$help[$record.type]|escape:'html'}{/if}</small>
        </td>
        <td>
            <select name="ttl" form="dnsmanagerEdit" class="form-control form-control-sm input-sm" aria-label="{$L.ttl|escape:'html'}">
                {foreach $editTtls as $seconds => $label}<option value="{$seconds|escape:'html'}"{if $seconds == $record.ttl} selected{/if}>{$label|escape:'html'}</option>{/foreach}
            </select>
        </td>
        <td class="text-right text-nowrap">
            <button type="submit" form="dnsmanagerEdit" class="btn btn-sm btn-success" title="{$L.save|escape:'html'}" aria-label="{$L.save|escape:'html'}"><i class="fas fa-check" aria-hidden="true"></i></button>
            <a href="{$url|escape:'html'}&amp;zone={$zone.name|escape:'url'}" class="btn btn-sm btn-default" title="{$L.cancel|escape:'html'}" aria-label="{$L.cancel|escape:'html'}" data-dnsmanager-cancel><i class="fas fa-times" aria-hidden="true"></i></a>
        </td>
    </tr>
{/function}
{* The classes are those of Bootstrap 4 (Twenty-One, Nexus); "panel" and "row" are for Bootstrap 3 (Six). *}

{literal}
<style>
.dnsmanager summary { display: list-item; cursor: pointer; }
.dnsmanager .form-text, .dnsmanager .d-block { display: block; }
.dnsmanager .text-break { white-space: normal; word-break: break-word; overflow-wrap: anywhere; }
.dnsmanager .text-monospace { font-family: monospace; }
/* keeps the texts for screen readers inside, which would widen the page */
.dnsmanager .table-responsive { position: relative; }
.dnsmanager .table td.text-break { min-width: 7em; }
.dnsmanager dialog { width: 800px; max-width: 95vw; margin: auto; padding: 1.5rem; border: 0; border-radius: .5rem; }
.dnsmanager dialog::backdrop { background: rgba(0, 0, 0, .5); }
.dnsmanager-edit input[type="text"] { min-width: 8em; }
.dnsmanager-edit input[type="number"] { min-width: 5em; }
.dnsmanager-edit select { min-width: 7em; }
.dnsmanager-edit textarea { min-width: 14em; resize: vertical; }
/* Bootstrap 3 lays the group out as a table, where the domain name would shrink to one letter a line */
</style>
{/literal}

<div class="dnsmanager">
{* that of a new or an edited record is shown next to its fields *}
{if $error && !(isset($edit) && $edit) && !(isset($adding) && $adding)}
    <div class="alert alert-danger" role="alert">{$error|escape:'html'}</div>
{/if}
{if $done}
    <div class="alert alert-success" role="status">{$done|escape:'html'}</div>
{/if}

{if $mode == 'denied'}
    <div class="alert alert-warning">{$L.denied|escape:'html'}</div>

{elseif $mode == 'list'}

    <div class="card panel panel-default">
        <div class="card-body panel-body">
            <h2 class="card-title h4">{$L.zones_title|escape:'html'}</h2>
            {if $zones}
                {if $filter}
                    <div class="form-group">
                        <label for="dnsmanagerFilter" class="sr-only">{$L.filter|escape:'html'}</label>
                        <input type="search" id="dnsmanagerFilter" class="form-control" placeholder="{$L.filter|escape:'html'}" autocomplete="off">
                    </div>
                {/if}
                <div class="table-responsive">
                    <table class="table table-striped mb-0" id="dnsmanagerZones">
                        <tbody>
                            {foreach $zones as $row}
                                <tr>
                                    <th scope="row" class="align-middle text-break">{$row.label|escape:'html'}</th>
                                    <td class="text-right"><a href="{$row.url|escape:'html'}" class="btn btn-sm btn-primary" aria-label="{$L.manage|escape:'html'}: {$row.label|escape:'html'}">{$L.manage|escape:'html'}</a></td>
                                </tr>
                            {/foreach}
                        </tbody>
                    </table>
                </div>
            {else}
                <p class="mb-0">{$L.zones_none|escape:'html'}</p>
            {/if}
        </div>
    </div>

    {if $free}
        <div class="card panel panel-default">
            <div class="card-body panel-body">
                <h2 class="card-title h4">{$L.free_title|escape:'html'}</h2>
                <p>{$L.free_help|escape:'html'}</p>
                {if $nameservers}
                    <p>{$L.free_nameservers|escape:'html'} <strong>{$nameservers|escape:'html'}</strong></p>
                {/if}
                <details{if $freeOpen} open{/if}>
                    <summary>{$L.free_show|escape:'html'} ({$freeCount|escape:'html'})</summary>
                    <form method="post" action="{$url|escape:'html'}" class="mt-3">
                        <input type="hidden" name="{$csrfField|escape:'html'}" value="{$csrf|escape:'html'}">
                        <input type="hidden" name="token" value="{$token|escape:'html'}">
                        <input type="hidden" name="action" value="create_zone">
                        <div class="table-responsive">
                            <table class="table table-striped mb-0">
                                <tbody>
                                    {foreach $free as $row}
                                        <tr{if $row.wanted} class="table-info"{/if}>
                                            <th scope="row" class="align-middle text-break">{$row.label|escape:'html'}</th>
                                            <td class="text-right"><button type="submit" name="domainid" value="{$row.id|escape:'html'}" class="btn btn-sm {if $row.wanted}btn-primary{else}btn-default{/if}" aria-label="{$L.create_zone|escape:'html'}: {$row.label|escape:'html'}">{$L.create_zone|escape:'html'}</button></td>
                                        </tr>
                                    {/foreach}
                                </tbody>
                            </table>
                        </div>
                    </form>
                </details>
            </div>
        </div>
    {/if}

{elseif $mode == 'zone'}

    <p><a href="{$url|escape:'html'}">&laquo; {$L.back|escape:'html'}</a></p>

    {if $zoneNameservers}
        <div class="alert alert-info">
            {$L.zone_nameservers|escape:'html'}
            {foreach $zoneNameservers as $ns}<strong class="d-block text-break">{$ns|escape:'html'}</strong>{/foreach}
        </div>
    {/if}

    {* a window over the page; without JavaScript it is a part of it *}
    <noscript><style>.dnsmanager dialog {ldelim} display: block; position: static; {rdelim} .dnsmanager [data-dnsmanager-add], .dnsmanager [data-dnsmanager-close] {ldelim} display: none; {rdelim}</style></noscript>
    <dialog id="dnsmanagerForm" aria-labelledby="dnsmanagerFormTitle"{if $adding} data-show{/if}>
        <h2 class="h4 mb-3" id="dnsmanagerFormTitle">{$L.add_title|escape:'html'}: {$zone.label|escape:'html'}</h2>
        {if $adding && $error}
            <div class="alert alert-danger" role="alert">{$error|escape:'html'}</div>
        {/if}
        <form method="post" action="{$url|escape:'html'}">
            <input type="hidden" name="{$csrfField|escape:'html'}" value="{$csrf|escape:'html'}">
            <input type="hidden" name="token" value="{$token|escape:'html'}">
            <input type="hidden" name="zone" value="{$zone.name|escape:'html'}">
            <input type="hidden" name="action" value="add">
            <div class="row form-row">
                <div class="form-group col-md-2">
                    <label for="dnsmanagerType">{$L.type|escape:'html'}</label>
                    <select name="type" id="dnsmanagerType" class="form-control custom-select">
                        {foreach $types as $type}
                            <option value="{$type|escape:'html'}"{if $type == $form.type} selected{/if}>{$type|escape:'html'}</option>
                        {/foreach}
                    </select>
                </div>
                <div class="form-group col-md-6">
                    <label for="dnsmanagerName">{$L.name|escape:'html'}</label>
                    <input type="text" name="name" id="dnsmanagerName" class="form-control" value="{$form.name|escape:'html'}" placeholder="@" autocapitalize="none" spellcheck="false" autocomplete="off" aria-describedby="dnsmanagerNameHelp">
                    <small id="dnsmanagerNameHelp" class="form-text text-muted">{$L.name_help|escape:'html'}</small>
                </div>
                <div class="form-group col-md-2" id="dnsmanagerPriorityGroup">
                    <label for="dnsmanagerPriority">{$L.priority|escape:'html'}</label>
                    <input type="number" name="priority" id="dnsmanagerPriority" class="form-control" min="0" max="65535" value="{$form.priority|escape:'html'}">
                </div>
                <div class="form-group col-md-2">
                    <label for="dnsmanagerTtl">{$L.ttl|escape:'html'}</label>
                    <select name="ttl" id="dnsmanagerTtl" class="form-control custom-select">
                        {foreach $ttls as $seconds => $label}
                            <option value="{$seconds|escape:'html'}"{if $seconds == $form.ttl} selected{/if}>{$label|escape:'html'}</option>
                        {/foreach}
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label for="dnsmanagerContent">{$L.content|escape:'html'}</label>
                <textarea name="content" id="dnsmanagerContent" class="form-control" rows="{if $form.type == 'TXT'}4{else}1{/if}" autocapitalize="none" spellcheck="false" aria-describedby="dnsmanagerContentHelp" required>{$form.content|escape:'html'}</textarea>
                <small id="dnsmanagerContentHelp" class="form-text text-muted">
                    {foreach $help as $type => $text}<span data-dnsmanager-help="{$type|escape:'html'}"{if $type != $form.type} hidden{/if}>{$text|escape:'html'}</span>{/foreach}
                </small>
            </div>
            <button type="submit" class="btn btn-primary">{$L.add|escape:'html'}</button>
            <button type="button" class="btn btn-default" data-dnsmanager-close>{$L.cancel|escape:'html'}</button>
        </form>
    </dialog>

    <div class="card panel panel-default">
        <div class="card-body panel-body">
            <button type="button" class="btn btn-primary float-right pull-right" data-dnsmanager-add><i class="fas fa-plus" aria-hidden="true"></i> {$L.add_title|escape:'html'}</button>
            <h2 class="card-title h4">{$L.records_title|escape:'html'}</h2>
            {* the pencil and the bin of a row work on that row only, whatever is ticked *}
            {foreach ['dnsmanagerEdit' => 'edit', 'dnsmanagerRemoveOne' => 'remove'] as $formId => $action}
                <form method="post" action="{$url|escape:'html'}" id="{$formId|escape:'html'}">
                    <input type="hidden" name="{$csrfField|escape:'html'}" value="{$csrf|escape:'html'}">
                    <input type="hidden" name="token" value="{$token|escape:'html'}">
                    <input type="hidden" name="zone" value="{$zone.name|escape:'html'}">
                    <input type="hidden" name="action" value="{$action|escape:'html'}">
                </form>
            {/foreach}
            <template id="dnsmanagerEditRow">{dnsmanagerEditRow record=$blank}</template>
            <form method="post" action="{$url|escape:'html'}" id="dnsmanagerRecords" data-confirm="{$L.confirm_remove|escape:'html'}" data-none="{$L.select_first|escape:'html'}">
                <input type="hidden" name="{$csrfField|escape:'html'}" value="{$csrf|escape:'html'}">
                <input type="hidden" name="token" value="{$token|escape:'html'}">
                <input type="hidden" name="zone" value="{$zone.name|escape:'html'}">
                <input type="hidden" name="action" value="remove">
                <div class="table-responsive">
                    <table class="table table-sm table-striped">
                        <thead>
                            <tr>
                                <th scope="col"><span class="sr-only">{$L.select|escape:'html'}</span></th>
                                <th scope="col">{$L.name|escape:'html'}</th>
                                <th scope="col">{$L.type|escape:'html'}</th>
                                <th scope="col">{$L.priority|escape:'html'}</th>
                                <th scope="col">{$L.content|escape:'html'}</th>
                                <th scope="col">{$L.ttl|escape:'html'}</th>
                                <th scope="col"><span class="sr-only">{$L.edit|escape:'html'}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {foreach $rows as $row}
                                {if $edit && $row.id == $edit.id}
                                    {dnsmanagerEditRow record=$edit}
                                    {continue}
                                {/if}
                                <tr{if $row.disabled} class="text-muted"{/if}{if $row.editable} data-id="{$row.id|escape:'html'}" data-name="{$row.name|escape:'html'}" data-type="{$row.type|escape:'html'}" data-priority="{$row.priority|escape:'html'}" data-content="{$row.content|escape:'html'}" data-ttl="{$row.ttl|escape:'html'}" data-ttl-label="{$row.ttlLabel|escape:'html'}"{/if}>
                                    <td>{if $row.editable}<input type="checkbox" name="ids[]" value="{$row.id|escape:'html'}" aria-label="{$L.select|escape:'html'}: {$row.name|escape:'html'} {$row.type|escape:'html'} {$row.content|truncate:60|escape:'html'}">{/if}</td>
                                    <td class="text-break">{$row.name|escape:'html'}</td>
                                    <td>{$row.type|escape:'html'}</td>
                                    <td>{$row.priority|escape:'html'}</td>
                                    <td class="text-break">{$row.content|escape:'html'}{if $row.disabled} ({$L.disabled|escape:'html'}){/if}</td>
                                    <td class="text-nowrap">{$row.ttlLabel|escape:'html'}</td>
                                    <td class="text-right text-nowrap">
                                        {if $row.editable}
                                            <a href="{$row.editUrl|escape:'html'}" class="btn btn-sm btn-warning" title="{$L.edit|escape:'html'}" aria-label="{$L.edit|escape:'html'}: {$row.name|escape:'html'} {$row.type|escape:'html'}" data-dnsmanager-edit><i class="fas fa-pencil-alt" aria-hidden="true"></i></a>
                                            <button type="submit" form="dnsmanagerRemoveOne" name="ids[]" value="{$row.id|escape:'html'}" class="btn btn-sm btn-danger" title="{$L.remove_one|escape:'html'}" aria-label="{$L.remove_one|escape:'html'}: {$row.name|escape:'html'} {$row.type|escape:'html'}" data-confirm="{$L.confirm_remove_one|escape:'html'} {$row.name|escape:'html'} {$row.type|escape:'html'} {$row.content|truncate:60|escape:'html'}"><i class="fas fa-trash" aria-hidden="true"></i></button>
                                        {/if}
                                    </td>
                                </tr>
                            {/foreach}
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="btn btn-danger btn-sm">{$L.remove|escape:'html'}</button>
            </form>
        </div>
    </div>

    <div class="card panel panel-default">
        <div class="card-body panel-body">
            <h2 class="card-title h4">{$L.zonefile_title|escape:'html'}</h2>
            <p>{$L.zonefile_help|escape:'html'}</p>
            <p><a href="{$exportUrl|escape:'html'}" class="btn btn-default">{$L.export|escape:'html'}</a></p>
            <details{if $import} open{/if}>
                <summary>{$L.import_title|escape:'html'}</summary>
                <form method="post" action="{$url|escape:'html'}" enctype="multipart/form-data" class="mt-3" id="dnsmanagerImport" data-confirm="{$L.confirm_replace|escape:'html'}">
                    <input type="hidden" name="{$csrfField|escape:'html'}" value="{$csrf|escape:'html'}">
                    <input type="hidden" name="token" value="{$token|escape:'html'}">
                    <input type="hidden" name="zone" value="{$zone.name|escape:'html'}">
                    <input type="hidden" name="action" value="import">
                    <div class="form-group">
                        <label for="dnsmanagerFile">{$L.import_file|escape:'html'}</label>
                        <input type="file" name="{$fileField|escape:'html'}" id="dnsmanagerFile" class="form-control-file">
                    </div>
                    <div class="form-group">
                        <label for="dnsmanagerText">{$L.import_text|escape:'html'}</label>
                        <textarea name="{$textField|escape:'html'}" id="dnsmanagerText" class="form-control text-monospace" rows="6" autocapitalize="none" spellcheck="false" placeholder="www 3600 IN A 192.0.2.10">{if $import}{$import.text|escape:'html'}{/if}</textarea>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="mode" value="merge" id="dnsmanagerMerge"{if !$import || $import.mode != 'replace'} checked{/if}>
                        <label class="form-check-label" for="dnsmanagerMerge">{$L.import_merge|escape:'html'}</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="mode" value="replace" id="dnsmanagerReplace"{if $import && $import.mode == 'replace'} checked{/if}>
                        <label class="form-check-label" for="dnsmanagerReplace">{$L.import_replace|escape:'html'}</label>
                    </div>
                    <p class="small text-muted mt-2">{$L.import_note|escape:'html'}</p>
                    <button type="submit" class="btn btn-primary">{$L.import|escape:'html'}</button>
                </form>
            </details>
        </div>
    </div>

    {if $dnssec && ($dnssec.enabled || $dnssecSwitch)}
        <div class="card panel panel-default">
            <div class="card-body panel-body">
                <h2 class="card-title h4">DNSSEC</h2>
                {if $dnssec.enabled}
                    <p>{$L.dnssec_on|escape:'html'}</p>
                    <h3 class="h6">{$L.dnssec_ds|escape:'html'}</h3>
                    {foreach $dnssec.ds as $ds}<p class="text-monospace text-break small mb-1">{$ds|escape:'html'}</p>{/foreach}
                    <h3 class="h6 mt-3">DNSKEY</h3>
                    {foreach $dnssec.keys as $key}<p class="text-monospace text-break small mb-1">{$key|escape:'html'}</p>{/foreach}
                {else}
                    <p>{$L.dnssec_off|escape:'html'}</p>
                {/if}
                {if $dnssecSwitch}
                    <form method="post" action="{$url|escape:'html'}" class="mt-3"{if $dnssec.enabled} id="dnsmanagerDnssecOff" data-confirm="{$L.confirm_dnssec_off|escape:'html'}"{/if}>
                        <input type="hidden" name="{$csrfField|escape:'html'}" value="{$csrf|escape:'html'}">
                        <input type="hidden" name="token" value="{$token|escape:'html'}">
                        <input type="hidden" name="zone" value="{$zone.name|escape:'html'}">
                        <input type="hidden" name="action" value="{if $dnssec.enabled}dnssec_off{else}dnssec_on{/if}">
                        {if $dnssec.enabled}<p class="text-danger">{$L.dnssec_off_warning|escape:'html'}</p>{/if}
                        <button type="submit" class="btn btn-sm {if $dnssec.enabled}btn-danger{else}btn-primary{/if}">{if $dnssec.enabled}{$L.dnssec_disable|escape:'html'}{else}{$L.dnssec_enable|escape:'html'}{/if}</button>
                    </form>
                {/if}
            </div>
        </div>
    {/if}
{/if}
</div>

<script>
{* The page works without this: it only hides what does not apply and asks before deleting. *}
(function () {ldelim}
    var priorityTypes = [{if isset($withPriority)}{foreach $withPriority as $type}'{$type|escape:'javascript'}',{/foreach}{/if}];
    {literal}
    // a record is one line, however long: Enter saves it
    var saveOnEnter = function (content, button) {
        content.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                button.click();
            }
        });
    };
    var type = document.getElementById('dnsmanagerType');
    if (type) {
        var dialog = document.getElementById('dnsmanagerForm');
        var newContent = document.getElementById('dnsmanagerContent');
        var adapt = function () {
            newContent.rows = type.value === 'TXT' ? 4 : 1;
            document.getElementById('dnsmanagerPriorityGroup').hidden = !priorityTypes.includes(type.value);
            document.querySelectorAll('[data-dnsmanager-help]').forEach(function (help) {
                help.hidden = help.getAttribute('data-dnsmanager-help') !== type.value;
            });
        };
        type.addEventListener('change', adapt);
        adapt();
        saveOnEnter(newContent, dialog.querySelector('[type="submit"]'));
        document.querySelector('[data-dnsmanager-add]').addEventListener('click', function () { dialog.showModal(); });
        dialog.querySelector('[data-dnsmanager-close]').addEventListener('click', function () { dialog.close(); });
        if (dialog.hasAttribute('data-show')) {
            dialog.showModal();
        }
    }
    var records = document.getElementById('dnsmanagerRecords');
    if (records) {
        // adds an option the list does not have, e.g. an unusual TTL
        var choose = function (select, value, label) {
            if (!Array.prototype.some.call(select.options, function (option) { return option.value === value; })) {
                select.add(new Option(label, value));
            }
            select.value = value;
        };
        var activate = function (row) {
            var type = row.querySelector('[name="type"]');
            var priority = row.querySelector('[name="priority"]');
            var content = row.querySelector('[name="content"]');
            var adaptRow = function () {
                var help = document.querySelector('[data-dnsmanager-help="' + type.value + '"]');
                priority.style.display = priorityTypes.includes(type.value) ? '' : 'none'; // "hidden" loses against Bootstrap 3
                row.querySelector('[data-dnsmanager-edit-help]').textContent = help ? help.textContent : '';
            };
            var grow = function () {
                content.style.height = 'auto';
                content.style.height = content.scrollHeight + 2 + 'px';
            };
            type.addEventListener('change', adaptRow);
            content.addEventListener('input', grow);
            saveOnEnter(content, row.querySelector('button'));
            adaptRow();
            grow();
            content.focus();
        };
        var open = records.querySelector('.dnsmanager-edit');
        var original = null;
        var close = function () {
            open.replaceWith(original);
            open = original = null;
        };
        if (open) {
            activate(open);
        }
        records.addEventListener('click', function (event) {
            var pencil = event.target.closest('[data-dnsmanager-edit]');
            var bin = event.target.closest('button[data-confirm]');
            if (event.target.closest('[data-dnsmanager-cancel]') && original) {
                event.preventDefault();
                close();
            } else if (pencil && (!open || original) && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
                // a row the server opened has nothing to go back to: then the link does it
                event.preventDefault();
                if (open) {
                    close();
                }
                original = pencil.closest('tr');
                open = document.getElementById('dnsmanagerEditRow').content.querySelector('tr').cloneNode(true);
                ['id', 'name', 'priority', 'content'].forEach(function (field) {
                    open.querySelector('[name="' + field + '"]').value = original.getAttribute('data-' + field);
                });
                choose(open.querySelector('[name="type"]'), original.getAttribute('data-type'), original.getAttribute('data-type'));
                choose(open.querySelector('[name="ttl"]'), original.getAttribute('data-ttl'), original.getAttribute('data-ttl-label'));
                original.replaceWith(open);
                activate(open);
            } else if (bin && !window.confirm(bin.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
        records.addEventListener('submit', function (event) {
            var count = records.querySelectorAll('input[name="ids[]"]:checked').length;
            if (!count) {
                event.preventDefault();
                window.alert(records.getAttribute('data-none'));
            } else if (!window.confirm(records.getAttribute('data-confirm').replace('{count}', count))) {
                event.preventDefault();
            }
        });
    }
    var zoneImport = document.getElementById('dnsmanagerImport');
    if (zoneImport) {
        zoneImport.addEventListener('submit', function (event) {
            if (document.getElementById('dnsmanagerReplace').checked && !window.confirm(zoneImport.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    }
    var dnssec = document.getElementById('dnsmanagerDnssecOff');
    if (dnssec) {
        dnssec.addEventListener('submit', function (event) {
            if (!window.confirm(dnssec.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    }
    var filter = document.getElementById('dnsmanagerFilter');
    if (filter) {
        filter.addEventListener('input', function () {
            var wanted = filter.value.trim().toLowerCase();
            document.querySelectorAll('#dnsmanagerZones tr').forEach(function (row) {
                row.hidden = !row.querySelector('th').textContent.toLowerCase().includes(wanted);
            });
        });
    }
    {/literal}
{rdelim})();
</script>
