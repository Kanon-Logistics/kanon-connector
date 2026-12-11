<?php
/**
 * Checks Updates::verified_download() and bin/sign.php with a throwaway key and a stand-in GitHub.
 * No WordPress needed: php bin/test-updates.php (exits non-zero on any failure). Runs in release.yml.
 *
 * @package KanonConnector
 */

// phpcs:disable

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$pair   = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey( $pair );
$other  = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );

define( 'ABSPATH', __DIR__ . '/' );
define( 'KANON_CONNECTOR_VERSION', '1.3.0' );
define( 'KANON_CONNECTOR_BASENAME', 'kanon-connector/kanon-connector.php' );
define( 'KANON_CONNECTOR_UPDATE_REPO', 'https://github.com/Kanon-Logistics/kanon-connector' );
define( 'KANON_CONNECTOR_UPDATE_PUBLIC_KEY', base64_encode( sodium_crypto_sign_publickey( $pair ) ) );

class WP_Error {
	public $code;
	public function __construct( $code = '', $message = '' ) {
		$this->code = $code;
	}
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function __( $text ) {
	return $text;
}
function trailingslashit( $value ) {
	return rtrim( $value, '/\\' ) . '/';
}

// The stand-in GitHub: URL => body. Anything missing is a 404.
$GLOBALS['kanon_test_web'] = array();
function wp_safe_remote_get( $url ) {
	$web = $GLOBALS['kanon_test_web'];
	return isset( $web[ $url ] ) ? array( 'code' => 200, 'body' => $web[ $url ] ) : array( 'code' => 404, 'body' => '' );
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
function download_url( $url ) {
	$web = $GLOBALS['kanon_test_web'];
	if ( ! isset( $web[ $url ] ) ) {
		return new WP_Error( 'http_404' );
	}
	$file = tempnam( sys_get_temp_dir(), 'kanon-test-' );
	file_put_contents( $file, $web[ $url ] );
	return $file;
}
function wp_delete_file( $file ) {
	@unlink( $file );
}

require __DIR__ . '/../includes/class-updates.php';

use KanonConnector\Updates;

$failures = 0;
function check( $label, $ok ) {
	global $failures;
	echo ( $ok ? 'ok    ' : 'FAIL  ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		$failures++;
	}
}

$base  = 'https://github.com/Kanon-Logistics/kanon-connector/releases/download/';
$ours  = array( 'plugin' => KANON_CONNECTOR_BASENAME );
$zip   = 'PK genuine 1.3.1 zip ' . random_bytes( 64 );
$older = 'PK genuine 1.2.9 zip ' . random_bytes( 64 );

function v2sig( $version, $bytes, $key ) {
	return base64_encode( sodium_crypto_sign_detached( Updates::signed_message( $version, hash( 'sha256', $bytes ) ), $key ) ) . "\n";
}
function publish( $tag, $bytes, $sig, $legacy = null ) {
	$url                                       = $GLOBALS['base'] . $tag . '/kanon-connector.zip';
	$GLOBALS['kanon_test_web'][ $url ]         = $bytes;
	if ( null !== $sig ) {
		$GLOBALS['kanon_test_web'][ $url . '.v2.sig' ] = $sig;
	}
	if ( null !== $legacy ) {
		$GLOBALS['kanon_test_web'][ $url . '.sig' ] = $legacy;
	}
	return $url;
}
function result( $url, $extra = null ) {
	$out = Updates::verified_download( false, $url, null, null === $extra ? $GLOBALS['ours'] : $extra );
	if ( is_string( $out ) ) {
		@unlink( $out );
		return 'installed';
	}
	return is_wp_error( $out ) ? $out->code : var_export( $out, true );
}

// Genuine release.
$url = publish( 'v1.3.1', $zip, v2sig( '1.3.1', $zip, $secret ) );
check( 'genuine 1.3.1 installs', 'installed' === result( $url ) );

// Pre-release tags work too.
$url = publish( 'v1.3.1-beta.2', $zip, v2sig( '1.3.1-beta.2', $zip, $secret ) );
check( 'genuine 1.3.1-beta.2 installs', 'installed' === result( $url ) );

// One byte changed.
$bad = $zip . 'x';
$url = publish( 'v1.3.2', $bad, v2sig( '1.3.2', $zip, $secret ) );
check( 'changed zip refused', 'kanon_connector_bad_signature' === result( $url ) );

// An older genuine zip, with its genuine signature, posted as a newer version.
$url = publish( 'v9.9.9', $older, v2sig( '1.2.9', $older, $secret ) );
check( 'old zip posted as 9.9.9 refused', 'kanon_connector_bad_signature' === result( $url ) );

// Only the 1.2.1-style signature (over the zip alone), even a genuine one.
$url = publish( 'v1.3.3', $zip, null, base64_encode( sodium_crypto_sign_detached( $zip, $secret ) ) );
check( 'release with only the old .sig refused', 'kanon_connector_missing_signature' === result( $url ) );

// The old-style signature dropped into the .v2.sig file.
$url = publish( 'v1.3.4', $zip, base64_encode( sodium_crypto_sign_detached( $zip, $secret ) ) );
check( 'old-style signature in .v2.sig refused', 'kanon_connector_bad_signature' === result( $url ) );

// Signed with someone else's key.
$url = publish( 'v1.3.5', $zip, v2sig( '1.3.5', $zip, $other ) );
check( 'other key refused', 'kanon_connector_bad_signature' === result( $url ) );

// Garbage signature file.
$url = publish( 'v1.3.6', $zip, "not a signature\n" );
check( 'garbage signature refused', 'kanon_connector_missing_signature' === result( $url ) );

// Same or older version than installed, even when genuinely signed.
$url = publish( 'v1.3.0', $zip, v2sig( '1.3.0', $zip, $secret ) );
check( 'same version refused', 'kanon_connector_not_newer' === result( $url ) );
$url = publish( 'v1.2.9', $older, v2sig( '1.2.9', $older, $secret ) );
check( 'older version refused', 'kanon_connector_not_newer' === result( $url ) );

// Wrong places.
$other_repo = 'https://github.com/someone-else/kanon-connector/releases/download/v1.3.1/kanon-connector.zip';
$GLOBALS['kanon_test_web'][ $other_repo ]             = $zip;
$GLOBALS['kanon_test_web'][ $other_repo . '.v2.sig' ] = v2sig( '1.3.1', $zip, $secret );
check( 'other repository refused', 'kanon_connector_untrusted_package' === result( $other_repo ) );
check( 'extra path segment refused', 'kanon_connector_untrusted_package' === result( $base . 'v1.3.1/x/kanon-connector.zip' ) );
check( 'tag without v refused', 'kanon_connector_untrusted_package' === result( $base . '1.3.1/kanon-connector.zip' ) );
check( 'other asset name refused', 'kanon_connector_untrusted_package' === result( $base . 'v1.3.1/kanon-connector-2.zip' ) );
check( 'query string refused', 'kanon_connector_untrusted_package' === result( $base . 'v1.3.1/kanon-connector.zip?x=1' ) );

// Other plugins and earlier short-circuits pass straight through.
check( 'other plugin untouched', false === Updates::verified_download( false, 'https://example.com/x.zip', null, array( 'plugin' => 'other/other.php' ) ) );
check( 'earlier filter result kept', 'kept' === Updates::verified_download( 'kept', $base . 'v1.3.1/kanon-connector.zip', null, $ours ) );

// bin/sign.php makes both signatures, and the store accepts its .v2.sig.
$file = tempnam( sys_get_temp_dir(), 'kanon-zip-' );
file_put_contents( $file, $zip );
$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/sign.php' ) . ' ' . escapeshellarg( $file ) . ' 1.3.7';
putenv( 'KANON_SIGNING_KEY=' . base64_encode( $secret ) );
$lines = array_values( array_filter( explode( "\n", (string) shell_exec( $cmd ) ) ) );
putenv( 'KANON_SIGNING_KEY' );
unlink( $file );
$public = sodium_crypto_sign_publickey( $pair );
check( 'sign.php prints two signatures', 2 === count( $lines ) );
check( 'sign.php line 1 verifies over the zip (1.2.1 stores)', isset( $lines[0] ) && sodium_crypto_sign_verify_detached( base64_decode( $lines[0] ), $zip, $public ) );
$url = publish( 'v1.3.7', $zip, ( $lines[1] ?? '' ) . "\n" );
check( 'sign.php line 2 installs on this version', 'installed' === result( $url ) );
$bad_version = (string) shell_exec( $cmd . 'x 2>&1' );
check( 'sign.php refuses a malformed version', false === strpos( $bad_version, '=' ) );

// bin/verify.php, which publish-release.ps1 runs before publishing.
$file = tempnam( sys_get_temp_dir(), 'kanon-zip-' );
file_put_contents( $file, $zip );
$verify = function ( $version, $zip_sig, $v2_sig ) use ( $file, $public ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/verify.php' ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $version ) . ' '
		. escapeshellarg( base64_encode( $public ) ) . ' ' . escapeshellarg( $zip_sig ) . ' ' . escapeshellarg( $v2_sig );
	exec( $cmd, $out, $code );
	return $code;
};
check( 'verify.php accepts sign.php output', 0 === $verify( '1.3.7', $lines[0] ?? '', $lines[1] ?? '' ) );
check( 'verify.php refuses the wrong version', 1 === $verify( '1.3.8', $lines[0] ?? '', $lines[1] ?? '' ) );
check( 'verify.php refuses swapped signatures', 1 === $verify( '1.3.7', $lines[1] ?? '', $lines[0] ?? '' ) );
check( 'verify.php refuses another key', 1 === $verify( '1.3.7', trim( v2sig( '1.3.7', $zip, $other ) ), $lines[1] ?? '' ) );
unlink( $file );

echo PHP_EOL . ( $failures ? "$failures FAILED" : 'All passed' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
