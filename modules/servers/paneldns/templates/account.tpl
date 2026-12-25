<div class="paneldns-panel">
    <h3>PanelDNS</h3>
    <table cellspacing="0" cellpadding="4">
        {foreach from=$paneldns_rows item=row}
        <tr>
            <th align="left" valign="top" style="white-space:nowrap;">{$row.label|escape}</th>
            <td style="word-break:break-word;">{$row.text|escape}</td>
        </tr>
        {/foreach}
    </table>
    {if $paneldns_link}
    <p><a href="{$paneldns_link|escape}">PanelDNS actions</a></p>
    {/if}
</div>
