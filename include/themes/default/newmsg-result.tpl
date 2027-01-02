{include file="default/shell-top.tpl" pageTitle=$smLabel.newmsg_title}
<div class="tl-panel-pad">
<div class="tl-compose-form">
  <h1 class="tl-title mb-3">{$smLabel.newmsg_title}</h1>
  {if $smMailSent}
  <div class="alert alert-success" role="status"><i class="bi bi-check-circle me-2"></i>{$smLabel.result_success}</div>
  <a class="btn btn-primary" href="messages.php">{$smLabel.nav_continue}</a>
  {else}
  <div class="alert alert-danger" role="alert"><b>{$smLabel.result_error}</b><div class="text-break">{$smErrorMessage|escape:"html"}</div></div>
  <a class="btn btn-primary" href="newmsg.php" data-tl-back>{$smLabel.nav_back}</a>
  {/if}
</div>
</div>
{include file="default/shell-bottom.tpl"}
