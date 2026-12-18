<?php
// _bonumark_stream/config.php holds the keys below, which Admin cannot
// change. The installer writes it, with a random security_salt and the
// database details entered. It also writes there the defaults of the
// settings Admin manages; a site keeps those settings in its database, so
// change them in Admin.
return [
    'version' => '0.8.10',
    'mail_sendmail_path' => '/usr/sbin/sendmail',
    // A random value of at least 64 characters. It salts the stored hashes
    // of addresses, browsers, like keys and API tokens, and protects the
    // SMTP password and the ActivityPub signing key. The installer writes
    // one. In a config.php written by hand, replace the placeholder, for
    // example with the output of php -r 'echo bin2hex(random_bytes(32));'.
    // System Check warns while it is missing, short, or this placeholder.
    // Bonumark Stream never changes it: changing it later signs remembered
    // devices out, stops API tokens from working, and means the SMTP
    // password must be entered again and an ActivityPub key rotated.
    'security_salt' => 'replace-during-install',
    // Reverse proxies and load balancers in front of this site. Off (empty)
    // by default. Rate limits, such as those for sign-in, comments,
    // registration, password reset, search, the Remote API, and the
    // ActivityPub inbox, count each visitor by address. Behind a proxy, every request
    // arrives from the proxy, so the preferred fix is the web server's own
    // setting that restores the visitor's address (Nginx real_ip, Apache
    // mod_remoteip); see docs/INSTALL.md. When that is not available, list
    // each proxy's address or CIDR range here, for example:
    //     'trusted_proxies' => ['192.0.2.10', '10.0.0.0/8', '2001:db8::/32'],
    // For a request from a listed address only, the visitor's address is
    // read from X-Forwarded-For, right to left, skipping listed proxies.
    // List only proxies you run or trust: a listed address can send any
    // X-Forwarded-For value. X-Forwarded-Proto: https marks a request as
    // HTTPS only when it comes from a listed address, and is ignored from
    // any other.
    'trusted_proxies' => [],
    'database' => [
        'host' => 'localhost',
        'name' => '',
        'user' => '',
        'password' => '',
        'charset' => 'utf8mb4',
        'prefix' => 'bms_',
    ],
];
