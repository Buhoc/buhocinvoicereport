{*
 * Buhoc Invoice Report for Accountants · page of the report.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 *}
{assign var=f value=$bir.filters}
<div class="buhoc-admin bir" data-tab="{$f.tab|escape:'htmlall':'UTF-8'}">
  <header class="bs-header"><img src="{$bir.logo|escape:'htmlall':'UTF-8'}" alt="Buhoc"><div><span class="bs-eyebrow">{l s='BUHOC · INVOICING' mod='buhocinvoicereport'} · v{$bir.version|escape:'htmlall':'UTF-8'}</span><h1>{l s='Invoice report for the accountant' mod='buhocinvoicereport'}</h1></div><span class="bs-shop">{$bir.shop|escape:'htmlall':'UTF-8'}</span></header>

  <form method="get" action="{$bir.action|escape:'htmlall':'UTF-8'}" class="bir-card bir-filters" id="bir-filters">
    <input type="hidden" name="controller" value="AdminBuhocInvoiceReport">
    <input type="hidden" name="token" value="{$bir.token|escape:'htmlall':'UTF-8'}">
    <input type="hidden" name="tab" value="{$f.tab|escape:'htmlall':'UTF-8'}" class="bir-tab-field">
    <div class="bir-presets">
      {foreach $bir.presets as $key => $preset}
        <button type="submit" name="preset" value="{$key|escape:'htmlall':'UTF-8'}" class="btn {if $f.preset == $key}btn-primary{else}btn-default{/if}">{$preset.label|escape:'htmlall':'UTF-8'}</button>
      {/foreach}
    </div>
    <div class="bir-fields">
      <label>{l s='From' mod='buhocinvoicereport'} <input type="date" name="from" value="{$f.from|escape:'htmlall':'UTF-8'}" class="form-control"></label>
      <label>{l s='To' mod='buhocinvoicereport'} <input type="date" name="to" value="{$f.to|escape:'htmlall':'UTF-8'}" class="form-control"></label>
      <label>{l s='Period by' mod='buhocinvoicereport'}
        <select name="basis" class="form-control">
          <option value="invoice"{if $f.basis == 'invoice'} selected{/if}>{l s='Date of the invoice' mod='buhocinvoicereport'}</option>
          <option value="order"{if $f.basis == 'order'} selected{/if}>{l s='Date of the order' mod='buhocinvoicereport'}</option>
        </select>
      </label>
      {if $bir.multishop}
        <fieldset class="bir-shops">
          <legend>{l s='Shops' mod='buhocinvoicereport'}</legend>
          {foreach $bir.shops as $shop}
            <label class="bir-check"><input type="checkbox" name="shops[]" value="{$shop.id|intval}"{if $shop.checked} checked{/if}> {$shop.name|escape:'htmlall':'UTF-8'}</label>
          {/foreach}
        </fieldset>
      {/if}
      <button type="submit" class="btn btn-primary bir-show"><i class="material-icons">refresh</i> {l s='Show report' mod='buhocinvoicereport'}</button>
    </div>
    {if $bir.report}
      <div class="bir-export">
        <span class="bir-export-label">{l s='Download for the accountant' mod='buhocinvoicereport'}</span>
        <button type="submit" name="export" value="xlsx" class="btn btn-default"><i class="material-icons">grid_on</i> Excel</button>
        <label class="bir-check bir-lines"><input type="checkbox" name="lines" value="1"{if $bir.lines_default} checked{/if}> {l s='with line detail' mod='buhocinvoicereport'}</label>
        <button type="submit" name="export" value="pdf" class="btn btn-default"><i class="material-icons">picture_as_pdf</i> PDF</button>
        <span class="bir-csv">
          <select name="report" class="form-control" aria-label="{l s='Report for the CSV file' mod='buhocinvoicereport'}">
            {foreach $bir.report.csv_reports as $item}
              <option value="{$item.key|escape:'htmlall':'UTF-8'}">{$item.label|escape:'htmlall':'UTF-8'}</option>
            {/foreach}
          </select>
          <button type="submit" name="export" value="csv" class="btn btn-default"><i class="material-icons">description</i> CSV</button>
        </span>
      </div>
    {/if}
  </form>

  {if $bir.error}
    <div class="alert alert-danger">{l s='The report could not be calculated:' mod='buhocinvoicereport'} {$bir.error|escape:'htmlall':'UTF-8'}</div>
  {/if}

  {if $bir.report}
    {assign var=r value=$bir.report}
    {assign var=c value=$r.counts}
    <p class="bir-period"><strong>{$r.period_label|escape:'htmlall':'UTF-8'}</strong> · {$r.shops_label|escape:'htmlall':'UTF-8'} · {l s='amounts in' mod='buhocinvoicereport'} {$r.currency|escape:'htmlall':'UTF-8'}</p>

    <nav class="bir-tabs" role="tablist">
      <button type="button" role="tab" data-tab="summary">{l s='Summary' mod='buhocinvoicereport'}</button>
      <button type="button" role="tab" data-tab="invoices">{l s='Invoices' mod='buhocinvoicereport'} <span class="bir-badge">{$r.tabs.invoices.count|intval}</span></button>
      <button type="button" role="tab" data-tab="slips">{l s='Credit slips' mod='buhocinvoicereport'} <span class="bir-badge">{$r.tabs.slips.count|intval}</span></button>
      <button type="button" role="tab" data-tab="countries">{l s='By country' mod='buhocinvoicereport'}</button>
      {if isset($r.tabs.lines)}<button type="button" role="tab" data-tab="lines">{l s='Lines' mod='buhocinvoicereport'}</button>{/if}
      <button type="button" role="tab" data-tab="checks">{l s='Checks' mod='buhocinvoicereport'}
        {if $c.error}<span class="bir-badge bir-error">{$c.error|intval}</span>{/if}
        {if $c.warning}<span class="bir-badge bir-warning">{$c.warning|intval}</span>{/if}
        {if !$c.error && !$c.warning}<span class="bir-badge bir-ok">✓</span>{/if}
      </button>
      <button type="button" role="tab" data-tab="ai">{l s='AI and Claude' mod='buhocinvoicereport'}</button>
      <button type="button" role="tab" data-tab="history">{l s='Downloads' mod='buhocinvoicereport'}</button>
    </nav>

    <section class="bir-pane" data-pane="summary">
      <div class="bir-kpis">
        {foreach $r.kpis as $kpi}
          <div class="bir-kpi"><span class="bir-kpi-label">{$kpi.label|escape:'htmlall':'UTF-8'}</span><span class="bir-kpi-value">{$kpi.value|escape:'htmlall':'UTF-8'}</span>{if $kpi.sub}<span class="bir-kpi-sub">{l s='total' mod='buhocinvoicereport'} {$kpi.sub|escape:'htmlall':'UTF-8'}</span>{/if}</div>
        {/foreach}
      </div>
      <div class="bir-grid">
        <div class="bir-card">
          <h2><i class="material-icons">percent</i> {l s='VAT by rate' mod='buhocinvoicereport'}</h2>
          <p class="bir-help">{l s='Invoices minus credit slips: the figures the accountant checks for the VAT return.' mod='buhocinvoicereport'}</p>
          {include file='./table.tpl' table=$r.vat}
        </div>
        <div class="bir-card">
          <h2><i class="material-icons">fact_check</i> {l s='Checks' mod='buhocinvoicereport'}</h2>
          <div class="bir-counts">
            <span class="bir-count bir-error"><strong>{$c.error|intval}</strong> {l s='errors' mod='buhocinvoicereport'}</span>
            <span class="bir-count bir-warning"><strong>{$c.warning|intval}</strong> {l s='warnings' mod='buhocinvoicereport'}</span>
            <span class="bir-count bir-info"><strong>{$c.info|intval}</strong> {l s='notes' mod='buhocinvoicereport'}</span>
            <span class="bir-count bir-ok"><strong>{$c.ok|intval}</strong> {l s='correct' mod='buhocinvoicereport'}</span>
          </div>
          <ul class="bir-check-summary">
            {foreach $r.checks as $check}
              {if $check.count > 0}<li class="bir-{$check.level|escape:'htmlall':'UTF-8'}"><span class="bir-dot"></span>{$check.title|escape:'htmlall':'UTF-8'} <strong>{$check.count|intval}</strong></li>{/if}
            {/foreach}
          </ul>
          <p><button type="button" class="btn btn-default bir-go" data-tab="checks">{l s='See the checks' mod='buhocinvoicereport'}</button> <button type="button" class="btn btn-default bir-go" data-tab="ai"><i class="material-icons">auto_awesome</i> {l s='Explain them with AI' mod='buhocinvoicereport'}</button></p>
          <h3>{l s='Numbering' mod='buhocinvoicereport'}</h3>
          {if $r.series}
            <ul class="bir-series">
              {foreach $r.series as $s}<li><code>{$s.series|escape:'htmlall':'UTF-8'}</code> {l s='%d invoices' sprintf=[$s.invoices] mod='buhocinvoicereport'}: <strong>{$s.first|escape:'htmlall':'UTF-8'}</strong> → <strong>{$s.last|escape:'htmlall':'UTF-8'}</strong></li>{/foreach}
            </ul>
          {else}
            <p class="bir-empty">{l s='No invoices in this period.' mod='buhocinvoicereport'}</p>
          {/if}
          {if $r.multi_currency}<p class="bir-help">{l s='There are invoices in several currencies. Every amount is converted to the default currency with the exchange rate of each order.' mod='buhocinvoicereport'}</p>{/if}
        </div>
      </div>
    </section>

    <section class="bir-pane" data-pane="invoices">
      <div class="bir-card">
        <p class="bir-help">{l s='The VAT breakdown of each invoice is calculated as in the PDF invoice of PrestaShop. The Excel file has a base and a VAT column for every rate, the address and the payment.' mod='buhocinvoicereport'}</p>
        {include file='./table.tpl' table=$r.tabs.invoices}
      </div>
    </section>

    <section class="bir-pane" data-pane="slips">
      <div class="bir-card">
        <p class="bir-help">{l s='Credit slips correct an invoice: amounts are negative and are subtracted in the VAT summary.' mod='buhocinvoicereport'}</p>
        {include file='./table.tpl' table=$r.tabs.slips}
      </div>
    </section>

    <section class="bir-pane" data-pane="countries">
      <div class="bir-card">
        <p class="bir-help">{l s='Net of credit slips. EU sales are split between businesses with a VAT number and consumers (one-stop shop, OSS). For Spanish shops, the Canary Islands, Ceuta and Melilla appear apart.' mod='buhocinvoicereport'}</p>
        {include file='./table.tpl' table=$r.tabs.countries}
      </div>
    </section>

    {if isset($r.tabs.lines)}
      <section class="bir-pane" data-pane="lines">
        <div class="bir-card">
          <p class="bir-help">{l s='One row per product of each invoice, before the discounts of the whole order.' mod='buhocinvoicereport'}</p>
          {include file='./table.tpl' table=$r.tabs.lines}
        </div>
      </section>
    {/if}

    <section class="bir-pane" data-pane="checks">
      {foreach $r.checks as $check}
        <details class="bir-card bir-checkitem bir-{$check.level|escape:'htmlall':'UTF-8'}"{if $check.count > 0 && $check.level != 'info'} open{/if}>
          <summary><span class="bir-level">{$check.level_label|escape:'htmlall':'UTF-8'}</span> <strong>{$check.title|escape:'htmlall':'UTF-8'}</strong> {if $check.count > 0}<span class="bir-badge">{$check.count|intval}</span>{/if}</summary>
          <p class="bir-help">{$check.help|escape:'htmlall':'UTF-8'}</p>
          {if $check.items}
            <table class="table bir-table">
              <tbody>
                {foreach $check.items as $item}
                  <tr><td class="bir-doc">{if $item.url}<a href="{$item.url|escape:'htmlall':'UTF-8'}" target="_blank" rel="noopener">{$item.label|escape:'htmlall':'UTF-8'}</a>{else}{$item.label|escape:'htmlall':'UTF-8'}{/if}</td><td>{$item.text|escape:'htmlall':'UTF-8'}</td></tr>
                {/foreach}
              </tbody>
            </table>
            {if $check.more > 0}<p class="bir-help">{l s='… and %d more. The Excel file has the same list.' sprintf=[$check.more] mod='buhocinvoicereport'}</p>{/if}
          {elseif $check.count == 0}
            <p class="bir-empty">{l s='Nothing found.' mod='buhocinvoicereport'}</p>
          {/if}
        </details>
      {/foreach}
    </section>
  {/if}

  <section class="bir-pane" data-pane="ai">
    {assign var=ai value=$bir.ai}
    <div class="bir-grid">
      <div class="bir-card">
        <h2><i class="material-icons">auto_awesome</i> {l s='Explain the checks with %s' sprintf=[$ai.label] mod='buhocinvoicereport'}</h2>
        <p class="bir-help">{l s='%1$s reads the totals and the findings of this period, tells you what each one means and how to fix it, and writes the email to your accountant. The figures come from your database: %1$s does not calculate them.' sprintf=[$ai.label] mod='buhocinvoicereport'}</p>
        {if !$ai.supported}
          {if $ai.provider == 'openai'}
            <div class="alert alert-warning">{l s='ChatGPT needs the cURL extension of PHP. The report and the files work without it.' mod='buhocinvoicereport'}</div>
          {else}
            <div class="alert alert-warning">{l s='Claude needs PHP 8.1 or later. You can choose ChatGPT in the AI settings, which works with your PHP. The report and the files work without AI.' mod='buhocinvoicereport'}</div>
          {/if}
        {elseif !$ai.has_key}
          <div class="alert alert-info">{l s='Add a %s API key in the AI settings to use it.' sprintf=[$ai.company] mod='buhocinvoicereport'}{if $ai.provider == 'anthropic'} {l s='If you already use OpenAI, you can choose ChatGPT in the same settings.' mod='buhocinvoicereport'}{/if}</div>
        {elseif !$bir.can_edit}
          <div class="alert alert-info">{l s='To use the AI, your profile needs the edit permission on this tab.' mod='buhocinvoicereport'}</div>
        {elseif $bir.report}
          <button type="button" class="btn btn-primary bir-explain" data-url="{$bir.ajax_url|escape:'htmlall':'UTF-8'}" data-working="{l s='%s is reading the report…' sprintf=[$ai.label] mod='buhocinvoicereport'}"><i class="material-icons">auto_awesome</i> {l s='Explain this period' mod='buhocinvoicereport'}</button>
          <p class="bir-help bir-privacy">{if $bir.personal}{l s='%s will receive the names and tax IDs that appear in the findings.' sprintf=[$ai.label] mod='buhocinvoicereport'}{else}{l s='%s receives invoice numbers, amounts and countries, without names, addresses or tax IDs.' sprintf=[$ai.label] mod='buhocinvoicereport'}{/if}</p>
        {/if}
        <div class="bir-ai-result" hidden>
          <div class="bir-ai-error alert alert-danger" hidden></div>
          <div class="bir-ai-ok" hidden>
            <p class="bir-ai-summary"></p>
            <ol class="bir-ai-issues" data-high="{l s='high priority' mod='buhocinvoicereport'}" data-medium="{l s='medium priority' mod='buhocinvoicereport'}" data-low="{l s='low priority' mod='buhocinvoicereport'}"></ol>
            <h3>{l s='Email to the accountant' mod='buhocinvoicereport'}</h3>
            <input type="text" class="form-control bir-ai-subject" readonly aria-label="{l s='Subject' mod='buhocinvoicereport'}">
            <textarea class="form-control bir-ai-email" rows="12" readonly aria-label="{l s='Email' mod='buhocinvoicereport'}"></textarea>
            <p><button type="button" class="btn btn-default bir-copy" data-done="{l s='Copied' mod='buhocinvoicereport'}"><i class="material-icons">content_copy</i> {l s='Copy the email' mod='buhocinvoicereport'}</button></p>
            <p class="bir-help">{l s='Review the text before sending it: the AI can make mistakes, and tax questions must be confirmed with your accountant.' mod='buhocinvoicereport'}</p>
          </div>
        </div>
      </div>
      <div class="bir-card">
        {include file='./tarjeta-gasto.tpl' usage=$ai.usage provider_name=$ai.company}
        <form method="post" action="{$bir.action|escape:'htmlall':'UTF-8'}&amp;token={$bir.token|escape:'htmlall':'UTF-8'}&amp;tab=ai" class="bir-settings">
          <h3>{l s='AI settings' mod='buhocinvoicereport'}</h3>
          <label for="bir-provider">{l s='AI provider' mod='buhocinvoicereport'}</label>
          <select id="bir-provider" name="BUHOCINVREP_AI_PROVIDER" class="form-control bir-provider"{if !$bir.can_edit} disabled{/if}>
            {foreach $ai.providers as $p}<option value="{$p.id|escape:'htmlall':'UTF-8'}"{if $p.id == $ai.provider} selected{/if}>{if $p.id == 'anthropic'}{l s='Claude (Anthropic), recommended' mod='buhocinvoicereport'}{else}{l s='ChatGPT (OpenAI), second option' mod='buhocinvoicereport'}{/if}</option>{/foreach}
          </select>
          <p class="bir-help">{l s='We work with Claude and recommend it. If you already pay for OpenAI, you can use ChatGPT instead.' mod='buhocinvoicereport'}</p>
          {foreach $ai.providers as $p}
            <fieldset class="bir-provider-box" data-provider="{$p.id|escape:'htmlall':'UTF-8'}">
              <legend>{$p.label|escape:'htmlall':'UTF-8'} ({$p.company|escape:'htmlall':'UTF-8'})</legend>
              <label for="bir-key-{$p.id|escape:'htmlall':'UTF-8'}">{l s='%s API key' sprintf=[$p.company] mod='buhocinvoicereport'}</label>
              <input type="password" id="bir-key-{$p.id|escape:'htmlall':'UTF-8'}" name="{$p.key_field|escape:'htmlall':'UTF-8'}" class="form-control" autocomplete="off" placeholder="{if $p.own_key}{$p.own_key|escape:'htmlall':'UTF-8'}{elseif $p.id == 'anthropic'}sk-ant-…{else}sk-…{/if}"{if !$bir.can_edit} disabled{/if}>
              {if $p.unreadable}<p class="bir-warning-text">{l s='The saved key cannot be read, because the encryption key of the shop has changed. Enter it again.' mod='buhocinvoicereport'}</p>{/if}
              {if $p.own_key || $p.unreadable}
                <label class="bir-check"><input type="checkbox" name="delete_key_{$p.id|escape:'htmlall':'UTF-8'}" value="1"> {l s='Delete the key of this module' mod='buhocinvoicereport'}</label>
              {elseif $p.shared_from}
                <p class="bir-help">{l s='Using the key of the module «%s». Write another one here to use a key of its own.' sprintf=[$p.shared_from] mod='buhocinvoicereport'}</p>
              {elseif $p.id == 'anthropic'}
                <p class="bir-help">{l s='Create it in platform.claude.com › API keys. If another Buhoc module has one, it is used automatically.' mod='buhocinvoicereport'}</p>
              {else}
                <p class="bir-help">{l s='Create it in platform.openai.com › API keys. If another Buhoc module has one, it is used automatically.' mod='buhocinvoicereport'}</p>
              {/if}
              {if !$p.supported && $p.id == 'anthropic'}<p class="bir-warning-text">{l s='Claude needs PHP 8.1 or later.' mod='buhocinvoicereport'}</p>{/if}
              <label for="bir-model-{$p.id|escape:'htmlall':'UTF-8'}">{l s='Model' mod='buhocinvoicereport'}</label>
              <select id="bir-model-{$p.id|escape:'htmlall':'UTF-8'}" name="{$p.model_field|escape:'htmlall':'UTF-8'}" class="form-control"{if !$bir.can_edit} disabled{/if}>
                {foreach $p.models as $model}<option value="{$model.id|escape:'htmlall':'UTF-8'}"{if $model.id == $p.model} selected{/if}>{$model.label|escape:'htmlall':'UTF-8'}</option>{/foreach}
              </select>
            </fieldset>
          {/foreach}
          <label for="bir-budget">{l s='Monthly budget in dollars (0 = no limit)' mod='buhocinvoicereport'}</label>
          <input type="number" id="bir-budget" name="BUHOCINVREP_AI_BUDGET" min="0" step="1" value="{$ai.budget|floatval}" class="form-control"{if !$bir.can_edit} disabled{/if}>
          <h3>{l s='Report settings' mod='buhocinvoicereport'}</h3>
          <label class="bir-check"><input type="checkbox" name="BUHOCINVREP_LINES" value="1"{if $bir.lines_default} checked{/if}{if !$bir.can_edit} disabled{/if}> {l s='Show the line detail and include it in the Excel file' mod='buhocinvoicereport'}</label>
          <label class="bir-check"><input type="checkbox" name="BUHOCINVREP_PERSONAL" value="1"{if $bir.personal} checked{/if}{if !$bir.can_edit} disabled{/if}> {l s='Send customer names and tax IDs to the AI' mod='buhocinvoicereport'}</label>
          <p class="bir-help">{l s='Off by default, for the explanation and for the MCP tools. The files for the accountant always have every datum.' mod='buhocinvoicereport'}</p>
          {if $bir.can_edit}<button type="submit" name="submitBuhocinvrepSettings" value="1" class="btn btn-primary">{l s='Save' mod='buhocinvoicereport'}</button>{/if}
        </form>
      </div>
    </div>

    <div class="bir-card">
      {assign var=st value=$bir.mcp}
      <h2><i class="material-icons">hub</i> {l s='Ask about your invoices from Claude (or ChatGPT)' mod='buhocinvoicereport'}</h2>
      <p class="bir-help">{l s='With PrestaShop MCP Server, the official module, Claude can consult the invoices of the shop from Claude Desktop or claude.ai: «how much VAT do I have to pay this quarter?», «which invoices have a problem?». It also works with ChatGPT and other MCP-compatible assistants, if the MCP server of the shop is published over HTTPS. The tools are read-only.' mod='buhocinvoicereport'}</p>
      <p>
        <strong>PrestaShop MCP Server:</strong>
        {if !$st.compatible}<span class="bir-warning-text">{l s='needs PrestaShop 8.2 and PHP 8.1' mod='buhocinvoicereport'}</span>
        {elseif !$st.installed}<span class="bir-warning-text">{l s='not installed' mod='buhocinvoicereport'}</span>
        {elseif !$st.enabled}<span class="bir-warning-text">{l s='disabled' mod='buhocinvoicereport'}</span>
        {elseif !$st.started}<span class="bir-warning-text">{l s='stopped' mod='buhocinvoicereport'}</span>
        {else}<span class="bir-ok-text">{l s='running' mod='buhocinvoicereport'}</span>{/if}
        {if $st.enabled} · {l s='tools of this module:' mod='buhocinvoicereport'} <strong>{$st.features|intval}</strong>{/if}
        {if $st.config_url} · <a href="{$st.config_url|escape:'htmlall':'UTF-8'}">{l s='configuration' mod='buhocinvoicereport'}</a>{/if}
      </p>
      {if $st.enabled && (!$st.registered || $st.features == 0) && $bir.can_edit}
        <form method="post" action="{$bir.action|escape:'htmlall':'UTF-8'}&amp;token={$bir.token|escape:'htmlall':'UTF-8'}&amp;tab=ai">
          <input type="hidden" name="BUHOCINVREP_AI_BUDGET" value="{$ai.budget|floatval}">
          <input type="hidden" name="BUHOCINVREP_LINES" value="{if $bir.lines_default}1{else}0{/if}">
          <input type="hidden" name="BUHOCINVREP_PERSONAL" value="{if $bir.personal}1{else}0{/if}">
          <input type="hidden" name="register_mcp" value="1">
          <button type="submit" name="submitBuhocinvrepSettings" value="1" class="btn btn-default">{l s='Register the tools' mod='buhocinvoicereport'}</button>
        </form>
      {/if}
      <p class="bir-tools-inline">{foreach $bir.tools as $tool}<code>buhocinvoicereport-{$tool|escape:'htmlall':'UTF-8'}</code> {/foreach}</p>
      <p class="bir-help">{l s='Ready-made prompts:' mod='buhocinvoicereport'} {foreach $bir.prompts as $prompt}<code>buhocinvoicereport-{$prompt|escape:'htmlall':'UTF-8'}</code> {/foreach}</p>
      <p><a href="{$bir.guide_url|escape:'htmlall':'UTF-8'}" target="_blank" rel="noopener noreferrer" class="btn btn-default"><i class="material-icons">menu_book</i> {l s='Step-by-step guide' mod='buhocinvoicereport'}</a></p>
    </div>
  </section>

  <section class="bir-pane" data-pane="history">
    <div class="bir-card">
      <h2><i class="material-icons">history</i> {l s='Last downloads' mod='buhocinvoicereport'}</h2>
      <p class="bir-help">{l s='Who downloaded which period. The files are generated when requested and are not kept on the server.' mod='buhocinvoicereport'}</p>
      {if $bir.history}
        <table class="table bir-table">
          <thead><tr><th>{l s='Date' mod='buhocinvoicereport'}</th><th>{l s='Employee' mod='buhocinvoicereport'}</th><th>{l s='File' mod='buhocinvoicereport'}</th><th>{l s='Period' mod='buhocinvoicereport'}</th><th class="text-right">{l s='Invoices' mod='buhocinvoicereport'}</th></tr></thead>
          <tbody>
            {foreach $bir.history as $row}
              <tr><td>{$row.when|escape:'htmlall':'UTF-8'}</td><td>{$row.employee|escape:'htmlall':'UTF-8'}</td><td>{$row.format|upper|escape:'htmlall':'UTF-8'}{if $row.report_label} · {$row.report_label|escape:'htmlall':'UTF-8'}{/if}</td><td>{$row.period|escape:'htmlall':'UTF-8'}</td><td class="text-right">{$row.invoices|intval}</td></tr>
            {/foreach}
          </tbody>
        </table>
      {else}
        <p class="bir-empty">{l s='No downloads yet.' mod='buhocinvoicereport'}</p>
      {/if}
    </div>
  </section>

  <p class="bir-disclaimer">{l s='This report prepares the data for your accountant. It does not replace VeriFactu or any tax software, and it does not file any tax return.' mod='buhocinvoicereport'}</p>

  {include file='./pie-buhoc.tpl' buhoc_pie=$bir.pie}
</div>
