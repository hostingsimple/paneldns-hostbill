<div class="dnsm dnsm-staff dnsm-card">
    <style>{$paneldns_css}</style>
    <div class="dnsm-hero">
        <div class="dnsm-hero-top">
            <span class="dnsm-tile" aria-hidden="true"><span class="dnsm-i dnsm-i-globe" aria-hidden="true"></span></span>
            <div class="dnsm-hero-text">
                <div class="dnsm-title"><h2>PanelDNS{if $paneldns_view.id} Sub-client ID {$paneldns_view.id|escape}{/if}</h2><span class="dnsm-pill" data-s="{$paneldns_view.tone|escape}">{$paneldns_view.status|escape}</span></div>
            </div>
            {if $paneldns_link}
            <div class="dnsm-actions"><a class="btn btn-default" href="{$paneldns_link|escape}"><span class="dnsm-i dnsm-i-cog" aria-hidden="true"></span>PanelDNS actions</a></div>
            {/if}
        </div>
    </div>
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
</div>
