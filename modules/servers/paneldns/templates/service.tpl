<div class="dnsm dnsm-staff">
    <style>{$paneldns_css}</style>
    <div class="dnsm-hero">
        <div class="dnsm-hero-top">
            <span class="dnsm-tile" aria-hidden="true"><span class="dnsm-i dnsm-i-cog" aria-hidden="true"></span></span>
            <div class="dnsm-hero-text">
                <div class="dnsm-title"><h2>PanelDNS actions</h2>{if $paneldns_view}<span class="dnsm-pill" data-s="{$paneldns_view.tone|escape}">{$paneldns_view.status|escape}</span>{/if}</div>
                {if $paneldns_view}<p>Service #{$paneldns_id|escape}{if $paneldns_view.id}, sub-client ID {$paneldns_view.id|escape}{/if}</p>{/if}
            </div>
            {if $paneldns_id}
            <div class="dnsm-actions"><a class="btn btn-default" href="?cmd=accounts&amp;action=edit&amp;id={$paneldns_id|escape}">Back to the service</a></div>
            {/if}
        </div>
    </div>
    {foreach from=$paneldns_said item=line}
    <div class="alert {if $line.ok}alert-info{else}alert-danger{/if}" role="status">{$line.text|escape}{if $line.link}<p class="dnsm-actions"><a class="btn btn-default" href="{$line.link|escape}" target="_blank" rel="noopener noreferrer"><span class="dnsm-i dnsm-i-out" aria-hidden="true"></span>Open the client's control panel</a></p>{/if}</div>
    {/foreach}
    {if $paneldns_expired}
    <section class="dnsm-panel" aria-labelledby="dnsm-expired">
        <div class="dnsm-ph"><span class="dnsm-tile dnsm-tile-s" aria-hidden="true"><span class="dnsm-i dnsm-i-trash" aria-hidden="true"></span></span><h3 id="dnsm-expired">These accounts can be deleted now</h3><span class="dnsm-pill" data-s="bad">{$paneldns_count|escape}</span></div>
        <table class="table" role="table" aria-labelledby="dnsm-expired">
            <thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col">Service</th><th role="columnheader" scope="col">Sub-client ID</th><th role="columnheader" scope="col">Name and email</th><th role="columnheader" scope="col">Deletion date</th></tr></thead>
            <tbody role="rowgroup">
                {foreach from=$paneldns_expired item=account}
                <tr role="row"><td role="cell" data-label="Service"><strong>#{$account.id|escape}</strong></td><td role="cell" data-label="Sub-client ID">{$account.account|escape}</td><td role="cell" data-label="Name and email">{$account.who|escape}</td><td role="cell" data-label="Deletion date">{$account.date|escape}</td></tr>
                {/foreach}
            </tbody>
        </table>
        <div class="alert alert-danger">Deleting removes each account with all its domains and DNS records. It cannot be undone.</div>
        <form method="post" action="?cmd=paneldns&amp;action=paneldns_service&amp;id={$paneldns_id|escape}">
            <input type="hidden" name="paneldns_token" value="{$paneldns_token|escape}">
            <input type="hidden" name="paneldns_services" value="{$paneldns_ids|escape}">
            <button type="submit" class="btn btn-danger" name="paneldns_action" value="grace-delete" onclick="return confirm('Delete {$paneldns_count|escape} with all their domains? This cannot be undone.')">Delete {$paneldns_count|escape}</button>
        </form>
    </section>
    {/if}
    {foreach from=$paneldns_groups item=group}
    <section class="dnsm-section">
        <div class="dnsm-head"><h3>{$group.title|escape}</h3></div>
        <ul class="dnsm-list">
            {foreach from=$group.actions item=item}
            <li>
                <div class="dnsm-grow" id="dnsm-about-{$item.name|escape}">{$item.about|escape}</div>
                <form method="post" action="?cmd=paneldns&amp;action=paneldns_service&amp;id={$paneldns_id|escape}">
                    <input type="hidden" name="paneldns_token" value="{$paneldns_token|escape}">
                    <button type="submit" class="btn btn-default btn-sm" name="paneldns_action" value="{$item.name|escape}" aria-describedby="dnsm-about-{$item.name|escape}"{if $item.ask} onclick="return confirm('{$item.ask|escape}')"{/if}><span class="dnsm-i dnsm-i-{$item.icon|escape}" aria-hidden="true"></span>{$item.label|escape}</button>
                </form>
            </li>
            {/foreach}
        </ul>
    </section>
    {/foreach}
    {if $paneldns_view}
    <section class="dnsm-section dnsm-panel" aria-labelledby="dnsm-account">
        <div class="dnsm-ph"><span class="dnsm-tile dnsm-tile-s" aria-hidden="true"><span class="dnsm-i dnsm-i-globe" aria-hidden="true"></span></span><h3 id="dnsm-account">Account</h3></div>
        {if $paneldns_view.problem}
        <div class="alert alert-danger">{$paneldns_view.problem|escape}</div>
        {/if}
        {if $paneldns_view.usage}
        <dl class="dnsm-kv dnsm-meters">
            {foreach from=$paneldns_view.usage item=row}
            <div><dt>{$row.label|escape}</dt><dd class="dnsm-num">{$row.text|escape}{if $row.limit}<progress max="{$row.limit|escape}" value="{$row.used|escape}" data-s="{$row.tone|escape}" aria-hidden="true"></progress>{/if}</dd></div>
            {/foreach}
            <div><dt>Sub-client email</dt><dd>{$paneldns_view.email|escape}</dd></div>
        </dl>
        {/if}
        {if $paneldns_view.names}
        <div class="dnsm-rule">
            <h3>Domain names</h3>
            <ul class="dnsm-names">
                {foreach from=$paneldns_view.names item=zone}
                <li><span class="dnsm-mono">{$zone.name|escape}</span>{if $zone.note} <span class="dnsm-pill" data-s="warn">{$zone.note|escape}</span>{/if}</li>
                {/foreach}
            </ul>
            {if $paneldns_view.more}<p class="dnsm-help">{$paneldns_view.more|escape}</p>{/if}
        </div>
        {/if}
        {if $paneldns_view.missing}
        <div class="alert alert-info"><p><strong>Not available</strong></p><p>{$paneldns_view.missing|escape}</p></div>
        {/if}
        {if $paneldns_view.version}<p class="dnsm-help">Module version {$paneldns_view.version|escape}</p>{/if}
    </section>
    {/if}
</div>
