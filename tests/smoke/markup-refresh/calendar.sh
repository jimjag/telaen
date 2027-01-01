# The calendar of the refresh theme: a month in the rail, a day's events in a dialog.

# a day that is also today has a second class
expect_event_day() {
    expect 'class="tl-cal-event'
}

FRAGMENT='text/html-fragment'

expect_fragment() {
    reject '<html'
    reject '<body'
    reject 'webmail.'
    reject_inline
}
