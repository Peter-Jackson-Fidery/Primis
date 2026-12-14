<?php
/**
 * PRIMIS e-mail settings (Help Desk, Staff Permissions and Tasks Management notifications).
 *
 * To switch e-mail on: copy this file to config/mail.php on the server and fill it in.
 *   cp config/mail.example.php config/mail.php
 * Without config/mail.php nothing is sent: every e-mail is still recorded (status "Skipped") and is sent automatically
 * by the scheduled task (tasks/auto-close-resolved.php) once mail is configured, if it is less than 3 days old.
 *
 * Keep config/mail.php private: it contains the mailbox password. It is not part of the code package.
 */
return [
    // 'smtp' = send through a mail server (recommended, e.g. the government mail server)
    // 'mail' = the server's own PHP mail() / sendmail
    // 'log'  = do not send; write each e-mail to storage/logs/mail.log (for testing)
    'driver'     => 'smtp',
    'host'       => 'mail.example.go.tz',      // the SMTP server
    'port'       => 587,                       // 587 with 'tls', 465 with 'ssl', 25 with ''
    'encryption' => 'tls',                     // 'tls', 'ssl' or ''
    'username'   => 'primis@example.go.tz',    // the mailbox PRIMIS sends from
    'password'   => '',                        // that mailbox's password
    'from_email' => 'primis@example.go.tz',
    'from_name'  => 'PRIMIS',
    // where replies go: e.g. send from noreply@pwani.go.tz but let replies reach ictsupport@pwani.go.tz
    // ('' = no Reply-To; the e-mail then says "Please do not reply")
    'reply_to'      => '',                     // e.g. 'ictsupport@pwani.go.tz'
    'reply_to_name' => '',                     // e.g. 'ICT Support'
    // the public address of PRIMIS: used for the "Open ..." button in every e-mail (needed for e-mails sent by the scheduled task)
    'base_url'   => 'https://tasksmis.pwani.go.tz',
    'timeout'    => 8,                         // seconds to wait for the mail server
];
