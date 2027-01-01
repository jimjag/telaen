{include file="refresh/shell-top.tpl" pageTitle=$smLabel.adr_title railActive="addressbook"}
{include file="refresh/text.tpl"}
{function name="tl_label"}{$text|escape:"html":"ISO-8859-1"}{/function}
{function name="tl_act"}<a class="tl-iconbtn d-inline-flex" href="{$link|escape:"html"}" title="{tl_label text=$text}" aria-label="{tl_label text=$text}"><i class="bi {$icon}"></i></a>{/function}
{* the links that come back to the list name its page *}
{$onPage = ""}{if $smPag gt 1}{$onPage = "&pag="|cat:$smPag}{/if}
<div class="tl-panel-pad">
  <div class="tl-pagehead"><h1 class="tl-title">{tl_label text=$smLabel.adr_title}</h1>
    <a class="btn btn-primary" href="{$smNew|cat:$onPage|escape:"html"}"><i class="bi bi-person-plus me-1"></i>{tl_label text=$smLabel.adr_new_entry}</a></div>
  {if $smRows}
  <div class="table-responsive">
  <table class="table tl-table tl-contacts">
    <thead><tr><th scope="col">{tl_label text=$smLabel.adr_name_hea}</th><th scope="col">{tl_label text=$smLabel.adr_email_hea}</th><th scope="col" class="tl-acts">{tl_label text=$smLabel.adr_edit_hea} / {tl_label text=$smLabel.adr_expo_hea} / {tl_label text=$smLabel.adr_dele_hea}</th></tr></thead>
    <tbody>
      {foreach $smRows as $c}
      {* a name of odd characters alone is blank only after tl_plain *}
      {capture assign="mail"}{call tl_plain text=$c.email}{/capture}
      {capture assign="who"}{call tl_plain text=$c.name}{/capture}
      {if $who === "" || $who === " "}{$who = $mail}{/if}
      {if $who === "" || $who === " "}{$who = "?"}{/if}
      <tr>
        <td><a class="tl-rowlink" href="{$c.viewlink|cat:$onPage|escape:"html"}">{$who}</a></td>
        <td>{if $mail !== "" && $mail !== " "}<a class="tl-mail" href="{$c.composelink|escape:"html"}">{$mail}</a>{/if}</td>
        <td class="tl-acts">{tl_act link=$c.editlink|cat:$onPage text=$smLabel.adr_edit_hea icon="bi-pencil"}{tl_act link=$c.exportlink text=$smLabel.adr_expo_hea icon="bi-person-vcard"}{tl_act link=$c.dellink|cat:$onPage text=$smLabel.adr_dele_hea icon="bi-trash3"}</td>
      </tr>
      {/foreach}
    </tbody>
  </table>
  </div>
  {include file="refresh/pager.tpl"}
  {/if}
</div>
{include file="refresh/shell-bottom.tpl"}
