{* Text from mail: include this, then print it with {call tl_plain text=…}. A blank text comes out empty or as one space. *}
{* Characters that turn the order of text round, also outside a bdi that they end, and spaces and line ends that HTML
   does not fold. A plain space takes their place: with nothing there, the bytes around one could make another. *}
{assign var="odd" value='/(?:[\x09-\x0D\x20]|\xC2[\x85\xA0]|\xE1\x9A\x80|\xE2\x80[\x80-\x8B\xA8-\xAF]|\xE2\x81[\x9F\xA6-\xA9]|\xE2\xA0\x80|\xE3\x80\x80|\xE3\x85\xA4|\xE1\x85[\x9F\xA0]|\xEF\xBE\xA0)++/' scope="root"}
{* Escaped as ISO-8859-1, or one byte that is not UTF-8 would empty it. A replacement that fails gives null; then ? stands for all but ASCII. *}
{function name="tl_plain"}{$plain = $text|regex_replace:$odd:' '}{if $plain === null}{$plain = $text|regex_replace:'/[^\x20-\x7E]/':'?'}{/if}{$plain|escape:"html":"ISO-8859-1"}{/function}
