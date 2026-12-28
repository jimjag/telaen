<?php
/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

/**
 * The few calls that lib/roundcube/ makes into the rest of Roundcube
 */
class rcube_utils
{
    public static function strtotime($date)
    {
        return (int) strtotime((string) $date);
    }

    public static function proxy_protocol_header($options = null)
    {
        return '';
    }

    public static function remove_subject_prefix($subject)
    {
        return trim(preg_replace('/^((re|fwd?)(\[\d+\])?:\s*)+/i', '', $subject));
    }
}
