{* Tarjeta común «Gasto de IA este mes» de los módulos Buhoc con clave de IA
   (publicaciones/herramientas/comun/tarjeta-gasto.tpl), con los textos traducibles. *}
<div class="buhoc-spend">
  <h3 class="buhoc-spend__title">{l s='AI spend this month' mod='buhocinvoicereport'}</h3>
  <div class="buhoc-spend__stats">
    <div><strong>{$usage.requests_txt|escape:'htmlall':'UTF-8'}</strong><span>{l s='requests' mod='buhocinvoicereport'}</span></div>
    <div><strong>{$usage.input_tokens_txt|escape:'htmlall':'UTF-8'}</strong><span>{l s='input tokens' mod='buhocinvoicereport'}</span></div>
    <div><strong>{$usage.output_tokens_txt|escape:'htmlall':'UTF-8'}</strong><span>{l s='output tokens' mod='buhocinvoicereport'}</span></div>
    <div><strong>{$usage.cost_txt|escape:'htmlall':'UTF-8'} $</strong><span>{l s='estimated cost' mod='buhocinvoicereport'}{if $usage.budget > 0} {l s='of' mod='buhocinvoicereport'} {$usage.budget_txt|escape:'htmlall':'UTF-8'} ${/if}</span></div>
  </div>
  {if $usage.budget > 0}
    <div class="buhoc-spend__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{$usage.pct|intval}"><span style="width: {$usage.pct|intval}%"{if $usage.pct >= 90} class="is-high"{/if}></span></div>
  {/if}
  <p class="buhoc-spend__note">{l s='Estimate with the public prices per token. The reference is the invoice of %s.' sprintf=[$provider_name] mod='buhocinvoicereport'}</p>
</div>
