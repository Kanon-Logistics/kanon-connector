<?php
/**
 * Signs a release zip: php bin/sign.php kanon-connector.zip > kanon-connector.zip.sig
 * Reads the base64 secret key from the KANON_SIGNING_KEY environment variable.
 *
 * @package KanonConnector
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 1 );
}
$secret = base64_decode( (string) getenv( 'KANON_SIGNING_KEY' ), true );
if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
	fwrite( STDERR, "KANON_SIGNING_KEY is missing or not a valid Ed25519 secret key.\n" );
	exit( 1 );
}
echo base64_encode( sodium_crypto_sign_detached( (string) file_get_contents( $argv[1] ), $secret ) ) . PHP_EOL;
