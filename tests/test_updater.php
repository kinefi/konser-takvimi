<?php
// Tests for the 4.8.0 GitHub update check (no network: wp_remote_get is stubbed).
require __DIR__ . '/wp_stubs.php';
class WP_Error {}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_remote_get( $url, $args = array() ) { $GLOBALS['__calls'][] = array( $url, $args ); return $GLOBALS['__resp']; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
require dirname( __DIR__ ) . '/konser-takvimi.php';

$fail = 0; $n = 0;
function t( $name, $cond, $detail = '' ) { global $fail, $n; $n++; if ( ! $cond ) { $fail++; echo "FAIL: $name $detail\n"; } }
function release( $tag, $extra = array() ) {
	$v = ltrim( $tag, 'v' );
	return array_merge( array( 'tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'body' => "Notes <b>$v</b>",
		'assets' => array( array( 'name' => "konser-takvimi-$v.zip", 'browser_download_url' => "https://github.com/kinefi/konser-takvimi/releases/download/$tag/konser-takvimi-$v.zip" ) ) ), $extra );
}
function respond( $data, $code = 200 ) { $GLOBALS['__tr'] = array(); $GLOBALS['__calls'] = array(); $GLOBALS['__resp'] = array( 'code' => $code, 'body' => json_encode( $data ) ); }

$header = file_get_contents( dirname( __DIR__ ) . '/konser-takvimi.php' );
// The header may be column-aligned with spaces or tabs, so match like WordPress does.
t( 'header has Update URI', 1 === preg_match( '#^[ \t/*\#@]*Update URI:\s*https://github\.com/kinefi/konser-takvimi\s*$#m', $header ) );
t( 'header version equals constant', 1 === preg_match( '#^[ \t/*\#@]*Version:\s*' . preg_quote( KT_PLUGIN_VER, '#' ) . '\s*$#m', $header ) );


// newer release is offered
respond( release( 'v9.0.0' ) );
$file = plugin_basename( KT_PLUGIN_FILE );
$u = kt_filter_plugin_update( false, array(), $file );
t( 'newer release offered', is_array( $u ) && '9.0.0' === $u['version'] && 'konser-takvimi' === $u['slug'] );
t( 'package is the release zip', 'https://github.com/kinefi/konser-takvimi/releases/download/v9.0.0/konser-takvimi-9.0.0.zip' === $u['package'] );
t( 'request goes to the releases/latest API', 1 === count( $GLOBALS['__calls'] ) && 'https://api.github.com/repos/kinefi/konser-takvimi/releases/latest' === $GLOBALS['__calls'][0][0] );
t( 'cached for a day', DAY_IN_SECONDS === $GLOBALS['__tr'][ KT_UPDATE_CACHE ][1] );

// second check uses the cache: still one request
kt_filter_plugin_update( false, array(), $file );
t( 'second check does not call GitHub', 1 === count( $GLOBALS['__calls'] ) );

// other plugins are left alone
t( 'other plugin untouched', false === kt_filter_plugin_update( false, array(), 'other/other.php' ) );

// same or older version: nothing offered
foreach ( array( 'v' . KT_PLUGIN_VER, 'v1.0.0' ) as $tag ) {
	respond( release( $tag ) );
	t( "no update for $tag", false === kt_filter_plugin_update( false, array(), $file ) );
}

// rejected releases
respond( release( 'v9.0.0', array( 'prerelease' => true ) ) );
t( 'prerelease ignored', false === kt_filter_plugin_update( false, array(), $file ) );
respond( release( 'v9.0.0', array( 'draft' => true ) ) );
t( 'draft ignored', false === kt_filter_plugin_update( false, array(), $file ) );
respond( release( 'nightly' ) );
t( 'odd tag ignored', false === kt_filter_plugin_update( false, array(), $file ) );
respond( release( 'v9.0.0', array( 'assets' => array() ) ) );
t( 'release without zip ignored', false === kt_filter_plugin_update( false, array(), $file ) );
$r = release( 'v9.0.0' ); $r['assets'][0]['browser_download_url'] = 'https://evil.example/konser-takvimi-9.0.0.zip'; respond( $r );
t( 'foreign download host ignored', false === kt_filter_plugin_update( false, array(), $file ) );
$r = release( 'v9.0.0' ); $r['assets'][0]['name'] = 'other.zip'; respond( $r );
t( 'wrongly named asset ignored', false === kt_filter_plugin_update( false, array(), $file ) );

// failures are cached for an hour, not a day
respond( array(), 403 );
t( 'HTTP error: no update', false === kt_filter_plugin_update( false, array(), $file ) );
t( 'HTTP error cached for an hour', HOUR_IN_SECONDS === $GLOBALS['__tr'][ KT_UPDATE_CACHE ][1] );
kt_filter_plugin_update( false, array(), $file );
t( 'failure not retried within the hour', 1 === count( $GLOBALS['__calls'] ) );
respond( array() ); $GLOBALS['__resp'] = new WP_Error();
t( 'network error: no update', false === kt_filter_plugin_update( false, array(), $file ) );

// "Check again" clears the cache
respond( release( 'v9.0.0' ) ); kt_get_latest_release();
$_GET['force-check'] = '1'; kt_maybe_clear_update_cache();
t( 'force-check clears the cache', ! isset( $GLOBALS['__tr'][ KT_UPDATE_CACHE ] ) );

// "View details" pop-up
respond( release( 'v9.0.0' ) );
$info = kt_filter_plugin_information( false, 'plugin_information', (object) array( 'slug' => 'konser-takvimi' ) );
t( 'details pop-up filled', is_object( $info ) && '9.0.0' === $info->version && $info->download_link === $u['package'] );
t( 'release notes escaped', false === strpos( $info->sections['changelog'], '<b>' ) );
t( 'other slug untouched', false === kt_filter_plugin_information( false, 'plugin_information', (object) array( 'slug' => 'x' ) ) );
t( 'other action untouched', false === kt_filter_plugin_information( false, 'query_plugins', (object) array( 'slug' => 'konser-takvimi' ) ) );

// ---- "Check now" button ----
function check_admin_referer() { return true; }
function wp_kses( $s, $a ) { return $s; }
require dirname( __DIR__ ) . '/includes/admin-tools.php';

respond( release( 'v9.0.0' ) ); $GLOBALS['__site_tr_deleted'] = array();
$GLOBALS['__tr'] = array();
t( 'cache empty: no notice, no request', null === kt_get_cached_update() && 0 === count( $GLOBALS['__calls'] ) );
$_POST = array( 'kt_check_update_now' => '1' );
$msg = kt_handle_tools_actions();
t( 'check now reports the new version', false !== strpos( $msg, '9.0.0' ) && false !== strpos( $msg, 'notice-warning' ) );
t( 'check now asked GitHub once', 1 === count( $GLOBALS['__calls'] ) );
t( 'check now refreshes the Plugins screen list', array( 'update_plugins' ) === $GLOBALS['__site_tr_deleted'] );
t( 'cached update known afterwards, without a request', '9.0.0' === kt_get_cached_update()['version'] && 1 === count( $GLOBALS['__calls'] ) );

respond( release( 'v' . KT_PLUGIN_VER ) );
t( 'check now: up to date', false !== strpos( kt_handle_tools_actions(), 'notice-success' ) && null === kt_get_cached_update() );
respond( array(), 500 );
t( 'check now: error shown', false !== strpos( kt_handle_tools_actions(), 'notice-error' ) );
$_POST = array();

// ---- uninstall ----
$un = file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
t( 'uninstall removes the update cache unconditionally', 1 === preg_match( "#^delete_transient\\( 'kt_update_release' \\);#m", $un ) && 'kt_update_release' === KT_UPDATE_CACHE );

echo "\n$n assertions, $fail failed\n"; exit( $fail ? 1 : 0 );
