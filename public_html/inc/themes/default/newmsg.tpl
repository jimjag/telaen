{function fileRow id="" file="" size="" type=""}
<tr><td><i class="bi bi-file-earmark me-2 text-primary"></i><span class="text-break" data-tl-text="name">{$file|escape:"html"}</span></td><td class="tl-num" data-tl-text="size">{$size|escape:"html"}</td><td class="d-none d-sm-table-cell text-secondary"><span class="tl-filetype" data-tl-text="type">{$type|escape:"html"}</span></td><td class="tl-acts"><button class="tl-iconbtn" type="button" data-tl-remove="{$id|escape:"html"}" title="{$smLabel.attch_dele_hea|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.attch_dele_hea|escape:"html":"ISO-8859-1"}"><i class="bi bi-trash3"></i></button></td></tr>
{/function}
{function pickerButton field=""}
<button class="tl-iconbtn" type="button" data-bs-toggle="modal" data-bs-target="#tlContacts" data-tl-picker="{$field}" title="{$smLabel.address_tip|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.address_tip|escape:"html":"ISO-8859-1"}"><i class="bi bi-person-lines-fill"></i></button>
{/function}
{include file="default/shell-top.tpl" pageTitle=$smLabel.newmsg_title}
<div class="tl-panel-pad">
<div class="tl-compose-form">
  <h1 class="tl-title mb-3">{$smLabel.newmsg_title}</h1>
  <div class="alert alert-danger tl-lines" role="alert" data-tl-alert hidden></div>
  <form id="composeForm" name="composeForm" method="post" action="newmsg.php" data-tl-compose{if $smIsHtml} data-tl-html="1" data-tl-editor-css="{$smThemeUrl|escape:"html"}/editor.css"{/if}
    data-tl-no-recipients="{$smLabel.error_no_recipients|escape:"html":"ISO-8859-1"}"
    data-tl-bad-one="{$smLabel.error_compose_invalid_mail1_s|escape:"html":"ISO-8859-1"}" data-tl-check-one="{$smLabel.error_compose_invalid_mail2_s|escape:"html":"ISO-8859-1"}"
    data-tl-bad-many="{$smLabel.error_compose_invalid_mail1_p|escape:"html":"ISO-8859-1"}" data-tl-check-many="{$smLabel.error_compose_invalid_mail2_p|escape:"html":"ISO-8859-1"}">
    <input type="hidden" name="is_html" value="{if $smIsHtml}true{else}false{/if}">
    <input type="hidden" name="folder" value="{$smFolder|escape:"html"}">
    <input type="hidden" name="uidl" value="{$smUidl|escape:"html"}">
    <input type="hidden" name="sig" value="{$smSignature|escape:"html"}">
    <input type="hidden" name="textmode" value="{$smTextmode|escape:"html"}">
    <div class="tl-field"><label for="f_to">{$smLabel.to_hea}</label><input class="form-control" id="f_to" type="text" name="to" value="{$smToValue|escape:"html"}">{pickerButton field="to"}</div>
    <div class="tl-field"><label for="f_cc">{$smLabel.cc_hea}</label><input class="form-control" id="f_cc" type="text" name="cc" value="{$smCcValue|escape:"html"}">{pickerButton field="cc"}</div>
    <div class="tl-field"><label for="f_bcc">{$smLabel.bcc_hea}</label><input class="form-control" id="f_bcc" type="text" name="bcc" value="{$smBccValue|escape:"html"}">{pickerButton field="bcc"}</div>
    <div class="tl-field"><label for="f_subject">{$smLabel.subject_hea}</label><input class="form-control" id="f_subject" type="text" name="subject" value="{$smSubjectValue|escape:"html"}"></div>
    <div class="tl-editor"><textarea class="form-control" id="body" name="body" rows="12" aria-label="{$smLabel.sch_body_hea|escape:"html":"ISO-8859-1"}">
{$smBody|escape:"html"}</textarea></div>
  </form>

  <h2 class="tl-section">{$smLabel.attach_hea}</h2>
  <form enctype="multipart/form-data" action="upload.php" method="post" id="addatt" data-tl-upload data-tl-limit="{$smUploadLimit}"
    data-tl-no-file="{$smLabel.up_no_file|escape:"html":"ISO-8859-1"}" data-tl-too-big="{$smLabel.up_too_big|replace:"%s":$smUploadLimitText|escape:"html":"ISO-8859-1"}"
    data-tl-failed="{$smLabel.error_other|escape:"html":"ISO-8859-1"}">
    <p class="text-secondary" data-tl-no-files{if $smFiles} hidden{/if}>{$smLabel.attch_no_hea}</p>
    <table class="table tl-table mb-3"{if !$smFiles} hidden{/if}>
      <thead><tr><th scope="col">{$smLabel.attch_name_hea}</th><th scope="col" class="tl-num">{$smLabel.attch_size}</th><th scope="col" class="d-none d-sm-table-cell">{$smLabel.attch_type_hea}</th><th scope="col" class="tl-acts">{$smLabel.attch_dele_hea}</th></tr></thead>
      <tbody data-tl-files>
{foreach $smFiles as $f}{fileRow id=$f.id file=$f.name size=$f.size type=$f.type}{/foreach}
      </tbody>
    </table>
    <template data-tl-file-row>{fileRow}</template>
    <div class="alert alert-danger" role="alert" data-tl-upload-alert hidden></div>
    <div class="row g-2 align-items-center">
      <div class="col-sm"><input class="form-control" type="file" id="userfile" name="userfile" aria-label="{$smLabel.up_information_text|escape:"html":"ISO-8859-1"}"></div>
      <div class="col-sm-auto"><button class="btn btn-outline-secondary" type="submit"><i class="bi bi-paperclip me-1"></i>{$smLabel.up_button_text}</button></div>
    </div>
    <div class="progress mt-2 tl-upload-bar" role="progressbar" aria-label="{$smLabel.up_button_text|escape:"html":"ISO-8859-1"}" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100" hidden><div class="progress-bar" style="width:0"></div></div>
  </form>

  <div class="tl-actionbar">
    <button class="btn btn-primary" type="submit" form="composeForm" name="todo" value="send" data-tl-send><i class="bi bi-send me-2"></i>{$smLabel.send_text}</button>
    <div class="d-flex align-items-center gap-2"><label for="f_prio" class="text-secondary">{$smLabel.priority_text}</label>
      <select class="form-select form-select-sm w-auto" id="f_prio" name="priority" form="composeForm">
        <option value="1"{if $smPriority eq 1} selected{/if}>{$smLabel.priority_high}</option>
        <option value="3"{if $smPriority eq 3} selected{/if}>{$smLabel.priority_normal}</option>
        <option value="5"{if $smPriority eq 5} selected{/if}>{$smLabel.priority_low}</option>
      </select></div>
    <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="f_rr" name="requireReceipt" value="true" form="composeForm"{if $requireReceipt} checked{/if}><label class="form-check-label" for="f_rr">{$smLabel.require_receipt}</label></div>
    {if $smHaveSignature}
    <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="f_sig" name="cksig" form="composeForm" data-tl-signature{if $smAddSignature} checked disabled{/if}><label class="form-check-label" for="f_sig">{$smLabel.add_signature}</label></div>
    {/if}
  </div>
</div>
</div>
{capture assign="contactList"}
{if $smContacts}
<div class="list-group list-group-flush">
{foreach $smContacts as $c}
<button class="list-group-item list-group-item-action text-break" type="button" data-tl-name="{$c.name|escape:"html"}" data-tl-email="{$c.email|escape:"html"}"><b>{$c.name|escape:"html"}</b><br><span class="text-secondary">{$c.email|escape:"html"}</span></button>
{/foreach}
</div>
{else}
<p class="text-secondary mb-0">{$smLabel.ctc_no_address}</p>
{/if}
{/capture}
{include file="default/dialog.tpl" id="tlContacts" title=$smLabel.qad_title body=$contactList}
{if $smIsHtml}
<script src="inc/vendor/tinymce/tinymce.min.js"></script>
{/if}
{include file="default/shell-bottom.tpl"}
