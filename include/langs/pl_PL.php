<?php
/*
 * Polish (Polski) (canonical list and phrasing)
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
$lang['inbox_extended'] = 'Otrzymane';
$lang['sent_extended'] = 'Wysłane';
$lang['trash_extended'] = 'Kosz';
$lang['spam_extended'] = 'Folderu ze spamem';
$lang['drafts_extended'] = 'Projekty';

// Navigation texts
$lang['pages_text'] = 'Pages';
$lang['first_text'] = 'First';
$lang['previous_text'] = 'Poprzednia';
$lang['next_text'] = 'Następna';
$lang['last_text'] = 'Last';
$lang['total_text'] = 'Total';

// Mail Server Errors
$lang['err_login_msg'] = 'błąd logowania';
$lang['err_system_msg'] = 'błąd systemowy';
$lang['error_login'] = 'Proszę sprawdzić Nazwa użytkownika lub hasło i spróbuj ponownie';
$lang['error_connect'] = 'Nie mogę połączyć się z serwerem';
$lang['error_retrieving'] = 'Nie mogę odczytać wiadomości';
$lang['error_session_expired'] = 'Sesja wygasła, zaloguj się ponownie';
$lang['error_other'] = 'Błąd - proszę skontaktować się z administratorem';

// Invalid name of mailbox
$lang['error_invalid_name'] = 'Zła nazwa - używaj tylko takich znaków: A-Z, 0-9, .-';

// Validations when sending mails
$lang['error_no_recipients'] = 'Musisz podać odbiorcę poczty';
$lang['error_compose_invalid_mail1_s'] = 'Podany adres e-mail jest nieprawidłowy!';
$lang['error_compose_invalid_mail1_p'] = 'Podane adresy e-mail są nieprawidłowe!';
$lang['error_compose_invalid_mail2_s'] = 'Zanim wyslesz wiadomość, upewnij sie czy wszelkie dane sa prawidlowe. ';
$lang['error_compose_invalid_mail2_p'] = 'Zanim wyslesz wiadomości, upewnij sie czy wszelkie dane sa prawidlowe.';

// Confirmation of delete
$lang['confirm_delete'] = 'Czy jesteś pewien że chcesz skasować tą wiadomość?';

// If the message no have a subject or sender
$lang['no_subject_text'] = '[Bez tytułu]';
$lang['no_sender_text'] = '[Nadawca nieznany]';
$lang['no_recipient_text'] = '[Odbiorca nieznany]';

// If the quota limit was exceeded
$lang['quota_exceeded'] = 'Twój limit dyskowy został przekroczony.\nProszę skasuj stare wiadomości i spróbuj ponownie';
$lang['quota_usage_info'] = 'Limit dyskowy';
$lang['quota_usage_used'] = 'Zajęte';
$lang['quota_usage_of'] = 'z';
$lang['quota_usage_avail'] = 'dostępnych';

// Menu
$lang['messages_mnu'] = 'Wiadomości';
$lang['read_menu'] = 'Read E-Mail(s)';
$lang['compose_mnu'] = 'Komponuj';
$lang['refresh_mnu'] = 'Odśwież';
$lang['folders_mnu'] = 'Foldery';
$lang['search_mnu'] = 'Szukaj';
$lang['address_mnu'] = 'Adresy';
$lang['empty_trash_mnu'] = 'Opróżnij Kosz';
$lang['prefs_mnu'] = 'Preferencje';
$lang['logoff_mnu'] = 'Wyloguj';

// Reply
$lang['reply_prefix'] = 'Odp:';
$lang['forward_prefix'] = 'Fw:';
$lang['reply_delimiter'] = '--------- Wiadomość oryginalna --------';
$lang['reply_from_hea'] = 'Od:';
$lang['reply_to_hea'] = 'Do:';
$lang['reply_cc_hea'] = 'Cc:';
$lang['reply_date_hea'] = 'Data:';
$lang['reply_subject_hea'] = 'Temat:';
// done


// page-specific vars

// [Headers]
$lang['key_hea'] = 'Typ';
$lang['value_hea'] = 'Warość';

// [Folders]
$lang['fld_name_hea'] = 'Folder';
$lang['fld_messages_hea'] = 'Wiadomości';
$lang['fld_size_hea'] = 'Rozmiar';
$lang['fld_empty_hea'] = 'Opróżnij';
$lang['fld_delete_hea'] = 'Usuń';
$lang['fld_total'] = 'Wszystkie:';
$lang['fld_make_new'] = 'Utwórz nowy folder';
$lang['folders_to'] = 'Foldery dla';

// [MessageList]
$lang['messages_to'] = 'Wiadomości dla ';
$lang['no_messages'] = 'Brak wiadomości w folderze';
$lang['delete_selected_mnu'] = 'Usuń zaznaczone';
$lang['move_selected_mnu'] = 'Przenieś zaznaczone do';
$lang['mark_selected_mnu'] = 'Mark as read'; // FIXME: need translation
$lang['unmark_selected_mnu'] = 'Mark as unread'; // FIXME: need translation
$lang['move_selected_to_trash_mnu'] = 'Move to Trash'; // FIXME: need translation


$lang['delete_mnu'] = 'Usuń';
$lang['move_mnu'] = 'Przenieś do';
$lang['subject_hea'] = 'Temat:';
$lang['from_hea'] = 'Od:';
$lang['to_hea'] = 'Do:';
$lang['date_hea'] = 'Data:';
$lang['size_hea'] = 'Rozmiar';
$lang['have_spam'] = 'You have Spam (check Spam folder)'; // FIXME: need translation

$lang['msg_you_have'] = 'Masz';
$lang['msg_message'] = 'wiadomość';
$lang['msg_messages'] = 'wiadomości';

$lang['msg_more_unread'] = 'nieprzeczytane';
$lang['msg_one_unread'] = 'nieprzeczytaną';
$lang['msg_none_unread'] = 'wszystkie przeczytane';
$lang['msg_in_the_folder'] = 'w folderze';


// [Login]
$lang['lgn_title'] = 'Logowanie';
$lang['lgn_welcome_msg'] = 'Informacje Logowania';
$lang['lng_user_email'] = 'E-mail';
$lang['lng_user_name'] = 'Login';
$lang['lng_user_pwd'] = 'Hasło';
$lang['lng_server'] = 'Server';
$lang['lng_theme'] = 'Wygląd';
$lang['lng_language'] = 'Język';
$lang['lng_login_btn'] = 'Zaloguj &gt;&gt;';
$lang['lng_cookie_not_enabled'] = 'Cookies must be enabled'; // FIXME: need translation
$lang['lng_cookie_not_valid'] = 'Cookie Security Check Failed'; // FIXME: need translation

// [Newmessage]

$lang['newmsg_title'] = 'Compose mail';

$lang['to_hea'] = 'Do:';
$lang['cc_hea'] = 'Cc:';
$lang['bcc_hea'] = 'Bcc:';
$lang['subject_hea'] = 'Temat:';
$lang['address_tip'] = 'Wybierz';

$lang['attach_hea'] = 'Załączniki:';
$lang['attch_add_new'] = 'Dodaj nowy załącznik';
$lang['attch_name_hea'] = 'Nazwa';
$lang['attch_size'] = 'Rozmiar';
$lang['attch_type_hea'] = 'Typ';
$lang['attch_dele_hea'] = 'Usuń';
$lang['attch_no_hea'] = 'Nie ma załączników';

$lang['add_signature'] = 'Dodaj sygnaturę';
$lang['send_text'] = 'Wyślij';

$lang['result_error'] = 'Wysłanie wiadomości było niemożliwe!';
$lang['result_success'] = 'Wiadomość została wysłana';
$lang['nav_continue'] = 'Dalej';
$lang['nav_back'] = 'Powrót';

$lang['up_title'] = 'Dodawanie załączników';
$lang['up_information_text'] = 'Wybierz plik';
$lang['up_button_text'] = 'Dodaj';

$lang['require_receipt'] = 'Return receipt';

$lang['priority_text'] = 'Priorytet';
$lang['priority_low'] = 'Niski';
$lang['priority_normal'] = 'Średni';
$lang['priority_high'] = 'Wysoki';

// [Preferences]
$lang['prf_title'] = 'Preferencje';
$lang['prf_general_title'] = 'Informacje podstawowe';
$lang['prf_name'] = 'Nazwa';
$lang['prf_reply_to'] = 'Adres zwrotny';
$lang['prf_time_zone'] = 'Strefa czasowa';
$lang['prf_trash_title'] = 'Kosz';
$lang['prf_save_to_trash'] = 'Przenieś <b>usunięte</b> wiadomości do foldera';
$lang['prf_save_only_read'] = 'Zapisuj tylko <b>przeczytane</b> wiadomości w folderze';
$lang['prf_empty_on_exit'] = '<b>Opróżnij</b> kosz przy wyjściu';
$lang['prf_empty_spam_on_exit'] = '<b>Empty</b> Spam folder when you logout';
$lang['prf_unmark_read_on_exit'] = 'Reset READ messages as UNREAD when you logout';
$lang['prf_sent_title'] = 'Wysłane wiadomości';
$lang['prf_save_sent'] = 'Zapisz <b>wysłane</b> wiadomości w folderze ';
$lang['prf_messages_title'] = 'Wiadomości';
$lang['prf_page_limit'] = 'Liczba wiadomości na stronie';
$lang['prf_signature_title'] = 'Sygnatura';
$lang['prf_signature'] = 'Sygnatura';
$lang['prf_auto_add_sign'] = 'Dodawaj sygnaturę do wszystkich wysyłanych wiadomości ';
$lang['prf_save_button'] = 'Zapisz';
$lang['prf_display_images'] = 'Pokazuj załączone obrazki';
$lang['prf_default_editor_mode'] = 'Domyślny tryb edycji';
$lang['prf_default_editor_mode_text'] = '"Tryb tekstowy"';
$lang['prf_default_editor_mode_html'] = '"Edytor HTML (Tylko dla przeglądarek IE5 lub nowszych)"';
$lang['prf_time_to_refesh'] = 'Częstotliwość odświerzania wiadomości (w minutach)';
$lang['prf_spam_level'] = 'SPAM sensitivity (0 = Disabled, 1 = Very High, 9 = Very Low)'; // FIXME: need translation
$lang['prf_auto_require_receipt'] = 'Require read receipt by default'; // FIXME: need translation
$lang['prf_keep_on_server'] = 'E-mail na serwerze przechowywać - żadnych folderów lokalnych';

$lang['prf_msg_saved'] = 'Preferences saved'; // FIXME: need translation

// filters
$lang['filter_title'] = 'Filtry';

$lang['filter_new'] = 'Utwórz filtr';
$lang['filter_desc'] = 'Wybierz kryteria wyszukiwania i działania dla przychodzących wiadomości';
$lang['filter_list'] = 'Aktualne filtry';

$lang['filter_field_from'] = 'Z';
$lang['filter_field_to'] = 'W';
$lang['filter_field_subject'] = 'Temat';
$lang['filter_field_header'] = 'Nagłówek';
$lang['filter_field_body'] = 'ciała';

$lang['filter_type_move'] = 'Ruch';
$lang['filter_type_delete'] = 'Usuń';
$lang['filter_type_mark'] = 'Mark przeczytać';

$lang['filter_add'] = 'Dodaj filtr';
$lang['filter_delete'] = 'Usuń';
$lang['filter_delete_selected'] = 'Usuń wybrane filtry';

$lang['filter_field'] = 'Filtr na pole';
$lang['filter_match'] = 'Szukaj';
$lang['filter_type'] = 'Akcja';
$lang['filter_folder'] = 'Folder docelowy';

$lang['filter_msg_nofilters'] = 'Brak dostępnych filtrów.';
$lang['filter_msg_added'] = 'Filtr dodanej';
$lang['filter_msg_deleted'] = 'Filtr usunięte';

// [Catch]
$lang['ctc_title'] = 'Dodaj adres';
$lang['ctc_information'] = 'Wyświetlane są wyłącznie kontakty, które znajdują się w kiążce adresowej';
$lang['ctc_name'] = 'Nazwa';
$lang['ctc_email'] = 'E-mail';
$lang['ctc_no_address'] = 'Brak kontaktów w książce adresowej';
$lang['ctc_close'] = 'Zamknij';
$lang['ctc_save'] = 'Zapisz';

// [Readmsg]
$lang['next_mnu'] = 'Następna';
$lang['previous_mnu'] = 'Poprzednia';
$lang['back_mnu'] = 'Powrót';
$lang['reply_mnu'] = 'Odpowiedz';
$lang['reply_all_mnu'] = 'Odpowiedz wszystkim';
$lang['forward_mnu'] = 'Prześlij dalej';
$lang['headers_mnu'] = 'Nagłówki';
$lang['move_mnu'] = 'Przenieś do';
$lang['move_to_trash_mnu'] = 'Move to Trash';
$lang['delete_mnu'] = 'Usuń';
$lang['print_mnu'] = 'Drukuj';
$lang['download_mnu'] = 'Download';

$lang['from_hea'] = 'Od:';
$lang['to_hea'] = 'Do:';
$lang['cc_hea'] = 'Cc:';
$lang['date_hea'] = 'Data:';
$lang['subject_hea'] = 'Temat:';
$lang['attach_hea'] = 'Załączniki:';

$lang['attch_name_hea'] = 'Nazwa';
$lang['attch_force_hea'] = 'Pobierz';
$lang['attch_type_hea'] = 'Typ';
$lang['attch_size_hea'] = 'Rozmiar';
$lang['catch_address'] = 'Dodaj do książki adresowej';
$lang['block_address'] = 'Block address';

// [Search]
$lang['sch_title'] = 'Search';
$lang['sch_information_text'] = 'Podaj frazę lub słowo, którego szukasz.<br> Przeszukiwane będą wyłącznie przeczytane wiadomości. ';
$lang['sch_button_text'] = 'Szukaj &gt;&gt;';
$lang['sch_subject_hea'] = 'Temat';
$lang['sch_from_hea'] = 'Od';
$lang['sch_date_hea'] = 'Data';
$lang['sch_body_hea'] = 'Treść';
$lang['sch_folder_hea'] = 'Folder';
$lang['sch_no_results'] = 'Nie znaleziono żadnych wiadomości';

// [QuickAddress]
$lang['qad_title'] = 'Książka adresowa';
$lang['qad_select_address'] = 'Wybierz adres';
$lang['qad_to'] = 'Do';
$lang['qad_cc'] = 'Cc';
$lang['qad_bcc'] = 'Bcc';

// [AddressBook]
// edit/display
$lang['adr_title'] = 'Książka adresowa';
$lang['adr_name'] = 'Nazwa';
$lang['adr_email'] = 'E-mail';
$lang['adr_street'] = 'Ulica';
$lang['adr_city'] = 'Miasto';
$lang['adr_state'] = 'Województwo';
$lang['adr_work'] = 'Praca';
$lang['adr_back'] = 'Powrót';
$lang['adr_save'] = 'Zapisz';
$lang['adr_phone'] = 'Telefon';
$lang['adr_cell'] = 'Cell';
$lang['adr_note'] = 'Notatki';

// list
$lang['adr_name_hea'] = 'Nazwa';
$lang['adr_email_hea'] = 'E-mail';
$lang['adr_edit_hea'] = 'Edytuj';
$lang['adr_expo_hea'] = 'Eksportuj';
$lang['adr_dele_hea'] = 'Usuń';
$lang['adr_new_entry'] = 'Nowy kontakt';

$lang['addr_saved'] = 'Adres został zapisany';
$lang['addr_added'] = 'Adres został dodany';
$lang['addr_deleted'] = 'Adres został usunięty';


// [BlockSender]
$lang['blk_title'] = 'Block sender'; // FIXME: need translation
$lang['blk_information'] = 'Only shows e-mails that are not in the filter yet';
$lang['blk_email'] = 'E-mail';
$lang['blk_no_address'] = 'No address available'; // FIXME: need translation
$lang['blk_close'] = 'Zamknij';
$lang['blk_save'] = 'Zapisz';

// [Event]
$lang['evt_title'] = 'Wydarzenie z kalendarza';
$lang['evt_save'] = 'Zapisz';
$lang['evt_delete'] = 'Usuń';
$lang['evt_stop'] = 'Stop time'; // FIXME: need translation
$lang['evt_start'] = 'Start time'; // FIXME: need translation
