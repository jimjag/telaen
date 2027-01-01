{include file="refresh/shell-top.tpl" pageTitle=$smSubject|default:$smLabel.no_subject_text railActive="folder"}
{assign var="fileIcons" value=["application/pdf" => "bi-file-earmark-pdf", "application/zip" => "bi-file-earmark-zip", "application/vnd.oasis.opendocument.spreadsheet" => "bi-file-earmark-spreadsheet", "application/vnd.ms-excel" => "bi-file-earmark-spreadsheet", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" => "bi-file-earmark-spreadsheet", "image" => "bi-file-earmark-image", "text" => "bi-file-earmark-text", "audio" => "bi-file-earmark-music", "video" => "bi-file-earmark-play"]}
{include file="refresh/text.tpl"}
{function name="tl_address"}<bdi dir="ltr">{$before}{call tl_plain text=$mail}{$after}</bdi>{/function}
{function name="tl_who"}{if $p.name && $p.name === $p.mail}{tl_address mail=$p.mail before="" after=""}{else}<bdi>{call tl_plain text=$p.name|default:$none}</bdi>{/if}{/function}
<div class="tl-toolbar">
  <a class="tl-tool" href="{$smBackLink|escape:"html"}" title="{$smLabel.back_mnu|escape:"html":"ISO-8859-1"}"><i class="bi bi-arrow-left"></i><span class="d-none d-md-inline">{$smLabel.back_mnu}</span></a>
  <span class="tl-sep"></span>
  <form class="tl-readform" action="newmsg.php" method="post">
    <input type="hidden" name="folder" value="{$smFolder|escape:"html":"ISO-8859-1"}">
    <input type="hidden" name="uidl" value="{$smUidl|escape:"html"}">
    <button class="tl-tool" type="submit" name="rtype" value="reply" title="{$smLabel.reply_mnu|escape:"html":"ISO-8859-1"}"><i class="bi bi-reply"></i><span class="d-none d-md-inline">{$smLabel.reply_mnu}</span></button>
    <button class="tl-tool" type="submit" name="rtype" value="replyall" title="{$smLabel.reply_all_mnu|escape:"html":"ISO-8859-1"}"><i class="bi bi-reply-all"></i><span class="d-none d-md-inline">{$smLabel.reply_all_mnu}</span></button>
    <button class="tl-tool" type="submit" name="rtype" value="forward" title="{$smLabel.forward_mnu|escape:"html":"ISO-8859-1"}"><i class="bi bi-forward"></i><span class="d-none d-md-inline">{$smLabel.forward_mnu}</span></button>
  </form>
  <span class="tl-sep"></span>
  <form class="tl-readform" action="process.php" method="post">
    <input type="hidden" name="decision" value="move">
    <input type="hidden" name="folder" value="{$smFolder|escape:"html":"ISO-8859-1"}">
    <input type="hidden" name="pag" value="{$smPag}">
    <input type="hidden" name="start_pos" value="{$smIx}">
    <input type="hidden" name="end_pos" value="{$smIx+1}">
    <input type="hidden" name="msg_{$smUidl|escape:"html"}" value="X">
    <input type="hidden" name="back" value="true">
    <button class="tl-tool tl-tool-danger" type="submit" name="decision" value="delete" title="{$smLabel.delete_mnu|escape:"html":"ISO-8859-1"}" data-tl-confirm="{$smLabel.confirm_delete|escape:"html":"ISO-8859-1"}"><i class="bi bi-trash3"></i><span class="d-none d-md-inline">{$smLabel.delete_mnu}</span></button>
    <div class="dropdown">
      <button class="tl-tool" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="{$smLabel.more_actions|escape:"html":"ISO-8859-1"}"><i class="bi bi-three-dots-vertical"></i></button>
      <ul class="dropdown-menu">
        <li><a class="dropdown-item" href="{$smPrintLink|escape:"html"}" target="_blank" rel="noopener"><i class="bi bi-printer me-2"></i>{$smLabel.print_mnu}</a></li>
        <li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#tlHeaders"><i class="bi bi-code-slash me-2"></i>{$smLabel.headers_mnu}</button></li>
        <li><a class="dropdown-item" href="{$smDownloadLink|escape:"html"}"><i class="bi bi-download me-2"></i>{$smLabel.download_mnu}</a></li>
      </ul>
    </div>
    {if $smAvalFolders}
    <div class="input-group input-group-sm tl-move">
      <button class="btn btn-outline-secondary" type="submit" name="decision" value="move"><i class="bi bi-folder-symlink me-1"></i>{$smLabel.move_mnu}</button>
      <select class="form-select" name="aval_folders" aria-label="{$smLabel.move_mnu|escape:"html":"ISO-8859-1"}">
        {foreach $smAvalFolders as $f}
        <option value="{$f.path|escape:"html":"ISO-8859-1"}">{$f.display|escape:"html":"ISO-8859-1"}</option>
        {/foreach}
      </select>
    </div>
    {/if}
  </form>
  <div class="tl-toolbar-end">
    {if $smHavePrevious}<a class="tl-iconbtn" href="{$smPreviousLink|escape:"html"}" aria-label="{$smLabel.previous_mnu|escape:"html":"ISO-8859-1"}" title="{$smLabel.previous_mnu|escape:"html":"ISO-8859-1"}: {call tl_plain text=$smPreviousSubject}"><i class="bi bi-chevron-left"></i></a>{/if}
    {if $smHaveNext}<a class="tl-iconbtn" href="{$smNextLink|escape:"html"}" aria-label="{$smLabel.next_mnu|escape:"html":"ISO-8859-1"}" title="{$smLabel.next_mnu|escape:"html":"ISO-8859-1"}: {call tl_plain text=$smNextSubject}"><i class="bi bi-chevron-right"></i></a>{/if}
  </div>
</div>
<article class="tl-read"{if $smAskReceipt} data-tl-receipt="sendReceipt" data-tl-question="{$smReceiptQuestion|escape:"html":"ISO-8859-1"}" data-tl-failed="{$smReceiptFailed|escape:"html":"ISO-8859-1"}" data-tl-folder="{$smFolder|escape:"html":"ISO-8859-1"}" data-tl-uidl="{$smUidl|escape:"html"}"{/if}>
  <h1 class="tl-subject">{$smSubject|default:$smLabel.no_subject_text|escape:"html":"ISO-8859-1"}</h1>
  <dl class="tl-heads">
    <dt>{$smLabel.from_hea}</dt>
    <dd>{foreach $smFromList as $p}{$apart = $p.mail && $p.mail !== $p.name}<a class="tl-from-name{if $apart} tl-from-limit{/if} link-body-emphasis text-decoration-none" href="{$p.link|escape:"html"}" title="{call tl_plain text=$p.title}">{tl_who p=$p none=$smLabel.no_sender_text}</a>{if $apart} <span class="text-secondary">{tl_address mail=$p.mail before="&lt;" after="&gt;"}</span>{/if}{if !$p@last}; {/if}{/foreach}
      <span class="tl-inline-act">
        <button type="button" data-bs-toggle="modal" data-bs-target="#tlCatch" title="{$smLabel.ctc_title|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.ctc_title|escape:"html":"ISO-8859-1"}"><i class="bi bi-person-plus"></i></button>
        <button type="button" data-bs-toggle="modal" data-bs-target="#tlBlock" title="{$smLabel.blk_title|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.blk_title|escape:"html":"ISO-8859-1"}"><i class="bi bi-slash-circle"></i></button>
      </span></dd>
    <dt>{$smLabel.to_hea}</dt>
    <dd>{foreach $smTOList as $p}<a href="{$p.link|escape:"html"}" title="{call tl_plain text=$p.title}">{tl_who p=$p none=""}</a>{if !$p@last}; {/if}{foreachelse}{$smLabel.no_recipient_text}{/foreach}</dd>
    {if $smHaveCC}
    <dt>{$smLabel.cc_hea}</dt>
    <dd>{foreach $smCCList as $p}<a href="{$p.link|escape:"html"}" title="{call tl_plain text=$p.title}">{tl_who p=$p none=""}</a>{if !$p@last}; {/if}{/foreach}</dd>
    {/if}
    <dt>{$smLabel.date_hea}</dt>
    <dd>{$smDate|date_format:$smLabel.date_format}</dd>
  </dl>
  {if $smRemoteImages}
  <div class="tl-notice">
    <span><i class="bi bi-image me-2"></i>{$smLabel.remote_images_blocked}</span>
    <a class="btn btn-sm btn-outline-secondary bg-white" href="{$smBodyLink|escape:"html"}&amp;images=1" target="msgbody" data-tl-images>{$smLabel.load_remote_images}</a>
  </div>
  {/if}
  <div class="tl-body"><iframe class="tl-frame" name="msgbody" src="{$smBodyLink|escape:"html"}" title="{$smLabel.sch_body_hea|escape:"html":"ISO-8859-1"}" data-tl-fit></iframe></div>
  {if $smHaveAttachments}
  <h2 class="tl-attach-head"><i class="bi bi-paperclip me-1"></i>{$smLabel.attach_hea} {$smHaveAttachments}</h2>
  <ul class="tl-attachments">
    {foreach $smAttachList as $a}
    {assign var="type" value=$a.type|lower}
    {assign var="kind" value=$type|regex_replace:'~/.*~s':''}
    <li class="tl-attachment"><i class="bi {$fileIcons[$type]|default:$fileIcons[$kind]|default:"bi-file-earmark"}"></i>
      <div class="tl-attachment-meta"><a title="{call tl_plain text=$a.name}" href="{$a.link|escape:"html"}"{if $a.viewable} target="_blank" rel="noopener"{/if}><bdi>{call tl_plain text=$a.name}</bdi></a><small>{$a.size}, {$a.type|escape:"html":"ISO-8859-1"}</small></div>
      <a class="tl-iconbtn" href="{$a.link|escape:"html"}&amp;down=1" title="{$smLabel.download_mnu|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.download_mnu|escape:"html":"ISO-8859-1"}"><i class="bi bi-download"></i></a></li>
    {/foreach}
  </ul>
  {/if}
</article>
{function name="tl_choice"}
{if $list}
<form action="{$action}" method="post">
  <input type="hidden" name="folder" value="{$smFolder|escape:"html":"ISO-8859-1"}">
  <input type="hidden" name="uidl" value="{$smUidl|escape:"html"}">
  <input type="hidden" name="back" value="read">
  <p class="text-secondary">{$note}</p>
  {foreach $list as $p}
  <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="{$field}[]" value="{$p.index}" id="{$field}{$p.index}" checked>
    <label class="form-check-label" for="{$field}{$p.index}"><input type="hidden" name="address[{$p.index}]" value="{$p.mail|escape:"html":"ISO-8859-1"}">{if $p.name && $p.name !== $p.mail}<span class="tl-choice-name">{tl_who p=$p none=""}</span> {/if}<span class="tl-mail">{tl_address mail=$p.mail before="" after=""}</span></label></div>
  {/foreach}
  <button class="btn btn-primary mt-2" type="submit">{$save}</button>
</form>
{else}
<p class="mb-0">{$empty}</p>
{/if}
{/function}
{* headers.php has escaped them in the same way *}
{capture name="headers"}<div class="tl-headers" dir="ltr">{$smHeaders|regex_replace:$odd:' '}</div>{/capture}
{include file="refresh/dialog.tpl" id="tlHeaders" title=$smLabel.headers_mnu body=$smarty.capture.headers}
{capture name="contacts"}{tl_choice list=$smCatchList action="catch.php" field="ckaval" note=$smLabel.ctc_information save=$smLabel.ctc_save empty=$smLabel.ctc_no_address}{/capture}
{include file="refresh/dialog.tpl" id="tlCatch" title=$smLabel.ctc_title body=$smarty.capture.contacts}
{capture name="senders"}{tl_choice list=$smBlockList action="block_address.php" field="fFilter" note=$smLabel.blk_information save=$smLabel.blk_save empty=$smLabel.blk_no_address}{/capture}
{include file="refresh/dialog.tpl" id="tlBlock" title=$smLabel.blk_title body=$smarty.capture.senders}
{include file="refresh/shell-bottom.tpl"}
