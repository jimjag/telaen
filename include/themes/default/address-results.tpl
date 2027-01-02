{include file="default/shell-top.tpl" pageTitle=$smLabel.adr_title railActive="addressbook"}
{function name="tl_label"}{$text|escape:"html":"ISO-8859-1"}{/function}
{* smOpt is -1 for a card that cannot be read *}
{assign var="done" value=[1 => $smLabel.addr_saved, 2 => $smLabel.addr_added, 3 => $smLabel.addr_deleted]}
<div class="tl-panel-pad">
  <div class="tl-pagehead"><h1 class="tl-title">{tl_label text=$smLabel.adr_title}</h1></div>
  {if $smOpt gt 0}
  <div class="alert alert-success py-2 tl-form" role="status"><i class="bi bi-check-circle me-2"></i>{tl_label text=$done[$smOpt]}</div>
  {else}
  <div class="alert alert-danger py-2 tl-form" role="alert"><i class="bi bi-exclamation-triangle me-2"></i>{tl_label text=$smLabel.err_system_msg}</div>
  {/if}
  <a class="btn btn-outline-secondary" href="{$smGoBack|escape:"html"}">{tl_label text=$smLabel.adr_back}</a>
</div>
{include file="default/shell-bottom.tpl"}
