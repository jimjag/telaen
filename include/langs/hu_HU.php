<?php

/*
 * Hungarian (Magyar) (canonical list and phrasing)
 */

$lang = [];
//
// Date Format
// %d = day, %m = month, %y = year, %H = hour, %M = minutes
// for a complete list, see http://www.php.net/strftime
//
$lang['date_format'] = '%y/%m/%d %H:%M';

// CharSet
$lang['default_char_set'] = 'UTF-8';

// User-friendly names to system folders
$lang['inbox_extended'] = 'Érkezett';
$lang['sent_extended'] = 'Elküldött';
$lang['trash_extended'] = 'Kuka';
$lang['spam_extended'] = 'Spam';
$lang['drafts_extended'] = 'Vázlatok';

// Navigation texts
$lang['pages_text'] = 'Pages';
$lang['first_text'] = 'First';
$lang['previous_text'] = 'Előző';
$lang['next_text'] = 'Következő';
$lang['last_text'] = 'Last';
$lang['total_text'] = 'Total';

// Mail Server Errors
$lang['err_login_msg'] = 'Login error'; // FIXME: need translation
$lang['err_system_msg'] = 'System error'; // FIXME: need translation
$lang['error_login'] = 'Please check your username or password and try again'; // FIXME: need translation
$lang['error_connect'] = 'Nem sikerült a POP szerverhez kapcsolódás.';
$lang['error_retrieving'] = 'Az üzenet nem lett letöltve.';
$lang['error_session_expired'] = 'Your session is expired, please login again'; // FIXME: need translation
$lang['error_other'] = 'Váratlan hiba történt. Lépj kapcsolatba az adminisztrátorral.';

// Invalid name of mailbox
$lang['error_invalid_name'] = 'Hibás bejegyzés - csak A-Z, 0-9, .- és szóköz karaktereket használj';

// Validations when sending mails
$lang['error_no_recipients'] = 'Adj meg egy e-mail címet!';
$lang['error_compose_invalid_mail1_s'] = 'Hibás e-mail cím';
$lang['error_compose_invalid_mail1_p'] = 'Hibás e-mail cím';
$lang['error_compose_invalid_mail2_s'] = 'Ellenőrizd mielőtt elküldöd';
$lang['error_compose_invalid_mail2_p'] = 'Ellenőrizd mielőtt elküldöd';

// Confirmation of delete
$lang['confirm_delete'] = 'Valóban törölni akarod ezt az üzenetet?';

// If the message no have a subject or sender
$lang['no_subject_text'] = '[nincs tárgy]';
$lang['no_sender_text'] = '[ismeretlen]';
$lang['no_recipient_text'] = '[ismeretlen címzett]';

// If the quota limit was exceeded
$lang['quota_exceeded'] = 'A tárhelyed betelt.\nTöröld a régi üzeneteid a beérkezett üzenetek mappából és próbáld újra!';
$lang['quota_usage_info'] = 'Tárhely használat';
$lang['quota_usage_used'] = '';
$lang['quota_usage_of'] = 'foglalt az engedélyezett';
$lang['quota_usage_avail'] = '-ból';

// Menu
$lang['messages_mnu'] = 'Érkezett';
$lang['read_menu'] = 'Levelek olvasása';
$lang['compose_mnu'] = 'Levél írása';
$lang['refresh_mnu'] = 'Frissítés';
$lang['folders_mnu'] = 'Mappák';
$lang['search_mnu'] = 'Keresés';
$lang['address_mnu'] = 'Címek';
$lang['empty_trash_mnu'] = 'Kuka ürítése';
$lang['prefs_mnu'] = 'Beállítások';
$lang['logoff_mnu'] = 'Kijelentkezés';

// Reply
$lang['reply_prefix'] = 'RE:';
$lang['forward_prefix'] = 'FW:';
$lang['reply_delimiter'] = '--------- Eredeti üzenet --------';
$lang['reply_from_hea'] = 'Küldő:';
$lang['reply_to_hea'] = 'Címzett:';
$lang['reply_cc_hea'] = 'Másolatot kap:';
$lang['reply_date_hea'] = 'Dátum:';
$lang['reply_subject_hea'] = 'Tárgy:';
// done


// page-specific vars

