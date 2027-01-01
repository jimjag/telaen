{* smFolders and smQuota come from {tl_rail}, which shell-top.tpl calls first. *}
<nav class="tl-rail offcanvas-lg offcanvas-start" tabindex="-1" id="tlRail" aria-label="{$smLabel.menu_title|escape:"html":"ISO-8859-1"}">
  <a class="tl-compose" href="newmsg.php"><i class="bi bi-pencil"></i> {$smLabel.compose_mnu}</a>
  <ul class="tl-nav">
    {foreach $smFolders as $f}
    <li{if $f.current && $railActive eq "folder"} class="active"{/if}><a class="tl-nav-link" href="{$f.link|escape:"html"}"{if $f.current && $railActive eq "folder"} aria-current="page"{/if}><i class="bi {$tlFolderIcons[$f.name]|default:"bi-folder"}"></i><span class="tl-nav-label">{$f.display|escape:"html":"ISO-8859-1"}</span>{if $f.unread}<span class="tl-nav-count">{$f.unread}</span>{/if}</a>
      {if $f.name eq "trash"}<a class="tl-nav-action" href="folders.php?empty=trash&amp;folder={$smFolder|escape:"url"}&amp;goback=true&amp;token={$smToken}" title="{$smLabel.empty_trash_mnu|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.empty_trash_mnu|escape:"html":"ISO-8859-1"}"><i class="bi bi-x-circle"></i></a>{/if}</li>
    {/foreach}
  </ul>
  <ul class="tl-nav mt-3">
    <li{if $railActive eq "folders"} class="active"{/if}><a class="tl-nav-link" href="folders.php?folder={$smFolder|escape:"url"}"{if $railActive eq "folders"} aria-current="page"{/if}><i class="bi bi-folder2-open"></i><span class="tl-nav-label">{$smLabel.folders_mnu}</span></a></li>
    <li{if $railActive eq "search"} class="active"{/if}><a class="tl-nav-link" href="search.php?folder={$smFolder|escape:"url"}"{if $railActive eq "search"} aria-current="page"{/if}><i class="bi bi-search"></i><span class="tl-nav-label">{$smLabel.search_mnu}</span></a></li>
    <li{if $railActive eq "addressbook"} class="active"{/if}><a class="tl-nav-link" href="addressbook.php"{if $railActive eq "addressbook"} aria-current="page"{/if}><i class="bi bi-person-lines-fill"></i><span class="tl-nav-label">{$smLabel.address_mnu}</span></a></li>
  </ul>
  <div class="tl-rail-box" data-tl-calendar data-tl-error="{$smLabel.err_system_msg|escape:"html":"ISO-8859-1"}">{include file="default/cal.tpl"}</div>
  {if $smQuota.enabled}
  <div class="tl-rail-box tl-quota">
    <div class="progress" role="progressbar" aria-label="{$smLabel.quota_usage_info|escape:"html":"ISO-8859-1"}" aria-valuenow="{$smQuota.percent}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:{$smQuota.percent}%"></div></div>
    <div class="mt-1 text-secondary">{$smLabel.quota_usage_info}: {$smLabel.quota_usage_used} <b>{$smQuota.used}</b> {$smLabel.quota_usage_of} <b>{$smQuota.limit}</b> {$smLabel.quota_usage_avail}</div>
  </div>
  {/if}
</nav>
{* Outside the rail: as a drawer it would hold the dialog in its own box. *}
{include file="default/dialog.tpl" id="tlEvent" title=$smLabel.evt_title body=""}
