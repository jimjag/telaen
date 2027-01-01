# The read page of the refresh theme.

expect_neighbour() {
    expect "href=\"readmsg.php?folder=$1&amp;uidl=$2\""
}

expect_viewable() {
    expect "name=$1\" target=\"_blank\" rel=\"noopener\">"
}

expect_download_only() {
    expect "name=$1\">"
}

reject_turns() {
    if perl -ne '$found = 1 if /\xE2\x80[\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/; END { exit !$found }' "$LAST"; then
        echo "  UNEXPECTED in $(basename "$LAST"): a character that turns text round"; FAILED=$((FAILED + 1))
    fi
}

expect_sender() {
    LC_ALL=C grep -qF -- "<span class=\"text-secondary\"><bdi dir=\"ltr\">&lt;$1&gt;</bdi>" "$LAST" && return
    line=$(LC_ALL=C grep -F -- "<bdi dir=\"ltr\">$1</bdi></a>" "$LAST" | LC_ALL=C grep -F 'tl-from-name')
    case $line in
        *tl-from-limit*|'') echo "  MISSING in $(basename "$LAST"): the whole address of the sender, $1"; FAILED=$((FAILED + 1)) ;;
    esac
}
