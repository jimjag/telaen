{* pageTitle is plain text. railActive is folder (the open one), folders, search or addressbook. *}
{assign var="tlFolderIcons" value=["inbox" => "bi-inbox", "sent" => "bi-send", "drafts" => "bi-file-earmark-text", "spam" => "bi-shield-exclamation", "trash" => "bi-trash3"] scope="root"}
{tl_rail}
<!DOCTYPE html>
<html lang="{$smLanguage|replace:"_":"-"|escape:"html"}">
<head>
<meta http-equiv="Content-Type" content="text/html; charset={$smLabel.default_char_set}">
<meta name="viewport" content="width=device-width, initial-scale=1">
{* Labels are escaped as ISO-8859-1: some language files are not UTF-8, and escape would print nothing. *}
<title>{$webmailTitle|escape:"html"} - {$pageTitle|escape:"html":"ISO-8859-1"}</title>
<link rel="icon" type="image/png" sizes="32x32" href="{$smThemeUrl}/images/favicon.png">
<link rel="apple-touch-icon" href="{$smThemeUrl}/images/touch-icon.png">
<link rel="stylesheet" href="inc/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="inc/vendor/bootstrap-icons/bootstrap-icons.min.css">
<link rel="stylesheet" href="{$smThemeUrl}/telaen.css">
<script src="inc/vendor/bootstrap/bootstrap.bundle.min.js" defer></script>
<script src="{$smThemeUrl}/telaen.js" defer></script>
</head>
<body>
<header class="tl-topbar">
  <button class="tl-iconbtn d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#tlRail" aria-controls="tlRail" aria-label="{$smLabel.menu_title|escape:"html":"ISO-8859-1"}"><i class="bi bi-list"></i></button>
  <a class="tl-brand" href="messages.php?folder=inbox"><img src="{$smThemeUrl}/images/telaen-mark.svg" alt=""><img class="tl-wordmark" src="{$smThemeUrl}/images/telaen-logo.svg" alt="Telaen"></a>
  <form class="tl-topsearch" method="post" action="search.php" role="search">
    <div class="input-group">
      <button class="btn" type="submit" aria-label="{$smLabel.search_mnu|escape:"html":"ISO-8859-1"}"><i class="bi bi-search"></i></button>
      <input class="form-control" type="search" name="srcSubject" placeholder="{$smLabel.search_mnu|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.search_mnu|escape:"html":"ISO-8859-1"}">
      <select class="form-select" aria-label="{$smLabel.search_in|escape:"html":"ISO-8859-1"}" data-tl-search-field>
        <option value="srcSubject">{$smLabel.sch_subject_hea}</option>
        <option value="srcFrom">{$smLabel.sch_from_hea}</option>
        <option value="srcBody">{$smLabel.sch_body_hea}</option>
      </select>
    </div>
  </form>
  <div class="tl-topbar-end">
    <a class="tl-iconbtn d-md-none" href="search.php?folder={$smFolder|escape:"url"}" aria-label="{$smLabel.search_mnu|escape:"html":"ISO-8859-1"}"><i class="bi bi-search"></i></a>
    <div class="dropdown">
      <button class="tl-user dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="{$smUserEmail|escape:"html"}">
        <i class="bi bi-person-circle"></i><span class="tl-user-mail">{$smUserEmail|escape:"html"}</span>
      </button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><span class="dropdown-item-text text-secondary small">{$smUserEmail|escape:"html"}</span></li>
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item" href="preferences.php"><i class="bi bi-gear me-2"></i>{$smLabel.prefs_mnu}</a></li>
        <li><a class="dropdown-item" href="logout.php?token={$smToken}"><i class="bi bi-box-arrow-right me-2"></i>{$smLabel.logoff_mnu}</a></li>
      </ul>
    </div>
  </div>
</header>
<div class="tl-shell">
{include file="default/rail.tpl"}
<main class="tl-panel">
{if $smSystemNews}
<div class="tl-news"><i class="bi bi-megaphone"></i><div><b>System News:</b> {$smSystemNews}</div></div>
{/if}
