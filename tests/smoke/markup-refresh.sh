# What the drivers need to know about the markup of the refresh theme: the
# default theme's helpers, and one file for each page that has new markup.
. "$HERE/markup-default.sh"

# reject_inline: the last page has no script, handler or javascript: address of its own.
# It reads the tags as a browser does. Markup it cannot follow to its end is reported too.
reject_inline() {
    found=$(perl -0777 -e '
        $_ = <> // "";
        my $s = "\\t\\n\\f\\r ";     # \s has one more, which is no space in HTML
        sub found { print "$_[0]; " }
        sub stop { found("unclosed $_[0]"); exit }
        /\S/ or stop("page");
        while (/</g) {
            if (/\G!--/gc) { /\G(?:-?>|.*?--!?>)/gcs or stop("comment"); next }
            if (/\G!\[CDATA\[/) { found("CDATA"); next }
            if (/\G(?:[!?]|\/(?![a-z]))/gci) { /\G[^>]*>/gc or stop("declaration"); next }
            /\G(\/?)([a-z][^$s\/>]*)/gci or next;
            my ($end, $tag) = ($1, lc $2);
            until (/\G[$s\/]*>/gc) {
                /\G[$s\/]*(=?[^$s\/>=]+|=)/gc or stop($tag);
                my ($name, $value) = (lc $1, "");
                if (/\G[$s]*=[$s]*/gc && !/\G(?=>)/gc) {
                    /\G(?|"([^"]*)"|\x27([^\x27]*)\x27|([^"\x27$s>][^$s>]*))/gc or stop($tag);
                    $value = $1;
                }
                next if $end;
                $value =~ s/&colon;/:/g;
                $value =~ s/&(?:Tab|NewLine);//g;
                $value =~ s/&#(?:x0*([0-9a-f]{1,6})|0*([0-9]{1,7}));?/chr(defined $1 ? hex $1 : $2)/gie;
                $value =~ tr/\t\n\r//d;
                found("$tag $name") if $name =~ /^on/ || $name eq "srcdoc";
                found("$tag $name=$1") if $value =~ /^[\x00-\x20]*(javascript:|data:(?!image\/))/i;
            }
            if (!$end && $tag =~ /^(?:script|style|title|textarea|iframe|xmp|noembed|noframes|noscript)$/) {
                /\G(.*?)(?=<\/${tag}[$s\/>])/gcsi or stop($tag);
                found("text of $tag") if $tag eq "script" ? $1 =~ /\S/ : $1 =~ /</;
            }
        }' "$LAST" 2>&1)
    [ -z "$found" ] || { echo "  UNEXPECTED in $(basename "$LAST"): inline script: $found"; FAILED=$((FAILED + 1)); }
}

# What reject_inline must report, and what it must let pass
while read -r verdict sample; do
    printf '<!DOCTYPE html><p>%b</p>' "$sample" > "$WORK/sample.html"
    got=$(LAST="$WORK/sample.html"; FAILED=0; reject_inline >/dev/null; [ "$FAILED" -eq 0 ] && echo safe || echo runs)
    [ "$got" = "$verdict" ] || { echo "  MISSING: reject_inline takes as $got: $sample"; FAILED=$((FAILED + 1)); }
done <<'SAMPLES'
runs <p onclick="XSS()">x</p>
runs <img src=x oNerror = XSS()>
runs <script>XSS()</script>
runs <script src="data:,XSS()"></script>
runs <a href="javascript:XSS()">x</a>
runs <a href=" java&#9;script&colon;XSS()">x</a>
runs <iframe srcdoc="&lt;img src=x onerror=parent.XSS()&gt;"></iframe>
runs <input value="" autofocus onfocus=XSS() y="">
runs <input value="" x==" autofocus onfocus=XSS() y="">
runs <input value="" x=\v" autofocus onfocus=XSS() y="">
runs <input autofocus title='a="' onfocus=XSS() alt='"'>
runs <a title="<textarea>" href=javascript:XSS() id=go alt="</textarea>">x</a>
runs <a title="&lt;textarea>" href=javascript:XSS() id=go alt="&lt;/textarea>">x</a>
runs <!-- <a title=" --><img src=x onerror=XSS()><!-- "> -->
runs </p title="><a title="><img src=x onerror=XSS()>">
runs <textarea></textarea><img src=x onerror=XSS()></textarea>
runs <svg><style><img src=x onerror=XSS()></style></svg>
safe <input value="&quot; onfocus=XSS">
safe <input value='" onfocus=XSS'>
safe <a title="a > b onclick=x" href="inc/a.js?b=javascript:">onclick="x" javascript:</a>
safe <textarea name="body">&lt;a onclick="x" href="javascript:XSS()"&gt; denied:javascript:XSS()</textarea>
safe <script src="inc/a.js"></script><!-- <p onclick="x"> -->
SAMPLES

for page_markup in "$HERE"/markup-refresh/*.sh; do
    [ ! -f "$page_markup" ] || . "$page_markup"
done
