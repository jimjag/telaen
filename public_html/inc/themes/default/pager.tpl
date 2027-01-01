{* The page links under a list: smPages from pageList(), and smPrevLink and smNextLink, empty where there is none. *}
{if $smPages}
{foreach $smPages as $p}{if !empty($p.current)}{assign var="here" value=$p.n}{/if}{/foreach}
<div class="tl-listfoot">
  <span class="text-secondary small">{$smLabel.pages_text|escape:"html":"ISO-8859-1"}</span>
  <nav aria-label="{$smLabel.pages_text|escape:"html":"ISO-8859-1"}">
    <ul class="pagination pagination-sm flex-wrap">
      {if $smPrevLink}<li class="page-item"><a class="page-link" href="{$smPrevLink|escape:"html"}">{$smLabel.previous_text|escape:"html":"ISO-8859-1"}</a></li>{else}<li class="page-item disabled"><span class="page-link">{$smLabel.previous_text|escape:"html":"ISO-8859-1"}</span></li>{/if}
      {foreach $smPages as $p}
      {if !empty($p.gap)}
      <li class="page-item disabled" aria-hidden="true"><span class="page-link">&hellip;</span></li>
      {else}
      <li class="page-item{if $p.current} active{elseif !$p@first && !$p@last && ($p.n eq $here - 2 || $p.n eq $here + 2)} d-none d-sm-block{/if}"{if $p.current} aria-current="page"{/if}><a class="page-link" href="{$p.link|escape:"html"}">{$p.n}</a></li>
      {/if}
      {/foreach}
      {if $smNextLink}<li class="page-item"><a class="page-link" href="{$smNextLink|escape:"html"}">{$smLabel.next_text|escape:"html":"ISO-8859-1"}</a></li>{else}<li class="page-item disabled"><span class="page-link">{$smLabel.next_text|escape:"html":"ISO-8859-1"}</span></li>{/if}
    </ul>
  </nav>
</div>
{/if}