// [Headers]
$lang['key_hea'] = 'Kulcs';
$lang['value_hea'] = 'Érték';

// [Folders]
$lang['fld_name_hea'] = 'Mappák';
$lang['fld_messages_hea'] = 'Üzenetek';
$lang['fld_size_hea'] = 'Méret';
$lang['fld_empty_hea'] = 'Kiürítés';
$lang['fld_delete_hea'] = 'Törlés';
$lang['fld_total'] = 'Összesen:';
$lang['fld_make_new'] = 'Új mappa';
$lang['folders_to'] = 'Mappák';

// [MessageList]
$lang['messages_to'] = 'Üzenetek: ';
$lang['no_messages'] = 'Nincs üzenet a következő mappában:';
$lang['delete_selected_mnu'] = 'Kijelölt üzenetek törlése';
$lang['move_selected_mnu'] = 'Kijelölt üzenetek áthelyezése';
$lang['mark_selected_mnu'] = 'Megjelölés olvasottként';
$lang['unmark_selected_mnu'] = 'Megjelölés olvasatlanként';
$lang['move_selected_to_trash_mnu'] = 'Kijelölt üzenetek áthelyezése a Kukába';


$lang['delete_mnu'] = 'Törlés';
$lang['move_mnu'] = 'Áthelyez';
$lang['subject_hea'] = 'Tárgy:';
$lang['from_hea'] = 'Küldő:';
$lang['to_hea'] = 'Cimzett:';
$lang['date_hea'] = 'Dátum:';
$lang['size_hea'] = 'Méret';
$lang['have_spam'] = 'Önnek spam levele érkezett (tekintse meg Spam mappáját)';

$lang['msg_you_have'] = '';
$lang['msg_message'] = 'üzeneted van';
$lang['msg_messages'] = 'üzeneted van';

$lang['msg_more_unread'] = 'olvasatlan';
$lang['msg_one_unread'] = 'olvasatlan';
$lang['msg_none_unread'] = 'nincs olvasatlan';
$lang['msg_in_the_folder'] = 'a következő mappában:';


// [Login]
$lang['lgn_title'] = 'Bejelentkezés';
$lang['lgn_welcome_msg'] = 'Üdv. Ird be a szükséges információkat:';
$lang['lng_user_email'] = 'E-mail';
$lang['lng_user_name'] = 'Felhasználónév';
$lang['lng_user_pwd'] = 'Jelszó';
$lang['lng_server'] = 'Kiszolgáló';
$lang['lng_theme'] = 'Stílus';
$lang['lng_language'] = 'Nyelv';
$lang['lng_login_btn'] = 'Belépés &gt;&gt;';
$lang['lng_cookie_not_enabled'] = 'A sütiket engedélyeznie kell';
$lang['lng_cookie_not_valid'] = 'Sütik biztonsági ellenőrzése sikertelen';

// [Newmessage]

$lang['newmsg_title'] = 'Compose mail';

$lang['to_hea'] = 'Cimzett:';
$lang['cc_hea'] = 'Másolatot kap:';
$lang['bcc_hea'] = 'Rejtett másolatot kap:';
$lang['subject_hea'] = 'Tárgy:';
$lang['address_tip'] = 'Címlista';

$lang['attach_hea'] = 'Csatolt fájl:';
$lang['attch_add_new'] = 'Csatolt fájl hozzáadása';
$lang['attch_name_hea'] = 'Név';
$lang['attch_size'] = 'Méret';
$lang['attch_type_hea'] = 'Típus';
$lang['attch_dele_hea'] = 'Törlés';
$lang['attch_no_hea'] = 'Nincs csatolt állomány!';

$lang['add_signature'] = 'Aláírás hozzáadása';
$lang['send_text'] = 'Küldés';

$lang['result_error'] = 'Hiba, az üzenet nem lett elküldve';
$lang['result_success'] = 'Az üzenet sikeresen el lett küldve!';
$lang['nav_continue'] = 'Folytatás';
$lang['nav_back'] = 'Vissza';

$lang['up_title'] = 'Csatolt fájl hozzáadása';
$lang['up_information_text'] = 'Kiválaszt';
$lang['up_button_text'] = 'Csatol';

$lang['require_receipt'] = 'Return receipt';

