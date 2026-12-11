<?php
/**
 * Checks a release's signatures against public keys, the way stores do. Sees no secret key.
 * bin/publish-release.ps1 runs it before publishing:
 *
 *   php bin/verify.php kanon-connector.zip 1.3.0 PUBLIC_KEY V2_SIG [LEGACY_PUBLIC_KEY ZIP_SIG]
 *
 * V2_SIG is checked over "kanon-connector\n{version}\n{SHA-256 of the zip}" against the public key
 * built into the release (newer stores). ZIP_SIG, if given, is checked over the zip alone against
 * the key stores on 1.2.1 and older trust. Exits 0 only if every signature given checks out.
 *
 * @package KanonConnector
 */

if ( PHP_SAPI !== 'cli' || ( 5 !== count( $argv ) && 7 !== count( $argv ) ) ) {
	fwrite( STDERR, "Usage: php bin/verify.php kanon-connector.zip 1.3.0 PUBLIC_KEY V2_SIG [LEGACY_PUBLIC_KEY ZIP_SIG]\n" );
	exit( 2 );
}

/**
 * Whether a base64 signature checks out over a message with a base64 public key.
 *
 * @param string $signature Base64 signature.
 * @param string $message   Signed bytes.
 * @param string $public    Base64 public key.
 */
function kanon_verify( $signature, $message, $public ) {
	$sig = base64_decode( $signature, true );
	$key = base64_decode( $public, true );
	return false !== $sig && 64 === strlen( $sig ) && false !== $key && 32 === strlen( $key ) && sodium_crypto_sign_verify_detached( $sig, $message, $key );
}

$zip = file_get_contents( $argv[1] );
if ( false === $zip || '' === $zip ) {
	exit( 1 );
}
$ok = kanon_verify( $argv[4], "kanon-connector\n" . $argv[2] . "\n" . hash( 'sha256', $zip ), $argv[3] );
if ( 7 === count( $argv ) ) {
	$ok = $ok && kanon_verify( $argv[6], $zip, $argv[5] );
}
exit( $ok ? 0 : 1 );
