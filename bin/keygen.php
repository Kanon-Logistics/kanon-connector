<?php
/**
 * Generates the Ed25519 key pair for signing Kanon Connector releases. Run once, on your own computer:
 *
 *   docker run --rm --network none -v "${PWD}/bin:/b:ro" php:8.3-cli php /b/keygen.php
 *
 * - Put the PUBLIC key in kanon-connector.php (KANON_CONNECTOR_UPDATE_PUBLIC_KEY) and commit it.
 * - Put the SECRET key in your password manager and nowhere else. bin/publish-release.ps1 asks for
 *   it when you sign a release. Never put it in GitHub (an Actions secret included), commit it,
 *   paste it into chat, or store it on a client site.
 *
 * Anyone with the secret key can push code to every client store, so treat it like a bank password.
 *
 * @package KanonConnector
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
$pair = sodium_crypto_sign_keypair();
echo 'PUBLIC  (kanon-connector.php): ' . base64_encode( sodium_crypto_sign_publickey( $pair ) ) . PHP_EOL;
echo 'SECRET  (password manager):    ' . base64_encode( sodium_crypto_sign_secretkey( $pair ) ) . PHP_EOL;
