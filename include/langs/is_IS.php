<?php

/*
 * Icelandic (Íslenska) (canonical list and phrasing)
 */

$lang = [];
//
// Date Format
// %d = day, %m = month, %y = year, %H = hour, %M = minutes
// for a complete list, see http://www.php.net/strftime
//
$lang['date_format'] = '%d/%m/%y %H:%M';

// CharSet
$lang['default_char_set'] = 'UTF-8';

// User-friendly names to system folders
$lang['inbox_extended'] = 'Innhólf';
$lang['sent_extended'] = 'Úthólf';
$lang['trash_extended'] = 'Rusl';
$lang['spam_extended'] = 'Ruslpóstur';
$lang['drafts_extended'] = 'Drög';

// Navigation texts
$lang['pages_text'] = 'Síður';
$lang['first_text'] = 'First';
$lang['previous_text'] = 'Fyrri';
$lang['next_text'] = 'Næsti';
$lang['last_text'] = 'Last';
$lang['total_text'] = 'Total';

// Mail Server Errors
$lang['err_login_msg'] = 'Login villa';
$lang['err_system_msg'] = 'System villa';
$lang['error_login'] = 'Vinsamlegast athugaðu notendanafni eða lykilorði og reyndu aftur';
$lang['error_connect'] = 'Tenging við póstþjón mistókst';
$lang['error_retrieving'] = 'Villa við að ná í póst, innhólf hefur breyst';
$lang['error_session_expired'] = 'lotan er útrunnið, vinsamlegast skráðu þig inn aftur';
$lang['error_other'] = 'Kerfisvilla, vinsamlegast hafið samband við kerfisstjóra';

// Invalid name of mailbox
$lang['error_invalid_name'] = 'Ólöglegt möppunafn - Notið aðeins stafi á bilunum  A-Z, 0-9, .- og bil';

// Validations when sending mails
$lang['error_no_recipients'] = 'Þú átt eftir að setja inn viðtakanda!';
$lang['error_compose_invalid_mail1_s'] = 'Netfangið er ólöglegt';
$lang['error_compose_invalid_mail1_p'] = 'Þessi netföng eru ólögleg';
$lang['error_compose_invalid_mail2_s'] = 'Athugaðu netfangið áður en þú sendir aftur';
$lang['error_compose_invalid_mail2_p'] = 'Athugaðu netföngin áður en þú sendir aftur';

// Confirmation of delete
$lang['confirm_delete'] = 'Viltu örugglega eyða þessum pósti?';

// If the message no have a subject or sender
$lang['no_subject_text'] = '[Án titils]';
$lang['no_sender_text'] = '[Sendandi óþekktur]';
$lang['no_recipient_text'] = '[Viðtakandi óþekktur]';

// If the quota limit was exceeded
$lang['quota_exceeded'] = 'Ekki nóg pláss!\nVinsamlegast eyðið út gömlum póstum';
$lang['quota_usage_info'] = 'Stærðartakmörk';
$lang['quota_usage_used'] = 'Notuð';
$lang['quota_usage_of'] = 'af';
$lang['quota_usage_avail'] = 'laus';

// Menu
$lang['messages_mnu'] = 'Skilaboð';
$lang['read_menu'] = 'Read E-Mail(s)';
$lang['compose_mnu'] = 'Skrifa';
$lang['refresh_mnu'] = 'Endurhlaða';
$lang['folders_mnu'] = 'Möppur';
$lang['search_mnu'] = 'Leita';
$lang['address_mnu'] = 'Nafnabók';
$lang['empty_trash_mnu'] = 'Tæma rusl';
$lang['prefs_mnu'] = 'Stillingar';
$lang['logoff_mnu'] = 'Útskráning';

// Reply
$lang['reply_prefix'] = 'Svar:';
$lang['forward_prefix'] = 'Áframsent:';
$lang['reply_delimiter'] = '--------- Þú skrifaðir --------';
$lang['reply_from_hea'] = 'Frá:';
$lang['reply_to_hea'] = 'Til:';
$lang['reply_cc_hea'] = 'Afrit:';
$lang['reply_date_hea'] = 'Dags:';
$lang['reply_subject_hea'] = 'Efni:';
// done


// page-specific vars

