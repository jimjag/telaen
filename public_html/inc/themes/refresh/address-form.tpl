{include file="refresh/shell-top.tpl" pageTitle=$smLabel.adr_title railActive="addressbook"}
{function name="tl_label"}{$text|escape:"html":"ISO-8859-1"}{/function}
{* A value that is not UTF-8 has to come out blank: addressbook.php then keeps the old one when the form is saved. *}
{function name="tl_input" mode="" more=""}
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="a_{$field}">{tl_label text=$label}</label><div class="col-sm-7"><input class="form-control" id="a_{$field}" type="text" name="{$field}" value="{$value|escape:"html"}"{if $mode} inputmode="{$mode}"{/if}{$more}></div></div>
{/function}
<div class="tl-panel-pad">
  <div class="tl-pagehead"><h1 class="tl-title">{tl_label text=$smLabel.adr_title}</h1></div>
  <form class="tl-form" name="form1" method="post" action="addressbook.php?token={$smToken}">
    <input type="hidden" name="id" value="{$smAddrID|escape:"html"}">
    <input type="hidden" name="opt" value="{$smOpt|escape:"html"}">
    {if $smPag gt 1}<input type="hidden" name="pag" value="{$smPag}">{/if}
{tl_input field="name" label=$smLabel.adr_name value=$smAddrName}
{tl_input field="email" label=$smLabel.adr_email value=$smAddrEmail mode="email" more=' autocapitalize="none" spellcheck="false"'}
{tl_input field="street" label=$smLabel.adr_street value=$smAddrStreet}
{tl_input field="city" label=$smLabel.adr_city value=$smAddrCity}
{tl_input field="state" label=$smLabel.adr_state value=$smAddrState more=' maxlength="2"'}
{tl_input field="work" label=$smLabel.adr_work value=$smAddrWork}
{tl_input field="phone" label=$smLabel.adr_phone value=$smAddrPhone mode="tel"}
{tl_input field="cell" label=$smLabel.adr_cell value=$smAddrCell mode="tel"}
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="a_note">{tl_label text=$smLabel.adr_note}</label><div class="col-sm-7"><textarea class="form-control" id="a_note" name="note" rows="5">{$smAddrNote|escape:"html"}</textarea></div></div>
    <div class="mt-4 d-flex flex-wrap gap-2"><button class="btn btn-primary" type="submit">{tl_label text=$smLabel.adr_save}</button><a class="btn btn-outline-secondary" href="{$smGoBack|escape:"html"}">{tl_label text=$smLabel.adr_back}</a></div>
  </form>
</div>
{include file="refresh/shell-bottom.tpl"}
