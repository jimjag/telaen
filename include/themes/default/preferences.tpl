{include file="default/shell-top.tpl" pageTitle=$smLabel.prf_title}
{* Many language files close the bold of these labels as "</ b>", which would leave it open. *}
{function name="tlPrefCheck" folder="" on=false needs=""}
    <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="p_{$field}" name="{$field}" value="1"{if $on} checked="checked"{/if}{if $needs} data-tl-needs="{$needs}"{/if}><label class="form-check-label" for="p_{$field}">{$label|regex_replace:'/<b>(.*?)<\/?\s*b\s*\/?>/i':'<b>$1</b>'}{if $folder} "<b>{$folder}</b>"{/if}</label></div>
{/function}
<div class="tl-panel-pad">
  <div class="tl-pagehead"><h1 class="tl-title">{$smLabel.prf_title}</h1></div>
  <ul class="nav nav-tabs mb-4" role="tablist">
    <li class="nav-item" role="presentation"><button class="nav-link{if $smPrefsTab neq "filters"} active{/if}" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#pane-prefs" id="tab-prefs" aria-controls="pane-prefs" aria-selected="{if $smPrefsTab neq "filters"}true{else}false{/if}">{$smLabel.prf_title}</button></li>
    <li class="nav-item" role="presentation"><button class="nav-link{if $smPrefsTab eq "filters"} active{/if}" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#pane-filters" id="tab-filters" aria-controls="pane-filters" aria-selected="{if $smPrefsTab eq "filters"}true{else}false{/if}">{$smLabel.filter_title}</button></li>
  </ul>
  <div class="tab-content">
  <div class="tab-pane{if $smPrefsTab neq "filters"} active{/if}" id="pane-prefs" role="tabpanel" aria-labelledby="tab-prefs">
  {if $message eq "1"}<div class="alert alert-success py-2 tl-form" role="status"><i class="bi bi-check-circle me-2"></i>{$smLabel.prf_msg_saved}</div>{/if}
  <form class="tl-form" id="prefs_form" name="prefs_form" action="preferences.php" method="post">
    <input type="hidden" name="action" value="savePrefs">
    <h2 class="tl-section">{$smLabel.prf_general_title}</h2>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="p_name">{$smLabel.prf_name}</label><div class="col-sm-7"><input class="form-control" id="p_name" type="text" name="real_name" value="{$realName|escape:"html"}" autocomplete="name"></div></div>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="p_reply">{$smLabel.prf_reply_to}</label><div class="col-sm-7"><input class="form-control" id="p_reply" type="text" name="reply_to" value="{$replyTo|escape:"html"}" inputmode="email" autocapitalize="none" spellcheck="false" autocomplete="email"></div></div>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="p_tz">{$smLabel.prf_time_zone}</label><div class="col-sm-7"><select class="form-select" id="p_tz" name="timezone">
      {html_options options=$timezoneVals selected=$timezone}
    </select></div></div>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="p_ed">{$smLabel.prf_default_editor_mode}</label><div class="col-sm-7"><select class="form-select" id="p_ed" name="editor_mode">
      <option value="text"{if $editorMode eq "text"} selected{/if}>{$smLabel.prf_default_editor_mode_text}</option>
      <option value="html"{if $editorMode eq "html"} selected{/if}>{$smLabel.prf_default_editor_mode_html}</option>
    </select></div></div>

    <h2 class="tl-section">{$smLabel.prf_trash_title}</h2>
{tlPrefCheck field="save_trash" label=$smLabel.prf_save_to_trash folder=$smLabel.trash_extended on=$saveTrash}
{tlPrefCheck field="st_only_read" label=$smLabel.prf_save_only_read folder=$smLabel.trash_extended on=$saveTrashOnlyRead needs="save_trash"}
{tlPrefCheck field="empty_trash_on_exit" label=$smLabel.prf_empty_on_exit on=$emptyTrashOnExit}
{tlPrefCheck field="unmark_read_on_exit" label=$smLabel.prf_unmark_read_on_exit on=$unmarkReadOnExit}

    <h2 class="tl-section">{$smLabel.spam_extended}</h2>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="p_spam">{$smLabel.prf_spam_level}</label><div class="col-sm-7"><select class="form-select w-auto" id="p_spam" name="spamlevel">
      {html_options values=$spamLevelVals output=$spamLevelVals selected=$spamLevel}
    </select></div></div>
{tlPrefCheck field="empty_spam_on_exit" label=$smLabel.prf_empty_spam_on_exit on=$emptySpamOnExit}

    <h2 class="tl-section">{$smLabel.prf_sent_title}</h2>
{tlPrefCheck field="save_sent" label=$smLabel.prf_save_sent folder=$smLabel.sent_extended on=$saveSent}

    <h2 class="tl-section">{$smLabel.prf_messages_title}</h2>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="p_rpp">{$smLabel.prf_page_limit}</label><div class="col-sm-7"><select class="form-select w-auto" id="p_rpp" name="rpp">
      {html_options values=$msgPerPageVals output=$msgPerPageVals selected=$msgPerPage}
    </select></div></div>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="p_ref">{$smLabel.prf_time_to_refesh}</label><div class="col-sm-7"><select class="form-select w-auto" id="p_ref" name="refresh_time">
      {html_options values=$refreshTimeVals output=$refreshTimeVals selected=$refreshTime}
    </select></div></div>
{tlPrefCheck field="display_images" label=$smLabel.prf_display_images on=$displayImages}
{tlPrefCheck field="require_receipt" label=$smLabel.prf_auto_require_receipt on=$requireReceipt}

    <h2 class="tl-section">{$smLabel.prf_signature_title}</h2>
    {* preferences.php has escaped the signature *}
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="p_sig">{$smLabel.prf_signature}</label><div class="col-sm-7"><textarea class="form-control" id="p_sig" name="sig" rows="3">{$signature}</textarea></div></div>
{tlPrefCheck field="add_sig" label=$smLabel.prf_auto_add_sign on=$addSignature}

    <div class="mt-4"><button class="btn btn-primary" type="submit">{$smLabel.prf_save_button}</button></div>
  </form>
  </div>

  <div class="tab-pane{if $smPrefsTab eq "filters"} active{/if}" id="pane-filters" role="tabpanel" aria-labelledby="tab-filters">
  {if $message eq "4"}<div class="alert alert-success py-2 tl-form" role="status"><i class="bi bi-check-circle me-2"></i>{$smLabel.filter_msg_added}</div>{/if}
  {if $message eq "5"}<div class="alert alert-success py-2 tl-form" role="status"><i class="bi bi-check-circle me-2"></i>{$smLabel.filter_msg_deleted}</div>{/if}
  <h2 class="tl-section">{$smLabel.filter_list}</h2>
  {if $filterList}
  {* The row buttons have a form of their own, or they would delete the ticked rows too. *}
  <form id="filter_row_form" action="preferences.php" method="post"><input type="hidden" name="action" value="delFilter"></form>
  <form id="filters_form" name="filters_form" action="preferences.php" method="post">
    <input type="hidden" name="action" value="delFilter">
    <div class="table-responsive">
    <table class="table tl-table tl-filters">
      <thead><tr><td></td><th scope="col">{$smLabel.filter_field}</th><th scope="col">{$smLabel.filter_match}</th><th scope="col">{$smLabel.filter_type}</th><th scope="col">{$smLabel.filter_folder}</th><td></td></tr></thead>
      <tbody>
        {foreach $filterList as $f}
        <tr>
          <td><input class="form-check-input" type="checkbox" name="filters_array[]" value="{$f@index}" aria-label="{$smLabel.select_one|escape:"html":"ISO-8859-1"}: {$f.match|escape:"html"}"></td>
          <td>{if $f.field eq 1}{$smLabel.filter_field_from}{elseif $f.field eq 2}{$smLabel.filter_field_subject}{elseif $f.field eq 4}{$smLabel.filter_field_to}{/if}</td>
          <td class="text-break">{$f.match|escape:"html"}</td>
          <td>{if $f.type eq 1}{$smLabel.filter_type_move}{elseif $f.type eq 2}{$smLabel.filter_type_delete}{elseif $f.type eq 4}{$smLabel.filter_type_mark}{/if}</td>
          <td class="text-break">{$f.moveto|escape:"html"}</td>
          <td class="tl-acts"><button class="tl-iconbtn d-inline-flex" type="submit" form="filter_row_form" name="filters_array[]" value="{$f@index}" title="{$smLabel.filter_delete|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.filter_delete|escape:"html":"ISO-8859-1"}: {$f.match|escape:"html"}"><i class="bi bi-trash3"></i></button></td>
        </tr>
        {/foreach}
      </tbody>
    </table>
    </div>
    <button class="btn btn-sm btn-outline-secondary mt-2" type="submit" id="filter_delete_selected"><i class="bi bi-trash3 me-1"></i>{$smLabel.filter_delete_selected}</button>
  </form>
  {else}
  <p class="text-secondary">{$smLabel.filter_msg_nofilters}</p>
  {/if}

  <h2 class="tl-section">{$smLabel.filter_new}</h2>
  <form class="tl-form" action="preferences.php" method="post">
    <input type="hidden" name="action" value="addFilter">
    {* A disabled select is not sent, and preferences.php refuses a filter without this field. *}
    <input type="hidden" name="filter_folder" value="">
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="fl_f">{$smLabel.filter_field}</label><div class="col-sm-7"><select class="form-select" id="fl_f" name="filter_field">
      <option value="1">{$smLabel.filter_field_from}</option>
      <option value="2">{$smLabel.filter_field_subject}</option>
      <option value="4">{$smLabel.filter_field_to}</option>
    </select></div></div>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="fl_m">{$smLabel.filter_match}</label><div class="col-sm-7"><input class="form-control" id="fl_m" type="text" name="filter_match" required pattern=".*\S.*"></div></div>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="fl_t">{$smLabel.filter_type}</label><div class="col-sm-7"><select class="form-select" id="fl_t" name="filter_type">
      <option value="1"{if !$smPersonalFolders} disabled{/if}>{$smLabel.filter_type_move}</option>
      <option value="2">{$smLabel.filter_type_delete}</option>
      <option value="4">{$smLabel.filter_type_mark}</option>
    </select></div></div>
    <div class="row mb-3"><label class="col-sm-5 col-form-label" for="fl_d">{$smLabel.filter_folder}</label><div class="col-sm-7"><select class="form-select" id="fl_d" name="filter_folder" data-tl-needs="filter_type=1">
      {foreach $smPersonalFolders as $folder}
      <option value="{$folder.name|escape:"html"}">{$folder.name|escape:"html"}</option>
      {/foreach}
    </select></div></div>
    <button class="btn btn-primary" type="submit" id="filter_add"><i class="bi bi-funnel me-1"></i>{$smLabel.filter_add}</button>
  </form>
  </div>
  </div>
</div>
{include file="default/shell-bottom.tpl"}
