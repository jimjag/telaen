{include file="refresh/shell-top.tpl" pageTitle=$smLabel.adr_title railActive="addressbook"}
{include file="refresh/text.tpl"}
{function name="tl_label"}{$text|escape:"html":"ISO-8859-1"}{/function}
{function name="tl_detail"}
    <div class="row mb-3"><dt class="col-sm-5 fw-normal text-secondary">{tl_label text=$label}</dt><dd class="col-sm-7 mb-0 text-break">{call tl_plain text=$text|default:""}</dd></div>
{/function}
<div class="tl-panel-pad">
  <div class="tl-pagehead"><h1 class="tl-title">{tl_label text=$smLabel.adr_title}</h1></div>
  <dl class="tl-form mb-0">
{tl_detail label=$smLabel.adr_name text=$smAddrName}
{tl_detail label=$smLabel.adr_email text=$smAddrEmail}
{tl_detail label=$smLabel.adr_street text=$smAddrStreet}
{tl_detail label=$smLabel.adr_city text=$smAddrCity}
{tl_detail label=$smLabel.adr_state text=$smAddrState}
{tl_detail label=$smLabel.adr_work text=$smAddrWork}
{tl_detail label=$smLabel.adr_phone text=$smAddrPhone}
{tl_detail label=$smLabel.adr_cell text=$smAddrCell}
{tl_detail label=$smLabel.adr_note text=$smAddrNote}
  </dl>
  <div class="mt-4"><a class="btn btn-outline-secondary" href="{$smGoBack|escape:"html"}">{tl_label text=$smLabel.adr_back}</a></div>
</div>
{include file="refresh/shell-bottom.tpl"}
