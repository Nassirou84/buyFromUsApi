<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

// Throwaway JWT key pair for the test env (see .env.test): the real keys and passphrase live in .env.local, which
// the test env does not load. Generated once, under the git-ignored var/.
$jwtDir = dirname(__DIR__).'/var/jwt-test';
if (!is_file($jwtDir.'/private.pem') || !is_file($jwtDir.'/public.pem')) {
    if (!is_dir($jwtDir) && !mkdir($jwtDir, 0700, true) && !is_dir($jwtDir)) {
        throw new RuntimeException('Cannot create '.$jwtDir);
    }
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    if (false === $key || !openssl_pkey_export($key, $privatePem, 'test-only')) {
        throw new RuntimeException('Cannot generate the test JWT key pair: '.openssl_error_string());
    }
    file_put_contents($jwtDir.'/private.pem', $privatePem);
    file_put_contents($jwtDir.'/public.pem', openssl_pkey_get_details($key)['key']);
}
