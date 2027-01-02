{* A modal dialog. body is printed as given: the caller escapes what goes into it. *}
<div class="modal fade" id="{$id|escape:"html"}" tabindex="-1" aria-labelledby="{$id|escape:"html"}-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title fs-5" id="{$id|escape:"html"}-title">{$title|escape:"html":"ISO-8859-1"}</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{$smLabel.close_btn|escape:"html":"ISO-8859-1"}"></button>
      </div>
      <div class="modal-body">{$body}</div>
    </div>
  </div>
</div>
