# The dialogs of the read page of the refresh theme.

DIALOG_BACK='back=read'

expect_dialog_done() {
    at 'readmsg.php?folder='
    expect_shell
}

expect_dialogs() {
    for id in tlHeaders tlCatch tlBlock; do
        expect "data-bs-target=\"#$id\""
        expect "id=\"$id\" tabindex=\"-1\""
    done
}

expect_offer() {
    [ "$(offered "$1")" = "$2" ] \
        || { echo "  MISSING in $(basename "$LAST"): the $2 addresses of the read page for $1, there are $(offered "$1")"; FAILED=$((FAILED + 1)); }
}
