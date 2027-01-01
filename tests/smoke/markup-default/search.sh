# The search page of the default theme. Its rows are those of the message list.

expect_field_named() {
    case $1 in
        srcFrom) expect 'name="srcFrom"' ;;
        *) field_markup "$1"; expect "$FIELD" ;;
    esac
}

MSG_LINK='class="tl-msg-subject"><a href="readmsg.php?'
expect_msg_link() {
    expect "$MSG_LINK"
}
reject_msg_link() {
    reject "$MSG_LINK"
}

expect_found_over_quota() {
    expect 'Not enough space in your inbox'
    expect '<li class="tl-msg'
    reject 'href="readmsg.php?'
}