$lang['priority_text'] = 'Prioritás';
$lang['priority_low'] = 'Nem sürgős';
$lang['priority_normal'] = 'Átlagos';
$lang['priority_high'] = 'Sürgős';

// [Preferences]
$lang['prf_title'] = 'Beállítások';
$lang['prf_general_title'] = 'Személyes adatok';
$lang['prf_name'] = 'Név';
$lang['prf_reply_to'] = 'Válasz cím';
$lang['prf_time_zone'] = 'Időzóna';
$lang['prf_trash_title'] = 'Kuka';
$lang['prf_save_to_trash'] = 'A <b>Törölt</b> üzenetek kerüljenek a következő mappába: ';
$lang['prf_save_only_read'] = 'Az <b>olvasott</b> üzenetek mentése a következő mappába: ';
$lang['prf_empty_on_exit'] = '<b>Kuka</b> ürítése kilépésnél';
$lang['prf_empty_spam_on_exit'] = 'Spam mappa <b>ürítése</b> kilépéskor';
$lang['prf_unmark_read_on_exit'] = '<b>Olvasott</b> üzenetek <b>olvasatlanra</b> állítása kilépéskor';
$lang['prf_sent_title'] = 'Elküldött üzenetek';
$lang['prf_save_sent'] = 'Az <b>elküldött</b> üzenetek mentése a következő mappába:';
$lang['prf_messages_title'] = 'Üzenetek';
$lang['prf_page_limit'] = 'Megjelenített üzenetek száma';
$lang['prf_signature_title'] = 'Aláírás';
$lang['prf_signature'] = 'Személyes aláírás';
$lang['prf_auto_add_sign'] = 'Automatikus aláírás-hozzáadás';
$lang['prf_save_button'] = 'Mentés';
$lang['prf_display_images'] = 'Csatolt képek automatikus megjelenítése';
$lang['prf_default_editor_mode'] = 'Szerkesztő típusa';
$lang['prf_default_editor_mode_text'] = '"Sima szöveg"';
$lang['prf_default_editor_mode_html'] = '"HTML szerkesztő"';
$lang['prf_time_to_refesh'] = 'Beérkezett üzenetek automatikus frissítése (perc)';
$lang['prf_spam_level'] = 'SPAM érzékenység (0 = letiltva, 1 = nagyon magas, 9 = nagyon alacsony)';
$lang['prf_auto_require_receipt'] = 'Require read receipt by default'; // FIXME: need translation
$lang['prf_keep_on_server'] = 'Tartsa az e-maileket a szerveren - nincs helyi mappák';

$lang['prf_msg_saved'] = 'Beállítások mentve';

// filters
$lang['filter_title'] = 'Filters';

$lang['filter_new'] = 'Hozzon létre egy szűrőt ';
$lang['filter_desc'] = 'Válassza ki a keresési feltételeket és az akció a bejövő üzenetek';
$lang['filter_list'] = 'Aktuális szűrők';

$lang['filter_field_from'] = 'Küldő';
$lang['filter_field_to'] = 'Címzett';
$lang['filter_field_subject'] = 'Tárgy';
$lang['filter_field_header'] = 'Fejléc';
$lang['filter_field_body'] = 'Body';

$lang['filter_type_move'] = 'Move';
$lang['filter_type_delete'] = 'Törlés';
$lang['filter_type_mark'] = 'Megjelölés olvasottként';

$lang['filter_add'] = 'Új szűrő';
$lang['filter_delete'] = 'Törlés';
$lang['filter_delete_selected'] = 'Törlés kiválasztott szűrő ';

$lang['filter_field'] = 'Szűrés mezőre ';
$lang['filter_match'] = 'Keresés';
$lang['filter_type'] = 'Action';
$lang['filter_folder'] = 'Destination folder';

$lang['filter_msg_nofilters'] = 'Nincsenek szűrők. ';
$lang['filter_msg_added'] = 'Szűrő hozzáadva';
$lang['filter_msg_deleted'] = 'Filter törölve';

// [Catch]
$lang['ctc_title'] = 'új címek';
$lang['ctc_information'] = 'Csak azok a címek jelenítődnek meg, amelyek még nincsenek a címlistában.';
$lang['ctc_name'] = 'Név';
$lang['ctc_email'] = 'E-mail';
$lang['ctc_no_address'] = 'Nincs cím	';
$lang['ctc_close'] = 'Bezár';
$lang['ctc_save'] = 'Mentés';

