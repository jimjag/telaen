# What the drivers need to know about the markup of the default theme. Sourced
# by lib.sh. Each helper reads the last response unless a file is named.

# rows [file]: the page with each table row on a line of its own
rows() {
    perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "${1:-$LAST}"
}

# uidl_of <subject> [file]: index and uidl of the listed message whose row mentions it
uidl_of() {
    rows "${2:-}" | LC_ALL=C grep -F -- "$1" | LC_ALL=C grep -oE "readmsg\([0-9]+,'[0-9a-f]+'\)" | head -1 \
        | sed -E "s/readmsg\(([0-9]+),'([0-9a-f]+)'\)/\1 \2/"
}

# row_uidl <subject> [file]: only its uidl
row_uidl() {
    uidl_of "$@" | cut -d' ' -f2
}

# listed_uidls: the uidl of every listed message, in order
listed_uidls() {
    LC_ALL=C grep -oE "readmsg\([0-9]+,'[0-9a-f]+'\)" "$LAST" | sed -E "s/.*'([0-9a-f]+)'.*/\1/" | uniq
}

# first_uidl: the uidl of the first listed message
first_uidl() {
    listed_uidls | head -1
}

# row_link <subject>: where the address in that row leads, read as a browser reads it
row_link() {
    rows | LC_ALL=C grep -F -- "$1" | sed -nE 's/.*href="(newmsg\.php[^"]*)".*/\1/p' | head -1 \
        | "${PHP:-php}" -r 'echo str_replace(" ", "%20", html_entity_decode(trim((string) fgets(STDIN)), ENT_QUOTES));'
}

# field_markup <name>: set FIELD to how that input is named, SIZE to what follows, Q to the quote of its value
field_markup() {
    Q='"'; SIZE=
    case $1 in
        to|cc|bcc|subject|sig|folder) Q="'" ;;
        real_name|reply_to) SIZE=' size="30"' ;;
    esac
    case $1 in
        srcFrom) FIELD="name=$1" ;;
        *) FIELD="name=$Q$1$Q" ;;
    esac
}

# expect_field <name> <escaped value>: an input of that name holds that value
expect_field() {
    field_markup "$1"
    expect "$FIELD$SIZE value=$Q$2$Q"
}

# expect_linked_field <name> <escaped value>: the same for a value that came in the address,
# where this theme leaves < and > as they are
expect_linked_field() {
    expect_field "$1" "$(printf '%s' "$2" | sed 's/&lt;/</g; s/&gt;/>/g')"
}

# expect_field_named <name>, reject_field_named <name>: whether there is an input of that name
expect_field_named() {
    field_markup "$1"
    expect "$FIELD"
}
reject_field_named() {
    field_markup "$1"
    reject "$FIELD"
}

# upload <request name> [curl args...]: post to upload.php as the compose page does
upload() {
    name=$1; shift
    req "$name" upload.php "$@"
}

# uploaded: id and name of each file in that answer, one on a line
uploaded() {
    perl -0ne 'print "$2 $1\n" while m{<td[^>]*>([^<]*)</td>(?:(?!<tr>).)*?delatt2\("([^"]*)"\)}gs' "$LAST" \
        | "${PHP:-php}" -r 'echo html_entity_decode(stream_get_contents(STDIN), ENT_QUOTES);'
}

# expect_contact <escaped name> <escaped address>: the compose page itself offers it.
# This theme has a window for that.
expect_contact() { :; }

# check_mail_file: the file with the script that checks the recipients
check_mail_file() {
    echo "$LAST"
}

# expect_msg_link, reject_msg_link: whether a search result opens a message
expect_msg_link() {
    expect "href=\"javascript:readmsg('"
}
reject_msg_link() {
    reject "href=\"javascript:readmsg('"
}

# expect_found_over_quota: what a search finds is listed, but not opened
expect_found_over_quota() {
    expect 'no_quota = true;'
}

# expect_viewable <file name>: the attachment opens in a window of its own
expect_viewable() {
    expect "name=$1' onclick=\"window.open(this.href"
}

# expect_download_only <file name>: its link is a plain one, so it is never opened
expect_download_only() {
    expect "name=$1'>"
}

# reject_turns: the last page has no character that turns the order of text round
reject_turns() { :; }

# expect_sender <escaped address>: the last page shows that address beside From:, without a limit if it stands alone
expect_sender() { :; }

# expect_neighbour <encoded folder> <uidl>: the read page leads to that message
expect_neighbour() {
    expect "readmsg.php?folder=$1&uidl=$2\""
}

# expect_dialog_done: the block or catch window was told to close
expect_dialog_done() {
    expect 'self.close'
}

# DIALOG_BACK: what this theme posts beside the choice in the block and catch forms
DIALOG_BACK=

# expect_dialogs: the read page has the headers, the new contacts and the senders to block
expect_dialogs() { :; }

