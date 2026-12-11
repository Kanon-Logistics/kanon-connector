<?php
/**
 * Signs a release zip for one version. bin/publish-release.ps1 runs it on Sean's computer, in a
 * container with no network, and passes the key on standard input (never on the command line or in
 * the environment):
 *
 *   php bin/sign.php kanon-connector.zip 1.3.0 < key
 *
 * Standard input: line 1 is the base64 secret key matching the public key built into this release.
 * An optional line 2 is the key that stores on 1.2.1 and older trust, needed only when a release
 * changes the public key; without it line 1 signs both.
 *
 * Prints three lines:
 *   1. the zip's SHA-256, so the caller can check it signed the file it checked
 *   2. kanon-connector.zip.sig     over the zip's bytes alone (stores on 1.2.1 and older)
 *   3. kanon-connector.zip.v2.sig  over "kanon-connector\n{version}\n{SHA-256 of the zip}", which
 *      later versions check (KanonConnector\Updates::signed_message())
 *
 * @package KanonConnector
 */

if ( PHP_SAPI !== 'cli' || 3 !== count( $argv ) ) {
	fwrite( STDERR, "Usage: php bin/sign.php kanon-connector.zip 1.3.0 < key\n" );
	exit( 1 );
}
if ( ! preg_match( '/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.]+)?$/D', $argv[2] ) ) {
	fwrite( STDERR, "The version must look like 1.3.0 or 1.3.0-beta.1, without the v.\n" );
	exit( 1 );
}
$lines  = preg_split( '/\R/', trim( (string) stream_get_contents( STDIN ) ) );
$secret = base64_decode( trim( (string) ( $lines[0] ?? '' ) ), true );
$legacy = isset( $lines[1] ) && '' !== trim( $lines[1] ) ? base64_decode( trim( $lines[1] ), true ) : $secret;
foreach ( array( $secret, $legacy ) as $key ) {
	if ( false === $key || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $key ) ) {
		fwrite( STDERR, "That is not a valid Ed25519 secret key.\n" );
		exit( 1 );
	}
}
$zip = file_get_contents( $argv[1] );
if ( false === $zip || '' === $zip ) {
	fwrite( STDERR, "Cannot read {$argv[1]}.\n" );
	exit( 1 );
}
$sha256 = hash( 'sha256', $zip );
echo $sha256 . PHP_EOL;
echo base64_encode( sodium_crypto_sign_detached( $zip, $legacy ) ) . PHP_EOL;
echo base64_encode( sodium_crypto_sign_detached( "kanon-connector\n" . $argv[2] . "\n" . $sha256, $secret ) ) . PHP_EOL;
sodium_memzero( $secret );
sodium_memzero( $legacy );
