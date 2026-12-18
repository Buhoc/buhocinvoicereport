{*
 * Buhoc Invoice Report for Accountants · table of a report, cells already formatted in PHP.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 *}
{if $table.rows}
  <div class="bir-scroll">
    <table class="table bir-table bir-data">
      <thead><tr>{foreach $table.columns as $column}<th{if $column.right} class="text-right"{/if}>{$column.label|escape:'htmlall':'UTF-8'}</th>{/foreach}</tr></thead>
      <tbody>
        {foreach $table.rows as $row}
          <tr>{foreach $row as $cell}<td class="{if $cell.right}text-right {/if}{if $cell.negative}bir-negative {/if}{if $cell.level}bir-{$cell.level|escape:'htmlall':'UTF-8'}-text{/if}">{if $cell.url}<a href="{$cell.url|escape:'htmlall':'UTF-8'}" target="_blank" rel="noopener">{$cell.text|escape:'htmlall':'UTF-8'}</a>{else}{$cell.text|escape:'htmlall':'UTF-8'}{/if}</td>{/foreach}</tr>
        {/foreach}
      </tbody>
      {if $table.totals}
        <tfoot><tr>{foreach $table.totals as $cell}<td{if $cell.right} class="text-right"{/if}>{$cell.text|escape:'htmlall':'UTF-8'}</td>{/foreach}</tr></tfoot>
      {/if}
    </table>
  </div>
  {if $table.hidden > 0}<p class="bir-help">{l s='Showing the first %1$d of %2$d rows. Download the Excel or CSV file to see them all.' sprintf=[$table.shown, $table.count] mod='buhocinvoicereport'}</p>{/if}
{else}
  <p class="bir-empty">{l s='Nothing in this period.' mod='buhocinvoicereport'}</p>
{/if}