// [Headers]
$lang['key_hea'] = 'Lykill';
$lang['value_hea'] = 'Gildi';

// [Folders]
$lang['fld_name_hea'] = 'Mappa';
$lang['fld_messages_hea'] = 'Skilaboð';
$lang['fld_size_hea'] = 'Stærð';
$lang['fld_empty_hea'] = 'Tæma';
$lang['fld_delete_hea'] = 'Eyða';
$lang['fld_total'] = 'Samtals:';
$lang['fld_make_new'] = 'Búa til nýja möppu';
$lang['folders_to'] = 'Möppur í';

// [MessageList]
$lang['messages_to'] = 'Skilaboð til ';
$lang['no_messages'] = 'Engin ný skilaboð í ';
$lang['delete_selected_mnu'] = 'Eyða völdum skilaboðum';
$lang['move_selected_mnu'] = 'Færa völd skilaboð í ';
$lang['mark_selected_mnu'] = 'Mark as read'; // FIXME: need translation
$lang['unmark_selected_mnu'] = 'Mark as unread'; // FIXME: need translation
$lang['move_selected_to_trash_mnu'] = 'Move to Trash'; // FIXME: need translation


$lang['delete_mnu'] = 'Eyða';
$lang['move_mnu'] = 'Færa í';
$lang['subject_hea'] = 'Efni:';
$lang['from_hea'] = 'Frá:';
$lang['to_hea'] = 'Til:';
$lang['date_hea'] = 'Dags:';
$lang['size_hea'] = 'Stærð';
$lang['have_spam'] = 'You have Spam (check Spam folder)'; // FIXME: need translation

$lang['msg_you_have'] = 'Þú átt';
$lang['msg_message'] = 'skilaboð';
$lang['msg_messages'] = 'skilaboð';

$lang['msg_more_unread'] = 'ólesin';
$lang['msg_one_unread'] = 'ólesið';
$lang['msg_none_unread'] = 'ekkert ólesið';
$lang['msg_in_the_folder'] = 'í möppunni';


// [Login]
$lang['lgn_title'] = 'Innskráning';
$lang['lgn_welcome_msg'] = 'Velkomin, skráðu þig inn';
$lang['lng_user_email'] = 'Netfang';
$lang['lng_user_name'] = 'Notandanafn';
$lang['lng_user_pwd'] = 'Lykilorð';
$lang['lng_server'] = 'Server';
$lang['lng_theme'] = 'Útlit';
$lang['lng_language'] = 'Tungumál';
$lang['lng_login_btn'] = 'Innskráning &gt;&gt;';
$lang['lng_cookie_not_enabled'] = 'Cookies must be enabled'; // FIXME: need translation
$lang['lng_cookie_not_valid'] = 'Cookie Security Check Failed'; // FIXME: need translation

// [Newmessage]

$lang['newmsg_title'] = 'Compose mail';

$lang['to_hea'] = 'Til:';
$lang['cc_hea'] = 'Afrit:';
$lang['bcc_hea'] = 'Blint afrit:';
$lang['subject_hea'] = 'Efni:';
$lang['address_tip'] = 'Úr nafnabók';

$lang['attach_hea'] = 'Viðhengi:';
$lang['attch_add_new'] = 'Bæta við nýrri skrá';
$lang['attch_name_hea'] = 'Nafn';
$lang['attch_size'] = 'Stærð';
$lang['attch_type_hea'] = 'Tegund';
$lang['attch_dele_hea'] = 'Eyða';
$lang['attch_no_hea'] = 'Engin viðhengi';

$lang['add_signature'] = 'Bæta við undirskrift';
$lang['send_text'] = 'Senda';

$lang['result_error'] = 'Ekki tókst að senda!';
$lang['result_success'] = 'Skilaboð send!';
$lang['nav_continue'] = 'Halda áfram';
$lang['nav_back'] = 'Til baka';

$lang['up_title'] = 'Bæta við skrá';
$lang['up_information_text'] = 'Velja skrá';
$lang['up_button_text'] = 'Hengja við';

$lang['require_receipt'] = 'Return receipt'; // FIXME: need translation

$lang['priority_text'] = 'Forgangur';
$lang['priority_low'] = 'Lítill';
$lang['priority_normal'] = 'Venjulegur';
$lang['priority_high'] = 'Mikill';

