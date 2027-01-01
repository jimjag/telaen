{* A message in a list. row: uidl, ix, readlink, the keys of rowState(), and what the columns show.
   check: with a checkbox. folderName: shown, with row.folderlink, in the place of the size. *}
{include file="default/text.tpl"}
{assign var="statusIcons" value=["unread" => "bi-envelope-fill", "answered" => "bi-reply-fill", "forwarded" => "bi-forward-fill", "read" => "bi-envelope-open"]}
{assign var="statusTexts" value=["unread" => $smLabel.msg_one_unread, "answered" => $smLabel.reply_mnu, "forwarded" => $smLabel.forward_mnu, "read" => ""]}
{function name="tl_mark"}<i class="bi {$icon}"{if $text} role="img" title="{$text|escape:"html":"ISO-8859-1"}" aria-label="{$text|escape:"html":"ISO-8859-1"}"{else} aria-hidden="true"{/if}></i>{/function}
{* a text of odd characters alone is blank only after tl_plain, so the default comes last *}
{function name="tl_or"}{capture assign="plain"}{call tl_plain text=$text}{/capture}{if $plain === "" || $plain === " "}{$none|escape:"html":"ISO-8859-1"}{else}{$plain}{/if}{/function}
{if $smFolder eq "sent" && $folderName === ""}
{capture assign="who"}{tl_or text=$row.to none=$smLabel.no_recipient_text}{/capture}
{assign var="whoLink" value=$row.composelinksent}
{else}
{capture assign="who"}{tl_or text=$row.from none=$smLabel.no_sender_text}{/capture}
{assign var="whoLink" value=$row.composelink}
{/if}
{capture assign="about"}{tl_or text=$row.subject none=$smLabel.no_subject_text}{/capture}
<li class="tl-msg{if $row.status eq "unread"} tl-unread{/if}" data-uidl="{$row.uidl|escape:"html"}" data-ix="{$row.ix}">
  {if $check}<span class="tl-msg-check"><input class="form-check-input" type="checkbox" name="msg_{$row.uidl|escape:"html"}" value="1" aria-label="{$smLabel.select_one|escape:"html":"ISO-8859-1"}"></span>{/if}
  <span class="tl-msg-status">{tl_mark icon=$statusIcons[$row.status] text=$statusTexts[$row.status]}</span>
  <span class="tl-msg-from"><a href="{$whoLink|escape:"html"}" title="{$who}"><bdi>{$who}</bdi></a></span>
  <span class="tl-msg-subject">{if $smQuotaExceeded}<bdi>{$about}</bdi>{else}<a href="{$row.readlink|escape:"html"}" title="{$about}"><bdi>{$about}</bdi></a>{/if}</span>
  <span class="tl-msg-flags">{if $row.priority eq "high"}{tl_mark icon="bi-exclamation-lg" text="{$smLabel.priority_text}: {$smLabel.priority_high}"}{elseif $row.priority eq "low"}{tl_mark icon="bi-arrow-down" text="{$smLabel.priority_text}: {$smLabel.priority_low}"}{/if}{if $row.attach}{tl_mark icon="bi-paperclip" text=$smLabel.attach_hea|regex_replace:'/\s*:\s*$/':''}{/if}</span>
  <span class="tl-msg-date">{$row.date|date_format:$smLabel.date_format}</span>
  {if $folderName !== ""}<a class="tl-msg-folder" href="{$row.folderlink|escape:"html"}" title="{$folderName|escape:"html":"ISO-8859-1"}"><i class="bi bi-folder me-1"></i>{$folderName|escape:"html":"ISO-8859-1"}</a>{else}<span class="tl-msg-size">{$row.size}</span>{/if}
</li>
