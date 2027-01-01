# The compose page of the default theme.

# Its fields are in double quotes; on a page without the shell, folder is not
field_markup() {
    Q='"'; SIZE=
    case $1 in
        folder) on_shell || Q="'" ;;
        real_name|reply_to) SIZE=' size="30"' ;;
    esac
    case $1 in
        srcFrom) FIELD="name=$1" ;;
        *) FIELD="name=$Q$1$Q" ;;
    esac
}

expect_linked_field() {
    expect_field "$@"
}

upload() {
    name=$1; shift
    req "$name" upload.php -H 'Accept: application/json' -D "$WORK/headers.txt" "$@"
    grep -qi '^Content-Type: application/json' "$WORK/headers.txt" \
        || { echo "  MISSING: $name was not answered with JSON"; FAILED=$((FAILED + 1)); }
}

uploaded() {
    "${PHP:-php}" -r 'foreach (json_decode(file_get_contents($argv[1]), true) ?? [] as $f) {
        if (isset($f["size"], $f["type"])) { echo "$f[id] $f[name]\n"; } }' "$LAST"
}

expect_contact() {
    expect "data-tl-name=\"$1\" data-tl-email=\"$2\""
}

check_mail_file() {
    echo "$HERE/../../public_html/inc/themes/default/telaen.js"
}
