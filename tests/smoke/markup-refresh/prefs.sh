# The preferences page of the refresh theme.

expect_field() {
    field_markup "$1"
    case $1 in real_name|reply_to) SIZE= ;; esac
    expect "$FIELD$SIZE value=$Q$2$Q"
}

expect_filter_cell() {
    expect "<td class=\"text-break\">$1</td>"
}

expect_prefs_tab() {
    expect "id=\"tab-$1\" aria-controls=\"pane-$1\" aria-selected=\"true\""
    expect "class=\"tab-pane active\" id=\"pane-$1\""
}

expect_no_move() {
    expect '<option value="1" disabled>Move</option>'
}
