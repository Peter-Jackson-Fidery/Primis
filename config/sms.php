<?php
/**
 * PRIMIS SMS settings: Help Desk and Tasks Management. The SMS follows the e-mail (whoever is e-mailed also gets an SMS).
 *
 * To switch SMS on: copy this file to config/sms.php on the server and fill it in.
 *   cp config/sms.example.php config/sms.php
 * Without config/sms.php (or with 'driver' => '') SMS is OFF: everything keeps working and every SMS is recorded as
 * "Skipped" (hd_ticket_sms, tasksmis_sms); SMS less than a day old are sent by the scheduled task once SMS is switched on.
 *
 * Keep config/sms.php private: it contains the gateway keys. It is not part of the code package, so uploading a new
 * version of PRIMIS never overwrites it.
 *
 * driver : 'mgov' (eGA mGov) | 'beem' | 'nextsms' | 'africastalking' | 'http' (any other gateway) | 'log' (writes to storage/logs/sms.log, nothing is sent) | '' (off)
 * sender : the approved Sender ID shown on the phone (e.g. 'PRIMIS'). The gateway must approve it first.
 * country_code : numbers saved as 0712345678 or 712345678 are converted to 255712345678.
 */
return [
    'driver'       => '',
    'sender'       => 'TasksMIS',
    'country_code' => '255',
    'timeout'      => 8,

    // eGA mGov - Government Mobile Platform (Push SMS API v2). Set 'driver' => 'mgov' above.
    // All four values come from the mGov Portal (https://mgov.gov.go.tz), menu PUSH SMS:
    'mgov' => [
        'api_key'    => '',   // PUSH SMS > API Keys: the API Key (secret: never e-mail it or paste it in a chat)
        'system_id'  => '',   // PUSH SMS > API Keys: the System ID generated with the key, e.g. XX-XXXXXXXX
        'sender_id'  => 'RCPWANI',   // PUSH SMS > Sender IDs: the Sender ID (max 11 characters, whitelisted by the networks)
        'service_id' => '2321',   // PUSH SMS > Mobile Services: the "Code" of the PRIMIS mobile service
        'url'        => 'https://mgov.gov.go.tz/gateway/sms/v2/send-sms',
        'hash_hex'   => false,   // leave false; set true only if mGov keeps answering 48260 (hash does not match) with a correct key
    ],

    // Beem Africa: https://beem.africa  (API key + secret key from the Beem dashboard)
    'beem'  => ['api_key' => '', 'secret_key' => '', 'url' => 'https://apisms.beem.africa/v1/send'],

    // NextSMS: https://nextsms.co.tz  (your NextSMS username and password)
    'nextsms' => ['username' => '', 'password' => '', 'url' => 'https://messaging-service.co.tz/api/sms/v1/text/single'],

    // Africa's Talking: https://africastalking.com  (username + API key)
    'africastalking' => ['username' => '', 'api_key' => '', 'url' => 'https://api.africastalking.com/version1/messaging'],

    // Any other provider that accepts an HTTP request. {to} {message} {sender} are replaced in url, body and headers.
    'http' => [
        'url'     => '',                                   // e.g. https://sms.example.com/send
        'method'  => 'POST',
        'format'  => 'json',                               // 'json' | 'form'
        'body'    => ['to' => '{to}', 'from' => '{sender}', 'text' => '{message}'],
        'headers' => [],                                   // e.g. ['Authorization: Bearer YOUR_TOKEN']
        'basic_auth' => '',                                // 'username:password' if the gateway uses Basic authentication
        'plus'    => false,                                // true = send numbers as +255...
    ],
];
