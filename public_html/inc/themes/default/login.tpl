<!DOCTYPE html>
<html lang="{$smLanguage|replace:"_":"-"|escape:"html"}">
<head>
<meta http-equiv="Content-Type" content="text/html; charset={$smLabel.default_char_set}">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$webmailTitle|escape:"html"} - {$smLabel.lgn_title}</title>
<link rel="icon" type="image/png" sizes="32x32" href="{$smThemeUrl}/images/favicon.png">
<link rel="apple-touch-icon" href="{$smThemeUrl}/images/touch-icon.png">
<link rel="stylesheet" href="inc/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="inc/vendor/bootstrap-icons/bootstrap-icons.min.css">
<link rel="stylesheet" href="{$smThemeUrl}/telaen.css">
<script src="inc/vendor/bootstrap/bootstrap.bundle.min.js" defer></script>
<script src="{$smThemeUrl}/telaen.js" defer></script>
</head>
<body>
<main class="tl-login-page">
  <div class="tl-airmail">
    <div class="tl-login-card">
      <div class="tl-login-brand">
        <img src="{$smThemeUrl}/images/telaen-mark.svg" alt="">
        <img class="tl-wordmark" src="{$smThemeUrl}/images/telaen-logo.svg" alt="Telaen">
        <span class="tl-tagline">simply powerful, powerfully simple</span>
      </div>
      <h1 class="tl-login-welcome">{$smLabel.lgn_welcome_msg}</h1>
      {if $smErrorCode !== null}
      <div class="alert alert-danger py-2" role="alert">
        {if $smErrorCode === 0}<b>{$smLabel.err_login_msg}:</b> {$smLabel.error_login}
        {elseif $smErrorCode === 1}<b>{$smLabel.err_system_msg}:</b> {$smLabel.error_connect}
        {elseif $smErrorCode === 2}<b>{$smLabel.err_system_msg}:</b> {$smLabel.error_retrieving}
        {elseif $smErrorCode === 4}<b>{$smLabel.err_login_msg}:</b> {$smLabel.error_session_expired}
        {else}<b>{$smLabel.err_system_msg}:</b> {$smLabel.error_other}
        {/if}
      </div>
      {/if}
      {if $umCookieState eq "1"}
      <div class="alert alert-danger py-2" role="alert">{$smLabel.lng_cookie_not_enabled}</div>
      {elseif $umCookieState eq "2"}
      <div class="alert alert-danger py-2" role="alert">{$smLabel.lng_cookie_not_valid}</div>
      {/if}
      <form name="form1" action="process.php" method="post">
        <input type="hidden" name="f_doing_login" value="1">
        {if $smServerType neq "ONE-FOR-EACH"}
        <div class="mb-3">
          <label class="form-label" for="user">{$smLabel.lng_user_email}</label>
          <input class="form-control" id="user" type="text" name="f_email" value="{$smEmail|escape:"html"}" inputmode="email" autocapitalize="none" spellcheck="false" autocomplete="username" autofocus>
        </div>
        {else}
        <div class="mb-3">
          <label class="form-label" for="user">{$smLabel.lng_user_name}</label>
          {if ($smServerList|count) eq 1}
          <div class="input-group">
            <input class="form-control" id="user" type="text" name="f_user" value="{$smUser|escape:"html"}" autocapitalize="none" spellcheck="false" autocomplete="username" autofocus>
            <span class="input-group-text tl-login-domain">{$smServerList[$smServerIndex]|escape:"html"}</span>
          </div>
          <input type="hidden" name="six" value="{$smServerIndex|escape:"html"}">
          {else}
          <input class="form-control" id="user" type="text" name="f_user" value="{$smUser|escape:"html"}" autocapitalize="none" spellcheck="false" autocomplete="username" autofocus>
          {/if}
        </div>
        {if ($smServerList|count) gt 1}
        <div class="mb-3">
          <label class="form-label" for="six">{$smLabel.lng_server}</label>
          <select class="form-select" id="six" name="six">
            {foreach $smServerList as $key => $domain}
            <option value="{$key|escape:"html"}"{if $key == $smServerIndex} selected="selected"{/if}>{$domain|escape:"html"}</option>
            {/foreach}
          </select>
        </div>
        {/if}
        {/if}
        <div class="mb-3">
          <label class="form-label" for="pass">{$smLabel.lng_user_pwd}</label>
          <input class="form-control" id="pass" type="password" name="f_pass" value="" autocomplete="current-password">
        </div>
        <div class="row g-3 mb-4">
          {if $smAllowSelectLanguage}
          <div class="col-sm">
            <label class="form-label" for="lng">{$smLabel.lng_language}</label>
            <select class="form-select" id="lng" name="lng" data-tl-relogin>
              {foreach $smLanguageList as $key => $name}
              <option value="{$key|escape:"html"}"{if $key == $smLanguage} selected="selected"{/if}>{$name|escape:"html"}</option>
              {/foreach}
            </select>
          </div>
          {/if}
          {if $smAllowSelectTheme && ($smThemeList|count) gt 1}
          <div class="col-sm">
            <label class="form-label" for="tem">{$smLabel.lng_theme}</label>
            <select class="form-select" id="tem" name="tem" data-tl-relogin>
              {foreach $smThemeList as $key => $name}
              <option value="{$key|escape:"html"}"{if $key == $smTheme} selected="selected"{/if}>{$name|escape:"html"}</option>
              {/foreach}
            </select>
          </div>
          {/if}
        </div>
        {* the label ends in &gt;&gt;, which some translations garble *}
        <button class="btn btn-primary w-100" type="submit">{$smLabel.lng_login_btn|regex_replace:'/(\s*&|\s\S{1,2})\s*gt;.*$|\s*>.*$/i':""}</button>
      </form>
    </div>
  </div>
  <p class="tl-powered"><a href="http://jimjag.github.io/telaen/" target="_blank" rel="noopener">Powered by Telaen Webmail</a></p>
</main>
</body>
</html>