# offered <ckaval|fFilter>: how many addresses the last page offers
offered() {
    LC_ALL=C grep -oF -- "name=\"$1[]\"" "$LAST" | wc -l | tr -d ' '
}

# expect_offer <ckaval|fFilter> <number>: the read page offers that many, where it has the dialogs
expect_offer() { :; }

# expect_filter_cell <escaped text>: a cell of the filter list holds it
expect_filter_cell() {
    expect "<td class=\"default\">$1</td>"
}

# expect_prefs_tab <prefs|filters>: the preferences open on that tab, which this theme does not have
expect_prefs_tab() { :; }

# expect_no_move: without a folder to move to, a filter cannot move; this theme offers it still
expect_no_move() { :; }

# The address book.
#   contact_link <opt> [start of an encoded id]  the query of the first such link, as a browser reads it
#   expect_contact_row <encoded id>              it is listed, with its links
#   expect_contact_text <text>                   that text is shown, also if it is not UTF-8
#   expect_contact_result <role> <text>          the page says that in a notice
#   expect_contact_pages <number> <contacts>     that page is open and lists so many; this theme lists all on each
contact_link() {
    LC_ALL=C grep -oE "opt=$1&id=${2:-}[^\"]*" "$LAST" | head -1
}
expect_contact_row() {
    expect "opt=dele&id=$1&"
}
expect_contact_text() { :; }
expect_contact_result() { :; }
expect_contact_pages() { :; }
#   expect_new_contact <number>                  the list of that page offers a new contact
#   expect_contact_back <number>                 Back leads to that page; to the first one in this theme
#   contact_page                                 the field with which the form posts the page, if it has one
expect_new_contact() {
    expect "location = 'addressbook.php?opt=new'"
}
expect_contact_back() {
    expect 'addressbook.php'
    reject 'addressbook.php?pag='
}
contact_page() { :; }

# expect_event_day: the calendar marks a day that has an event
expect_event_day() {
    expect "class='evt'"
}

# FRAGMENT: what this theme names in Accept when it asks for a month or a day's events
FRAGMENT='*/*'

# expect_fragment: the answer to that is a part of a page, where the theme takes one
expect_fragment() { :; }

# expect_shared_links <encoded folder> <token query>: Folders, Empty trash, Log out
# and Search name the folder and carry the token
expect_shared_links() {
    expect_shared_script "$@"
}
expect_shared_script() {
    expect "function folderlist() { location = 'folders.php?folder=$1'; }"
    expect "function emptytrash() { location = 'folders.php?empty=trash&folder=$1&goback=true&$2'; }"
    expect "function goend() { location = 'logout.php?$2'; }"
    expect "function search() { location = 'search.php?folder=$1'; }"
}

# expect_sorted <column> <ASC|DESC>: the list is sorted by it, and its heading has the arrow
expect_sorted() {
    case $1 in
        date) label='Date:' ;;
        subject) label='Subject:' ;;
        fromname) label='From:' ;;
        toname) label='To:' ;;
        size) label='Size' ;;
        *) label="no heading for $1" ;;
    esac
    [ "$2" = ASC ] && arrow=up || arrow=down
    expect "sort_colum = '$1';"
    expect "sortby('$1')\">$label&nbsp;<img src=\"images/arrow_$arrow.gif"
}

# reject_sorted: no heading has an arrow
reject_sorted() {
    reject 'images/arrow_'
}

# expect_open_folder <escaped name>: the form of the list acts on that folder
expect_open_folder() {
    expect_field folder "$1"
}

# expect_page_link <encoded folder> <number>: a link below the list to that page
expect_page_link() {
    expect "<a href='messages.php?folder=$1&pag=$2' class='navigation'>$2</a>"
}

# expect_over_quota: messages can be deleted, not opened or moved
expect_over_quota() {
    expect 'no_quota = true;'
}

# expect_login_page: what the login page has in this theme
expect_login_page() {
    expect 'onchange="selectLanguage()"'
}

# reject_missing_theme <key>, reject_only_theme: this theme offers every listed theme
reject_missing_theme() { :; }
reject_only_theme() { :; }

# The folder rail, which this theme does not have.
#   expect_shell                                        the last page has the rail
#   expect_rail_folder <encoded folder> <escaped name>  it lists the folder under that name
#   rail_unread <encoded folder>                        the number beside it, nothing for none
#   expect_rail_unread <encoded folder> <number>        that number, 0 for none
expect_shell() { :; }
expect_rail_folder() { :; }
rail_unread() { :; }
expect_rail_unread() { :; }

# stated_unread: how many unread messages the list page says there are
stated_unread() {
    n=$(LC_ALL=C grep -oE '<b>[0-9]+</b> unread' "$LAST" | head -1 | tr -dc 0-9)
    echo "${n:-0}"
}

# expect_print_page: what the print page has in this theme
expect_print_page() {
    expect 'self.print();'
}