// [Preferences]
$lang['prf_title'] = 'Stillingar';
$lang['prf_general_title'] = 'Almennar upplýsingar';
$lang['prf_name'] = 'Nafn';
$lang['prf_reply_to'] = 'Svar til netfangs';
$lang['prf_time_zone'] = 'Tímasvæði';
$lang['prf_trash_title'] = 'Rusl';
$lang['prf_save_to_trash'] = 'Þegar skilaboðum er <b>eytt</b>, færa í ';
$lang['prf_save_only_read'] = 'Vista aðeins <b>lesin skilaboð</b> í ';
$lang['prf_empty_on_exit'] = '<b>Tæma</b> rusl við útskráningu';
$lang['prf_empty_spam_on_exit'] = '<b>Empty</b> Spam folder when you logout'; // FIXME: need translation
$lang['prf_unmark_read_on_exit'] = 'Reset READ messages as UNREAD when you logout'; // FIXME: need translation
$lang['prf_sent_title'] = 'Úthólf';
$lang['prf_save_sent'] = 'Vista <b>send skilaboð</b> í ';
$lang['prf_messages_title'] = 'Skilaboð';
$lang['prf_page_limit'] = 'Mesti fjöldi skilaboða á síðu';
$lang['prf_signature_title'] = 'Undirskrift';
$lang['prf_signature'] = 'Búðu til undirskrift þína';
$lang['prf_auto_add_sign'] = 'Bæta undirskrift við öll skilaboð sem eru send';
$lang['prf_save_button'] = 'Vista';
$lang['prf_display_images'] = 'Sýna myndir sem fylgja með skilaboðum';
$lang['prf_default_editor_mode'] = 'Venjulegur ritill';
$lang['prf_default_editor_mode_text'] = '"Venjulegur texti"';
$lang['prf_default_editor_mode_html'] = '"HTML texti (Fyrir IE5 eða nýrri)"';
$lang['prf_time_to_refesh'] = 'Athuga ný skilaboð hverjar (mínútur)';
$lang['prf_spam_level'] = 'SPAM sensitivity (0 = Disabled, 1 = Very High, 9 = Very Low)'; // FIXME: need translation
$lang['prf_auto_require_receipt'] = 'Require read receipt by default'; // FIXME: need translation
$lang['prf_keep_on_server'] = 'Halda tölvupóst á miðlara - engin staðbundin möppur';

$lang['prf_msg_saved'] = 'Preferences saved'; // FIXME: need translation

// filters
$lang ['filter_title'] = 'Síur';

$lang['filter_new'] = 'Búa til síu';
$lang['filter_desc'] = 'Veldu leitarskilyrði og aðgerð fyrir textaboð';
$lang['filter_list'] = 'Núverandi síur';

$lang['filter_field_from'] = 'From';
$lang['filter_field_to'] = 'Til';
$lang['filter_field_subject'] = 'Subject';
$lang['filter_field_header'] = 'haus';
$lang['filter_field_body'] = 'Body';

$lang['filter_type_move'] = 'Færa';
$lang['filter_type_delete'] = 'Eyða';
$lang['filter_type_mark'] = 'Merkja sem lesið';

$lang['filter_add'] = 'Bæta við síu';
$lang['filter_delete'] = 'Eyða';
$lang['filter_delete_selected'] = 'Eyða völdum síur';

$lang['filter_field'] = 'Sía á sviði';
$lang['filter_match'] = 'Leita';
$lang['filter_type'] = 'Action';
$lang['filter_folder'] = 'Destination mappa';

$lang['filter_msg_nofilters'] = 'Engar síur í boði.';
$lang['filter_msg_added'] = 'Síu bætt við';
$lang['filter_msg_deleted'] = 'Sía eytt';

// [Catch]
$lang['ctc_title'] = 'Bæta við í nafnabók';
$lang['ctc_information'] = 'Sýnir aðeins netföng sem eru ekki í nafnabók';
$lang['ctc_name'] = 'Nafn';
$lang['ctc_email'] = 'Netfang';
$lang['ctc_no_address'] = 'Ekkert netfang til';
$lang['ctc_close'] = 'Loka';
$lang['ctc_save'] = 'Vista';

