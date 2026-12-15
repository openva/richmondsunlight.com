<?php

/*
 * phpMyAdmin's configuration. deploy/phpmyadmin/install.sh copies it to htdocs/admin/phpmyadmin/,
 * and deploy/config_variables.sh fills in the values in braces. It holds no database credentials:
 * phpMyAdmin asks for them when you log in.
 */

declare(strict_types=1);

// Encrypts the login cookie. 32 bytes, as 64 hexadecimal digits (the GitHub secret
// PMA_BLOWFISH_SECRET), the same everywhere, so a login works on each server and survives
// deployments.
$cfg['blowfish_secret'] = sodium_hex2bin('{PMA_BLOWFISH_SECRET}');

$i = 1;
$cfg['Servers'][$i]['host'] = '{PDO_SERVER}';
$cfg['Servers'][$i]['auth_type'] = 'cookie';
$cfg['Servers'][$i]['AllowNoPassword'] = false;

/* Cookies last for a week */
$cfg['LoginCookieValidity'] = 604800;

// Made writable by Apache by deploy/postdeploy.sh
$cfg['TempDir'] = __DIR__ . '/tmp';

// Each deployment installs the latest release, so there's no need to check for one
$cfg['VersionCheck'] = false;
