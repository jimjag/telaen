{* smCal is MyMonth::monthData(). Its event texts are HTML, sanitized when they were saved. *}
<div id="tlCal" data-tl-mon="{$smCal.mon}" data-tl-year="{$smCal.year}">
<table class="tl-cal">
<caption><a href="#" id="tlCalPrev" data-tl-month="{$smCal.prev.mon}" data-tl-year="{$smCal.prev.year}" title="{$smLabel.prev_month|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.prev_month|escape:"html":"ISO-8859-1"}"><i class="bi bi-chevron-left"></i></a> <a href="#" id="tlCalToday" class="tl-cal-month" data-tl-month="{$smCal.today.mon}" data-tl-year="{$smCal.today.year}">{$smCal.month} {$smCal.year}</a> <a href="#" id="tlCalNext" data-tl-month="{$smCal.next.mon}" data-tl-year="{$smCal.next.year}" title="{$smLabel.next_month|escape:"html":"ISO-8859-1"}" aria-label="{$smLabel.next_month|escape:"html":"ISO-8859-1"}"><i class="bi bi-chevron-right"></i></a></caption>
<thead><tr><th scope="col">Su</th><th scope="col">Mo</th><th scope="col">Tu</th><th scope="col">We</th><th scope="col">Th</th><th scope="col">Fr</th><th scope="col">Sa</th></tr></thead>
<tbody>
{foreach $smCal.weeks as $week}
<tr>{foreach $week as $d}<td>{if $d}<a href="#" id="{$d.id}" data-tl-day{if $d.events} class="tl-cal-event{if $d.today} tl-cal-today{/if}" aria-describedby="i{$d.id}"{elseif $d.today} class="tl-cal-today"{/if}{if $d.today} aria-current="date"{/if}>{$d.day}</a>{if $d.events}<div class="tl-cal-info" id="i{$d.id}"><b>{$smCal.month} {$d.day}, {$smCal.year}</b>{foreach $d.events as $e}<div class="mt-1"><span class="text-secondary">{$e.start} &ndash; {$e.stop}</span> <div>{$e.text}</div></div>{/foreach}</div>{/if}{/if}</td>{/foreach}</tr>
{/foreach}
</tbody>
</table>
</div>
