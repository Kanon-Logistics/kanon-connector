<?php
/**
 * Signs a release zip for one version. bin/publish-release.ps1 runs it on Sean's computer:
 *
 *   php bin/sign.php kanon-connector.zip 1.3.0
 *
 * Reads the base64 secret key from the KANON_SIGNING_KEY environment variable and prints two lines:
 *   1. kanon-connector.zip.sig     over the zip's bytes alone, which versions up to 1.2.1 check.
 *   2. kanon-connector.zip.v2.sig  over "kanon-connector\n{version}\n{SHA-256 of the zip}", which
 *      later versions check (KanonConnector\Updates::signed_message()).
 *
 * @package KanonConnector
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || empty( $argv[2] ) ) {
	fwrite( STDERR, "Usage: php bin/sign.php kanon-connector.zip 1.3.0\n" );
	exit( 1 );
}
if ( ! preg_match( '/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.]+)?$/', $argv[2] ) ) {
	fwrite( STDERR, "The version must look like 1.3.0 or 1.3.0-beta.1, without the v.\n" );
	exit( 1 );
}
$secret = base64_decode( (string) getenv( 'KANON_SIGNING_KEY' ), true );
if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
	fwrite( STDERR, "KANON_SIGNING_KEY is missing or not a valid Ed25519 secret key.\n" );
	exit( 1 );
}
$zip = file_get_contents( $argv[1] );
if ( false === $zip || '' === $zip ) {
	fwrite( STDERR, "Cannot read {$argv[1]}.\n" );
	exit( 1 );
}
$message = "kanon-connector\n" . $argv[2] . "\n" . hash( 'sha256', $zip );
echo base64_encode( sodium_crypto_sign_detached( $zip, $secret ) ) . PHP_EOL;
echo base64_encode( sodium_crypto_sign_detached( $message, $secret ) ) . PHP_EOL;
sodium_memzero( $secret );
