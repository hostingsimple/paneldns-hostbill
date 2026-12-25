<div class="paneldns-panel" style="padding:15px;">
    <h3>PanelDNS actions</h3>
    {foreach from=$paneldns_said item=line}
    <p class="alert {if $line.ok}alert-info{else}alert-danger{/if}">{$line.text|escape}</p>
    {/foreach}
    <table cellspacing="0" cellpadding="4">
        {foreach from=$paneldns_rows item=row}
        <tr>
            <th align="left" valign="top">{$row.label|escape}</th>
            <td>{$row.text|escape}</td>
        </tr>
        {/foreach}
    </table>
    {foreach from=$paneldns_actions item=item}
    <form method="post" action="?cmd=paneldns&amp;action=paneldns_service&amp;id={$paneldns_id|escape}" style="margin:10px 0;">
        <input type="hidden" name="paneldns_token" value="{$paneldns_token|escape}">
        <button type="submit" class="btn btn-default" name="paneldns_action" value="{$item.name|escape}" onclick="return confirm('{$item.label|escape}?')">{$item.label|escape}</button>
        {$item.about|escape}
    </form>
    {/foreach}
    {if $paneldns_id}
    <p><a href="?cmd=accounts&amp;action=edit&amp;id={$paneldns_id|escape}">Back to the service</a></p>
    {/if}
</div>
