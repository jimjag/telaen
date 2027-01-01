<!DOCTYPE html>
<html lang="{$smLanguage|replace:"_":"-"|escape:"html"}">
<head>
<meta http-equiv="Content-Type" content="text/html; charset={$smLabel.default_char_set}">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$webmailTitle|escape:"html"} - {$smTitle|escape:"html"}</title>
<link rel="icon" type="image/png" sizes="32x32" href="{$smThemeUrl}/images/favicon.png">
{* No other stylesheet: the class names of the mail would pick up its rules. *}
<link rel="stylesheet" href="{$smThemeUrl}/print.css">
<script type="text/javascript" nonce="{$smNonce}">window.onload = function() {literal}{ self.print(); }{/literal};</script>
</head>
<body>
<header>
  <h1>{if $smSubject|default:"" neq ""}{$smSubject|escape:"html"}{else}{$smLabel.no_subject_text|escape:"html":"ISO-8859-1"}{/if}</h1>
  <dl>
    <dt>{$smLabel.from_hea|escape:"html":"ISO-8859-1"}</dt>
    <dd>{foreach $smFromList as $a}<b><a href="{$a.link|escape:"html"}" title="{$a.title|escape:"html"}">{if $a.name neq ""}{$a.name|escape:"html"}{else}{$smLabel.no_sender_text|escape:"html":"ISO-8859-1"}{/if}</a></b>{if $a.mail neq "" && $a.mail neq $a.name} <span>&lt;{$a.mail|escape:"html"}&gt;</span>{/if}{if !$a@last}; {/if}{foreachelse}{$smLabel.no_sender_text|escape:"html":"ISO-8859-1"}{/foreach}</dd>
    <dt>{$smLabel.to_hea|escape:"html":"ISO-8859-1"}</dt>
    <dd>{foreach $smTOList as $a}<a href="{$a.link|escape:"html"}" title="{$a.title|escape:"html"}">{$a.name|escape:"html"}</a>{if !$a@last}; {/if}{foreachelse}{$smLabel.no_recipient_text|escape:"html":"ISO-8859-1"}{/foreach}</dd>
    {if $smHaveCC eq 1}
    <dt>{$smLabel.cc_hea|escape:"html":"ISO-8859-1"}</dt>
    <dd>{foreach $smCCList as $a}<a href="{$a.link|escape:"html"}" title="{$a.title|escape:"html"}">{$a.name|escape:"html"}</a>{if !$a@last}; {/if}{/foreach}</dd>
    {/if}
    <dt>{$smLabel.date_hea|escape:"html":"ISO-8859-1"}</dt>
    <dd>{$smDate|date_format:$smLabel.date_format}</dd>
  </dl>
</header>
<main>{$smMessageBody}</main>
{if $smHaveAttachments eq 1}
<footer>
  <h2>{$smLabel.attach_hea|escape:"html":"ISO-8859-1"} {$smAttachList|count}</h2>
  <ul>
    {foreach $smAttachList as $f}
    <li>
      <div><a href="{$f.normlink|escape:"html"}" target="_blank" rel="noopener">{$f.name|escape:"html"}</a><small>{$f.size}, {$f.type|escape:"html"}</small></div>
      <a href="{$f.downlink|escape:"html"}" target="_blank" rel="noopener">{$smLabel.attch_force_hea|escape:"html":"ISO-8859-1"}</a></li>
    {/foreach}
  </ul>
</footer>
{/if}
</body>
</html>
