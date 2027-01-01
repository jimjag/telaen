# Helpers for the smoke drivers. Source after setting WORK and BASE.
OUT="$WORK/out"; JAR="$WORK/cookies.txt"
mkdir -p "$OUT"; : > "$JAR"
curl -s -o /dev/null "$BASE/index.php" || { echo "no site at $BASE" >&2; exit 1; }
N=0; FAILED=0
. "$HERE/markup-${TLN_THEME:-default}.sh"

# req <name> <path> [curl args...]: fetch, follow redirects, keep the body
req() {
    name=$1; path=$2; shift 2
    N=$((N + 1)); file=$(printf '%s/%02d-%s.html' "$OUT" "$N" "$name")
    code=$(curl -s -L -b "$JAR" -c "$JAR" -o "$file" -w '%{http_code} %{url_effective}' "$@" "$BASE/$path")
    printf '%-22s %s\n' "$name" "$code"
    LAST=$file
}

# expect <text>: the last response must contain it
expect() {
    if ! grep -qF -- "$1" "$LAST"; then
        echo "  MISSING in $(basename "$LAST"): $1"; FAILED=$((FAILED + 1))
    fi
}

# reject <text>: the last response must not contain it
reject() {
    if grep -qF -- "$1" "$LAST"; then
        echo "  UNEXPECTED in $(basename "$LAST"): $1"; FAILED=$((FAILED + 1))
    fi
}

# at <text>: the last request must have ended at an address containing it
at() {
    case $code in
        *"$1"*) ;;
        *) echo "  MISSING in the address of $(basename "$LAST"): $1, not $code"; FAILED=$((FAILED + 1)) ;;
    esac
}

# every script served or loaded must parse
scripts() {
    if ! command -v node >/dev/null; then
        echo "--- node not found: scripts not checked"; return
    fi
    set -- "$OUT"/*.html "$HERE"/../../public_html/inc/js/*.js
    for f in "$HERE"/../../public_html/inc/themes/*/telaen.js; do
        [ -f "$f" ] && set -- "$@" "$f"
    done
    node "$HERE/jscheck.js" "$@" > "$WORK/scripts.txt"
    if ! grep -q '^checked [1-9]' "$WORK/scripts.txt"; then
        echo "  MISSING: no script was checked"; FAILED=$((FAILED + 1))
    fi
    while IFS= read -r line; do
        case $line in
            'checked '*) ;;
            *) echo "  UNEXPECTED script error in $line"; FAILED=$((FAILED + 1)) ;;
        esac
    done < "$WORK/scripts.txt"
}

# PHP diagnostics logged while serving the requests, most frequent first
report() {
    scripts
    echo "--- PHP diagnostics"
    LC_ALL=C grep -E '^\[[^]]*\] PHP ' "$WORK/php-error.log" | grep -v '^\[[^]]*\] PHP +[0-9]+\. \|PHP Stack trace' \
        | sed -E 's/^\[[^]]*\] PHP //; s#/[^ ]*/telaen-project/##g; s#/[^ ]*/smarty_ct/[^ ]*_0\.file_#smarty_ct:#' \
        | sort | uniq -c | sort -rn > "$WORK/diag.txt"
    cat "$WORK/diag.txt"
    DIAG=$(wc -l < "$WORK/diag.txt" | tr -d ' ')
    echo "--- $N requests, $DIAG distinct diagnostics, $FAILED failed expectations"
    [ "$DIAG" -eq 0 ] && [ "$FAILED" -eq 0 ]
}
