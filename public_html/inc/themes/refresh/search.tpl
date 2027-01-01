{include file="refresh/shell-top.tpl" pageTitle=$smLabel.sch_title railActive="search"}
{function name="tl_label"}{$text|escape:"html":"ISO-8859-1"}{/function}
{* for the strings that hold entities, a line break, or bold text (not always closed) in some languages *}
{function name="tl_sentence"}{$text|escape:"html":"ISO-8859-1":false|regex_replace:'/&lt;br\s*\/?&gt;/i':'<br>'|regex_replace:'/&lt;\/?b&gt;/i':''}{/function}
{function name="tl_field"}
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="{$field}">{tl_label text=$text}</label><div class="col-sm-7"><input class="form-control" id="{$field}" name="{$field}" type="text" maxlength="40" value="{$value|escape:"html"}"></div></div>
{/function}
<div class="tl-panel-pad pb-3">
  <div class="tl-pagehead"><h1 class="tl-title">{tl_label text=$smLabel.sch_title}</h1></div>
  <p class="text-secondary mb-3">{tl_sentence text=$smLabel.sch_information_text}</p>
  <form class="tl-form" action="search.php" method="post">
    {tl_field field="srcFrom" text=$smLabel.sch_from_hea value=$smInputFrom}
    {tl_field field="srcSubject" text=$smLabel.sch_subject_hea value=$smInputSubject}
    {tl_field field="srcBody" text=$smLabel.sch_body_hea value=$smInputBody}
    <div class="row"><div class="col-sm-7 offset-sm-5"><button class="btn btn-primary" type="submit"><i class="bi bi-search me-2"></i>{tl_label text=$smLabel.sch_title}</button></div></div>
  </form>
</div>
{if $smDoSearch}
{if $smRows}
{include file="refresh/quota.tpl"}
<div class="tl-msgs-search border-top">
  <div class="tl-msghead">
    <span></span><span>{tl_label text=$smLabel.sch_from_hea}</span><span>{tl_label text=$smLabel.sch_subject_hea}</span><span></span><span class="text-end">{tl_label text=$smLabel.sch_date_hea}</span><span>{tl_label text=$smLabel.sch_folder_hea}</span>
  </div>
  <ul class="tl-msgs">
  {foreach $smRows as $row}
  {include file="refresh/msgrow.tpl" row=$row check=false folderName=$row.foldername}
  {/foreach}
  </ul>
</div>
{else}
<div class="tl-panel-pad border-top"><p class="text-secondary mb-0">{tl_sentence text=$smLabel.sch_no_results}</p></div>
{/if}
{/if}
{include file="refresh/shell-bottom.tpl"}
