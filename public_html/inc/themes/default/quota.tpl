{* Over quota: why messages do not open. The string has a \n written out, for the alert() of the old theme. *}
{if $smQuotaExceeded}<div class="alert alert-warning mx-3 mt-3 mb-0" role="alert">{$smLabel.quota_exceeded|escape:"html":"ISO-8859-1"|regex_replace:'/\\\\n/':'<br>'}</div>{/if}
