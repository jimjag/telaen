Telaen provides support for auto-SPAM detection and the
automatic movement of detected SPAM messages from the user's
Inbox to the user's SPAM folder.

It is off until the user sets a "SPAM sensitivity" in the
preferences: a setting of '0', the default, moves nothing.
With any other setting, a new message is moved if

  1. its Subject line starts with "*****SPAM*****" or
     "*****VIRUS*****" (in upper or lower case), or

  2. its X-Spam-Level header, as added by SpamAssassin (and
     others), has at least as many '*' (or '+') characters
     as the setting.

The header measures how "SPAM-worthy" a message is; a higher
number means it has more of the characteristics of SPAM. So
a setting of '1' moves the most and '9' the least.

Only mail that arrives after the first login is checked. Your
own filters go first: a message that a filter moves or deletes
is left alone. On IMAP, a message that you have already read
is not checked for spam, though your filters still apply.

A message that has already been in your Inbox, or that you
move or put in the Trash with Telaen, is neither filtered nor
checked when it comes (back) to the Inbox. So a message you
move out of the SPAM folder with Telaen stays where you put
it. Other mail that Telaen has listed in another folder (Sent
does not count) is not checked for spam either, but your
filters still apply to it: if you move it back with another
mail program, a filter may act on it again.

On a POP3 account the SPAM folder is part of Telaen, not of
the mail server. A moved message therefore leaves the server,
even if you keep a copy of your mail there, and it cannot be
moved back to the Inbox. "Empty Spam folder when you logout",
which is on by default, then deletes it for good. With the
default trash settings that happens at once to a message you
have not read; one you have read goes to the Trash first.

It should be noted that Telaen itself does not scan or parse
the messages themselves to determine if they are SPAM. Instead,
it relies on that parsing/filtering already being done at
the MTA/MDA layer. Telaen simply uses the results of that
previously performed scanning to know what to do with
the message.
