{* smFragment: the forms alone, for the dialog. Pages with the old markup open the whole page in a window. *}
{if !$smFragment}{include file=$popupHeaderTemplate pageTitle=$smLabel.evt_title}

<body>
<div id="popup">
{/if}
{if $smShowEventForm == "YES"}
<p class="fw-semibold">{$smEventDate}</p>
{foreach $smEvent as $e}
<form action="event.php" method="post"{if !$e@last} class="mb-4 pb-4 border-bottom"{/if}>
  <input type="hidden" name="edate" value="e_{$e[0]|escape:"html"}">
  <input type="hidden" name="eventn" value="{$e@index}">
  <div class="row g-3">
    <div class="col-sm-6">
      <label class="form-label" for="tlStart{$e@index}">{$smLabel.evt_start}</label>
      <div class="input-group">
        <select class="form-select" id="tlStart{$e@index}" name="starthour">{html_options values=$hours output=$dhours selected=$e[4]}</select>
        <select class="form-select" name="startmin" aria-label="{$smLabel.evt_start|escape:"html":"ISO-8859-1"}">{html_options values=$mins output=$mins selected=$e[5]}</select>
      </div>
    </div>
    <div class="col-sm-6">
      <label class="form-label" for="tlStop{$e@index}">{$smLabel.evt_stop}</label>
      <div class="input-group">
        <select class="form-select" id="tlStop{$e@index}" name="stophour">{html_options values=$hours output=$dhours selected=$e[6]}</select>
        <select class="form-select" name="stopmin" aria-label="{$smLabel.evt_stop|escape:"html":"ISO-8859-1"}">{html_options values=$mins output=$mins selected=$e[7]}</select>
      </div>
    </div>
    {* the last one is for a new event *}
    <div class="col-12"><textarea class="form-control" rows="3" name="etext_{$e@index}" aria-label="{$smLabel.evt_title|escape:"html":"ISO-8859-1"}" required>{if !$e@last}{$e[3]|escape:"html"}{/if}</textarea></div>
    <div class="col-12 d-flex justify-content-between">
      <button class="btn btn-primary" type="submit" name="evsave" value="1">{$smLabel.evt_save}</button>
      {if !$e@last}<button class="btn btn-outline-danger" type="submit" name="evdelete" value="1" formnovalidate><i class="bi bi-trash3 me-1"></i>{$smLabel.evt_delete}</button>{/if}
    </div>
  </div>
</form>
{/foreach}
{elseif !$smFragment}
<script type="text/javascript">
//<![CDATA[
	refreshParent();
//]]>
</script>
{/if}
{if !$smFragment}{include file=$footerTemplate}{/if}
