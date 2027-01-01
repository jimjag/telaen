{include file="refresh/shell-top.tpl" pageTitle=$smLabel.folders_mnu railActive="folders"}
<div class="tl-panel-pad">
  <div class="tl-pagehead"><h1 class="tl-title">{$smLabel.folders_mnu}</h1></div>
  <div class="table-responsive">
  <table class="table tl-table">
    <thead><tr><th scope="col">{$smLabel.fld_name_hea}</th><th scope="col" class="tl-num">{$smLabel.fld_messages_hea}</th><th scope="col" class="tl-num">{$smLabel.fld_size_hea}</th><th scope="col" class="tl-acts"><span class="d-none d-md-inline">{$smLabel.fld_empty_hea}</span></th><th scope="col" class="tl-acts"><span class="d-none d-md-inline">{$smLabel.fld_delete_hea}</span></th></tr></thead>
    <tbody>
      {foreach $smFolderList as $f}
      <tr>
        <td><i class="bi {$tlFolderIcons[$f.entry]|default:"bi-folder"}"></i><a class="tl-rowlink" href="{$f.chlink|escape:"html"}">{$f.name|escape:"html":"ISO-8859-1"}</a></td>
        <td class="tl-num">{$f.count}/{$f.unread}</td>
        <td class="tl-num">{$f.boxsize}</td>
        <td class="tl-acts"><a class="btn btn-sm btn-outline-secondary" href="{$f.emptylink|escape:"html"}" title="{$smLabel.fld_empty_hea|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.fld_empty_hea|escape:"html":"ISO-8859-1"}"><i class="bi bi-x-circle d-md-none"></i><span class="d-none d-md-inline">{$smLabel.fld_empty_hea}</span></a></td>
        <td class="tl-acts">{if $f.dellink}<a class="tl-iconbtn d-inline-flex" href="{$f.dellink|escape:"html"}" title="{$smLabel.fld_delete_hea|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.fld_delete_hea|escape:"html":"ISO-8859-1"}"><i class="bi bi-trash3"></i></a>{/if}</td>
      </tr>
      {/foreach}
    </tbody>
    <tfoot><tr><td class="text-end text-secondary" colspan="2">{$smLabel.fld_total}</td><td class="tl-num fw-bold">{$smTotalUsed}</td><td colspan="2"></td></tr></tfoot>
  </table>
  </div>
  {if $smQuota.enabled}
  <div class="tl-quota mt-3" style="max-width:28rem">
    <div class="mb-1">{$smLabel.quota_usage_info}: {$smLabel.quota_usage_used} <b>{$smQuota.used}</b> {$smLabel.quota_usage_of} <b>{$smQuota.limit}</b> {$smLabel.quota_usage_avail}</div>
    <div class="progress" role="progressbar" aria-label="{$smLabel.quota_usage_info|escape:"html":"ISO-8859-1"}" aria-valuenow="{$smQuota.percent}" aria-valuemin="0" aria-valuemax="100" style="height:10px"><div class="progress-bar" style="width:{$smQuota.percent}%"></div></div>
  </div>
  {/if}
  <h2 class="tl-section">{$smLabel.fld_make_new}</h2>
  {* the string for a refused name, without the words before its dash *}
  {assign var="nameHelp" value=$smLabel.error_invalid_name|regex_replace:'/^.*?\s-\s+/':''}
  <form class="row g-2" style="max-width:28rem" action="folders.php" method="post">
    <div class="col" style="min-width:9rem"><input class="form-control" type="text" name="newfolder" aria-label="{$smLabel.fld_name_hea|escape:"html":"ISO-8859-1"}"{if $nameHelp neq $smLabel.error_invalid_name} aria-describedby="nfhelp"{/if}></div>
    <div class="col-auto"><button class="btn btn-primary" type="submit"><i class="bi bi-folder-plus me-1"></i>{$smLabel.fld_make_new}</button></div>
    {if $nameHelp neq $smLabel.error_invalid_name}<div class="form-text" id="nfhelp">{$nameHelp}</div>{/if}
  </form>
</div>
{include file="refresh/shell-bottom.tpl"}
