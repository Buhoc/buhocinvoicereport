{* Pie común de los paneles de los módulos Buhoc. Cada módulo lo copia en
   views/templates/admin/pie-buhoc.tpl y lo incluye al final de su página de configuración.
   Variable $buhoc_pie (ver buhoc-comun/README.md):
     by       «Desarrollado por» / «Developed by» (traducido por el módulo)
     name     nombre corto del módulo, por ejemplo «Feed de compras con IA»
     version  versión del módulo
     guides   lista de guías que existen: [[label => «Guía (ES)», url => …/docs/readme_es.pdf], …]
   Todos los enlaces abren en pestaña nueva. *}
<footer class="buhoc-pie">
  {$buhoc_pie.by|escape:'html':'UTF-8'} <a class="buhoc-pie__marca" href="https://www.buhoc.com/" target="_blank" rel="noopener noreferrer">Buhoc</a>
  · {$buhoc_pie.name|escape:'html':'UTF-8'} {$buhoc_pie.version|escape:'html':'UTF-8'}
  {foreach from=$buhoc_pie.guides item=guide}
    · <a class="buhoc-pie__guia" href="{$guide.url|escape:'html':'UTF-8'}" target="_blank" rel="noopener noreferrer">{$guide.label|escape:'html':'UTF-8'}</a>
  {/foreach}
</footer>
