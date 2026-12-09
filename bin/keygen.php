<?php
/**
 * Generates the Ed25519 key pair for signing Kanon Connector releases. Run once, on your own computer:
 *
 *   php bin/keygen.php
 *
 * - Put the PUBLIC key in kanon-connector.php (KANON_CONNECTOR_UPDATE_PUBLIC_KEY) and commit it.
 * - Put the SECRET key in the GitHub repository secrets as KANON_SIGNING_KEY. Never commit it,
 *   paste it into chat, or store it on a client site. Keep an offline backup (a password manager).
 *
 * Anyone with the secret key can push code to every client store, so treat it like a bank password.
 *
 * @package KanonConnector
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
$pair = sodium_crypto_sign_keypair();
echo 'PUBLIC  (kanon-connector.php):      ' . base64_encode( sodium_crypto_sign_publickey( $pair ) ) . PHP_EOL;
echo 'SECRET  (GitHub KANON_SIGNING_KEY): ' . base64_encode( sodium_crypto_sign_secretkey( $pair ) ) . PHP_EOL;
