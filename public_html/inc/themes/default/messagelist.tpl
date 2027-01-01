{include file="default/shell-top.tpl" pageTitle=$smLabel.messages_to|cat:$smUserEmail railActive="folder"}
{assign var="colon" value='/\s*(:|：)\s*$/'}
{assign var="sortTexts" value=["fromname" => $smLabel.from_hea|regex_replace:$colon:'', "toname" => $smLabel.to_hea|regex_replace:$colon:'', "subject" => $smLabel.subject_hea|regex_replace:$colon:'', "date" => $smLabel.date_hea|regex_replace:$colon:'', "size" => $smLabel.size_hea|regex_replace:$colon:'']}
{assign var="sortArrow" value="bi-arrow-down"}
{if $smSortOrder eq "ASC"}{assign var="sortArrow" value="bi-arrow-up"}{/if}
{function name="tl_label"}{$text|escape:"html":"ISO-8859-1"}{/function}
{function name="tl_refresh"}<a class="tl-tool" href="{$smRefreshLink|escape:"html"}" title="{tl_label text=$smLabel.refresh_mnu}" aria-label="{tl_label text=$smLabel.refresh_mnu}"><i class="bi bi-arrow-clockwise"></i><span class="d-none d-md-inline">{tl_label text=$smLabel.refresh_mnu}</span></a>{/function}
{function name="tl_action"}<button class="tl-tool{if $value eq "delete"} tl-tool-danger{/if}" type="submit" name="decision" value="{$value}" title="{tl_label text=$text}" aria-label="{tl_label text=$text}"><i class="bi {$icon}"></i><span class="d-none d-md-inline">{tl_label text=$text}</span></button>{/function}
{function name="tl_step"}{if $link}<a class="tl-iconbtn" href="{$link|escape:"html"}" title="{tl_label text=$text}" aria-label="{tl_label text=$text}"><i class="bi {$icon}"></i></a>{else}<span class="tl-iconbtn text-secondary opacity-50" aria-hidden="true"><i class="bi {$icon}"></i></span>{/if}{/function}
{if $smNumMessages gt 0}
<form name="form1" action="process.php" method="post">
  <input type="hidden" name="folder" value="{$smFolder|escape:"html":"ISO-8859-1"}">
  <input type="hidden" name="pag" value="{$smPag}">
  <input type="hidden" name="start_pos" value="{$smStartPos}">
  <input type="hidden" name="end_pos" value="{$smEndPos}">
  <div class="tl-toolbar">
    <input class="form-check-input" type="checkbox" name="chkall" aria-label="{tl_label text=$smLabel.select_all}">
    {tl_refresh}
    <span class="tl-sep"></span>
    <span class="tl-selcount" hidden><i class="bi bi-check2-square me-1"></i><span data-tl-selcount>0</span></span>
    {* Enter in the form presses the first of these *}
    {tl_action value="mark" icon="bi-envelope-open" text=$smLabel.mark_selected_mnu}
    {tl_action value="unmark" icon="bi-envelope" text=$smLabel.unmark_selected_mnu}
    {tl_action value="delete" icon="bi-trash3" text=$smLabel.delete_selected_mnu}
    <div class="dropdown d-md-none">
      <button class="tl-tool dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="{tl_label text=$smLabel.sort_by}"><i class="bi bi-sort-down"></i></button>
      <ul class="dropdown-menu">
        {foreach $smSortLinks as $col => $link}
        {$sorted = $smSorted && $col eq $smSortColumn}
        <li><a class="dropdown-item{if $sorted} active{/if}" href="{$link|escape:"html"}"{if $sorted} aria-current="true"{/if}>{tl_label text=$sortTexts[$col]}{if $sorted} <i class="bi {$sortArrow}"></i>{/if}</a></li>
        {/foreach}
      </ul>
    </div>
    {if $smAvalFolders && !$smQuotaExceeded}
    <div class="input-group input-group-sm tl-move">
      <button class="btn btn-outline-secondary" type="submit" name="decision" value="move"><i class="bi bi-folder-symlink me-1"></i>{tl_label text=$smLabel.move_selected_mnu}</button>
      <select class="form-select" name="aval_folders" aria-label="{tl_label text=$smLabel.move_selected_mnu}">
        {foreach $smAvalFolders as $f}
        <option value="{$f.path|escape:"html":"ISO-8859-1"}">{$f.display|escape:"html":"ISO-8859-1"}</option>
        {/foreach}
      </select>
    </div>
    {/if}
    {if $smTotalPages gt 1}
    <div class="tl-toolbar-end d-none d-md-flex">
      <span>{$smPag} / {$smTotalPages}</span>
      {tl_step link=$smPrevLink icon="bi-chevron-left" text=$smLabel.previous_text}
      {tl_step link=$smNextLink icon="bi-chevron-right" text=$smLabel.next_text}
    </div>
    {/if}
  </div>
  {include file="default/quota.tpl"}
  <div class="tl-summary">
    <span>{tl_label text=$smLabel.msg_you_have} <b>{$smNumMessages}</b> {if $smNumMessages eq 1}{tl_label text=$smLabel.msg_message}{else}{tl_label text=$smLabel.msg_messages}{/if}, {if $smNumUnread eq 0}{tl_label text=$smLabel.msg_none_unread}{elseif $smNumUnread eq 1}<b>1</b> {tl_label text=$smLabel.msg_one_unread}{else}<b>{$smNumUnread}</b> {tl_label text=$smLabel.msg_more_unread}{/if} {tl_label text=$smLabel.msg_in_the_folder} <b>{$smBoxName|escape:"html":"ISO-8859-1"}</b></span>
    {if $smHaveSpam}<a href="process.php?folder=spam"><i class="bi bi-shield-exclamation me-1"></i>{tl_label text=$smLabel.have_spam}</a>{/if}
  </div>
  <div class="tl-msghead">
    <span></span><span></span>
    {foreach $smSortLinks as $col => $link}
    {$sorted = $smSorted && $col eq $smSortColumn}
    <a class="{if $sorted}tl-sorted{/if}{if $col eq "date" || $col eq "size"} text-end{/if}" href="{$link|escape:"html"}"{if $sorted} aria-sort="{if $smSortOrder eq "ASC"}ascending{else}descending{/if}"{/if}>{tl_label text=$sortTexts[$col]}{if $sorted} <i class="bi {$sortArrow}"></i>{/if}</a>
    {if $col eq "subject"}<span></span>{/if}
    {/foreach}
  </div>
  <ul class="tl-msgs">
  {foreach $smRows as $row}
  {include file="default/msgrow.tpl" row=$row check=true folderName=""}
  {/foreach}
  </ul>
  {include file="default/pager.tpl"}
</form>
{else}
<div class="tl-toolbar">{tl_refresh}</div>
{include file="default/quota.tpl"}
<div class="tl-panel-pad"><p class="text-secondary">{tl_label text=$smLabel.no_messages} <b>{$smBoxName|escape:"html":"ISO-8859-1"}</b></p></div>
{/if}
{include file="default/shell-bottom.tpl"}