// [Readmsg]
$lang['next_mnu'] = 'Következő';
$lang['previous_mnu'] = 'Előző';
$lang['back_mnu'] = 'Vissza';
$lang['reply_mnu'] = 'Válasz';
$lang['reply_all_mnu'] = 'Válasz mindenkinek';
$lang['forward_mnu'] = 'Továbbküldés';
$lang['headers_mnu'] = 'Fejléc';
$lang['move_mnu'] = 'Áthelyez';
$lang['move_to_trash_mnu'] = 'Kukába helyezés';
$lang['delete_mnu'] = 'Törlés';
$lang['print_mnu'] = 'Nyomtatás';
$lang['download_mnu'] = 'Download';

$lang['from_hea'] = 'Küldő:';
$lang['to_hea'] = 'Cimzett:';
$lang['cc_hea'] = 'Másolatot kap:';
$lang['date_hea'] = 'Dátum:';
$lang['subject_hea'] = 'Tárgy:';
$lang['attach_hea'] = 'Csatolt fájl:';

$lang['attch_name_hea'] = 'Név';
$lang['attch_force_hea'] = 'Letöltés';
$lang['attch_type_hea'] = 'Típus';
$lang['attch_size_hea'] = 'Méret';
$lang['catch_address'] = 'Küldő hozzáadása a Címlistához';
$lang['block_address'] = 'Cím blokkolása';

// [Search]
$lang['sch_title'] = 'Search';
$lang['sch_information_text'] = 'Írd be a keresett szót vagy kifejezést.<br> Csak az olvasott üzenetekben keres.';
$lang['sch_button_text'] = 'Keres &gt;&gt;';
$lang['sch_subject_hea'] = 'Levél tárgyában';
$lang['sch_from_hea'] = 'Küldő címében';
$lang['sch_date_hea'] = 'Dátum';
$lang['sch_body_hea'] = 'Levél szövegében';
$lang['sch_folder_hea'] = 'Mappa';
$lang['sch_no_results'] = 'Nincs találat';

// [QuickAddress]
$lang['qad_title'] = 'Válassz cimzettet';
$lang['qad_select_address'] = 'Válassz címet';
$lang['qad_to'] = 'Címzett';
$lang['qad_cc'] = 'Másolatot kap';
$lang['qad_bcc'] = 'Rejtett másolatot kap';

// [AddressBook]
// edit/display
$lang['adr_title'] = 'Címek';
$lang['adr_name'] = 'Név';
$lang['adr_email'] = 'E-mail';
$lang['adr_street'] = 'Utca';
$lang['adr_city'] = 'Város';
$lang['adr_state'] = 'Megye';
$lang['adr_work'] = 'Foglalkozás';
$lang['adr_back'] = 'Vissza';
$lang['adr_save'] = 'Mentés';
$lang['adr_phone'] = 'Phone';
$lang['adr_cell'] = 'Cell';
$lang['adr_note'] = 'Notes';

// list
$lang['adr_name_hea'] = 'Név';
$lang['adr_email_hea'] = 'E-Mail';
$lang['adr_edit_hea'] = 'Szerkesztés';
$lang['adr_expo_hea'] = 'Export';
$lang['adr_dele_hea'] = 'Törlés';
$lang['adr_new_entry'] = 'új bejegyzés';

$lang['addr_saved'] = 'a cím sikeresen elmentve';
$lang['addr_added'] = 'a cím sikeresen hozzáadva';
$lang['addr_deleted'] = 'a cím törölve';


// [BlockSender]
$lang['blk_title'] = 'Küldő blokkolása';
$lang['blk_information'] = 'Csak azokat a leveleket mutassa, amik nincsenek még kiszűrve';
$lang['blk_email'] = 'E-mail';
$lang['blk_no_address'] = 'Nincs megadott cím';
$lang['blk_close'] = 'Bezár';
$lang['blk_save'] = 'Ment';

// [Event]
$lang['evt_title'] = 'Esemény';
$lang['evt_delete'] = 'Törlés';
$lang['evt_stop'] = 'Befejezés';
$lang['evt_start'] = 'Start time'; // FIXME: need translation
