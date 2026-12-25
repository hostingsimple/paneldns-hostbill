<div class="paneldns-panel" style="padding:15px;">
    <h3>PanelDNS actions</h3>
    {foreach from=$paneldns_said item=line}
    <p class="alert {if $line.ok}alert-info{else}alert-danger{/if}" role="status">{$line.text|escape}</p>
    {/foreach}
    {if $paneldns_expired}
    <div class="alert alert-danger" role="status">
        <strong>These accounts can be deleted now ({$paneldns_count|escape})</strong>
        <ul>
            {foreach from=$paneldns_expired item=account}
            <li>{$account.text|escape}</li>
            {/foreach}
        </ul>
        <p>Deleting removes each account with all its domains and DNS records. It cannot be undone.</p>
        <form method="post" action="?cmd=paneldns&amp;action=paneldns_service&amp;id={$paneldns_id|escape}" style="margin:0;">
            <input type="hidden" name="paneldns_token" value="{$paneldns_token|escape}">
            <input type="hidden" name="paneldns_services" value="{$paneldns_ids|escape}">
            <button type="submit" class="btn btn-danger" name="paneldns_action" value="grace-delete" onclick="return confirm('Delete {$paneldns_count|escape} with all their domains? This cannot be undone.')">Delete {$paneldns_count|escape}</button>
        </form>
    </div>
    {/if}
    {foreach from=$paneldns_groups item=group}
    <h4 style="margin:20px 0 8px;">{$group.title|escape}</h4>
    {foreach from=$group.actions item=item}
    <form method="post" action="?cmd=paneldns&amp;action=paneldns_service&amp;id={$paneldns_id|escape}" style="margin:10px 0;">
        <input type="hidden" name="paneldns_token" value="{$paneldns_token|escape}">
        <button type="submit" class="btn btn-default" name="paneldns_action" value="{$item.name|escape}"{if $item.ask} onclick="return confirm('{$item.ask|escape}')"{/if}>{$item.label|escape}</button>
        {$item.about|escape}
    </form>
    {/foreach}
    {/foreach}
    <h4 style="margin:20px 0 8px;">Account</h4>
    <table cellspacing="0" cellpadding="4">
        {foreach from=$paneldns_rows item=row}
        <tr>
            <th align="left" valign="top" style="white-space:nowrap;">{$row.label|escape}</th>
            <td style="word-break:break-word;">{$row.text|escape}</td>
        </tr>
        {/foreach}
    </table>
    {if $paneldns_id}
    <p><a href="?cmd=accounts&amp;action=edit&amp;id={$paneldns_id|escape}">Back to the service</a></p>
    {/if}
</div>
