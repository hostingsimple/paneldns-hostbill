<div class="paneldns-panel">
    <h3>PanelDNS</h3>
    <table cellspacing="0" cellpadding="4">
        {foreach from=$paneldns_rows item=row}
        <tr>
            <th align="left" valign="top">{$row.label|escape}</th>
            <td>{$row.text|escape}</td>
        </tr>
        {/foreach}
    </table>
    {if $paneldns_link}
    <p><a href="{$paneldns_link|escape}">PanelDNS actions</a></p>
    {/if}
</div>
