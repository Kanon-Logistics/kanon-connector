<?php
/**
 * Checks a release's two signatures against a public key, the way stores do. Sees no secret key.
 * bin/publish-release.ps1 runs it before publishing:
 *
 *   php bin/verify.php kanon-connector.zip 1.3.0 PUBLIC_KEY ZIP_SIG V2_SIG
 *
 * ZIP_SIG is checked over the zip alone (stores on 1.2.1 and older), V2_SIG over
 * "kanon-connector\n{version}\n{SHA-256 of the zip}" (newer stores). Exits 0 only if both check out.
 *
 * @package KanonConnector
 */

if ( PHP_SAPI !== 'cli' || 6 !== count( $argv ) ) {
	fwrite( STDERR, "Usage: php bin/verify.php kanon-connector.zip 1.3.0 PUBLIC_KEY ZIP_SIG V2_SIG\n" );
	exit( 2 );
}
list( , $file, $version, $public, $zip_sig, $v2_sig ) = $argv;
$key     = base64_decode( $public, true );
$zip_raw = base64_decode( $zip_sig, true );
$v2_raw  = base64_decode( $v2_sig, true );
$zip     = file_get_contents( $file );
if ( false === $key || 32 !== strlen( $key ) || false === $zip_raw || 64 !== strlen( $zip_raw ) || false === $v2_raw || 64 !== strlen( $v2_raw ) || false === $zip ) {
	exit( 1 );
}
$message = "kanon-connector\n" . $version . "\n" . hash( 'sha256', $zip );
exit( sodium_crypto_sign_verify_detached( $zip_raw, $zip, $key ) && sodium_crypto_sign_verify_detached( $v2_raw, $message, $key ) ? 0 : 1 );