// [Readmsg]
$lang['next_mnu'] = 'Næsti';
$lang['previous_mnu'] = 'Fyrri';
$lang['back_mnu'] = 'Til baka';
$lang['reply_mnu'] = 'Svara';
$lang['reply_all_mnu'] = 'Svara öllum';
$lang['forward_mnu'] = 'Áframsenda';
$lang['headers_mnu'] = 'Haus';
$lang['move_mnu'] = 'Færa í';
$lang['move_to_trash_mnu'] = 'Henda í ruslið';
$lang['delete_mnu'] = 'Eyða';
$lang['print_mnu'] = 'Prenta';
$lang['download_mnu'] = 'Download'; // FIXME: need translation

$lang['from_hea'] = 'Frá:';
$lang['to_hea'] = 'Til:';
$lang['cc_hea'] = 'Afrit:';
$lang['date_hea'] = 'Dags:';
$lang['subject_hea'] = 'Efni:';
$lang['attach_hea'] = 'Viðhengi:';

$lang['attch_name_hea'] = 'Nafn';
$lang['attch_force_hea'] = 'Vista á tölvu';
$lang['attch_type_hea'] = 'Tegund';
$lang['attch_size_hea'] = 'Stærð';
$lang['catch_address'] = 'Bæta við í nafnabók';
$lang['block_address'] = 'Block address';

// [Search]
$lang['sch_title'] = 'Search';
$lang['sch_information_text'] = 'Settu inn orð eða orðasamband sem þú vilt leita eftir<br>Leitað verður í lesnum skilaboðum';
$lang['sch_button_text'] = 'Leit &gt;&gt;';
$lang['sch_subject_hea'] = 'Efni';
$lang['sch_from_hea'] = 'Frá';
$lang['sch_date_hea'] = 'Dags';
$lang['sch_body_hea'] = 'Skilaboð';
$lang['sch_folder_hea'] = 'Mappa';
$lang['sch_no_results'] = 'Engin skilaboð fundust';

// [QuickAddress]
$lang['qad_title'] = 'Nafnabók';
$lang['qad_select_address'] = 'Veldu tengilið';
$lang['qad_to'] = 'Til';
$lang['qad_cc'] = 'Afrit';
$lang['qad_bcc'] = 'Blint afrit';

// [AddressBook]
// edit/display
$lang['adr_title'] = 'Nafnabók';
$lang['adr_name'] = 'Nafn';
$lang['adr_email'] = 'Netfang';
$lang['adr_street'] = 'Heimilisfang';
$lang['adr_city'] = 'Borg';
$lang['adr_state'] = 'Land';
$lang['adr_work'] = 'Vinna';
$lang['adr_back'] = 'Til baka';
$lang['adr_save'] = 'Vista';
$lang['adr_phone'] = 'Phone';
$lang['adr_cell'] = 'Cell';
$lang['adr_note'] = 'Notes';

// list
$lang['adr_name_hea'] = 'Nafn';
$lang['adr_email_hea'] = 'Netfang';
$lang['adr_edit_hea'] = 'Breyta';
$lang['adr_expo_hea'] = 'Flytja út';
$lang['adr_dele_hea'] = 'Eyða';
$lang['adr_new_entry'] = 'Nýr tengiliður';

$lang['addr_saved'] = 'Tengiliður hefur verið vistaður';
$lang['addr_added'] = 'Tengilið hefur verið bætt við';
$lang['addr_deleted'] = 'Tengilið hefur veið eytt';


// [BlockSender]
$lang['blk_title'] = 'Block sender'; // FIXME: need translation
$lang['blk_information'] = 'Only shows e-mails that are not in the filter yet'; // FIXME: need translation
$lang['blk_email'] = 'E-mail';
$lang['blk_no_address'] = 'No address available'; // FIXME: need translation
$lang['blk_close'] = 'Loka';
$lang['blk_save'] = 'Vista';

// [Event]
$lang['evt_title'] = 'Dagatalsviðburður';
$lang['evt_save'] = 'Vista';
$lang['evt_delete'] = 'Eyða';
$lang['evt_stop'] = 'Lokatími';
$lang['evt_start'] = 'Upphafstími';
