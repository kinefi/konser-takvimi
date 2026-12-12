<?php
/**
 * Update notifications from GitHub releases.
 *
 * Once a day the plugin asks GitHub for the latest release of KT_UPDATE_REPO. When it is newer than the installed
 * version, WordPress shows the usual "update available" notice on the Plugins screen. Nothing is installed
 * automatically: the administrator clicks "Update now". The plugin header carries "Update URI", which makes WordPress
 * route the check to the "update_plugins_github.com" filter below instead of wordpress.org.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'KT_UPDATE_REPO' ) ) {
	define( 'KT_UPDATE_REPO', 'kinefi/konser-takvimi' );
}
if ( ! defined( 'KT_UPDATE_CACHE' ) ) {
	define( 'KT_UPDATE_CACHE', 'kt_update_release' );
}

/**
 * Returns the latest release as array( version, package, url, notes ), or null when there is none or GitHub cannot be
 * reached. The answer is cached for a day (a failure for an hour), so GitHub is asked at most once per cache period.
 */
function kt_get_latest_release( $force = false ) {
	if ( ! $force ) {
		$cached = get_transient( KT_UPDATE_CACHE );
		if ( is_array( $cached ) ) {
			return isset( $cached['version'] ) ? $cached : null;
		}
	}

	$response = wp_remote_get(
		'https://api.github.com/repos/' . KT_UPDATE_REPO . '/releases/latest',
		array(
			'timeout'    => 8,
			'user-agent' => 'konser-takvimi/' . KT_PLUGIN_VER . '; ' . home_url(),
			'headers'    => array( 'Accept' => 'application/vnd.github+json' ),
		)
	);

	$release = null;
	if ( ! is_wp_error( $response ) && 200 === intval( wp_remote_retrieve_response_code( $response ) ) ) {
		$release = kt_parse_release( json_decode( wp_remote_retrieve_body( $response ), true ) );
	}

	set_transient( KT_UPDATE_CACHE, null === $release ? array( 'none' => 1 ) : $release, null === $release ? HOUR_IN_SECONDS : DAY_IN_SECONDS );
	return $release;
}

/**
 * The newer release that is already known from the cache, or null. Never contacts GitHub, so it is safe to call on
 * every admin screen.
 */
function kt_get_cached_update() {
	$cached = get_transient( KT_UPDATE_CACHE );
	if ( is_array( $cached ) && isset( $cached['version'] ) && version_compare( $cached['version'], KT_PLUGIN_VER, '>' ) ) {
		return $cached;
	}
	return null;
}

/**
 * "Check now": asks GitHub right away and refreshes the update list WordPress shows on the Plugins screen.
 * Returns array( 'status' => 'available' | 'current' | 'error', 'version' => latest known version or '' ).
 */
function kt_check_for_update_now() {
	delete_transient( KT_UPDATE_CACHE );
	$release = kt_get_latest_release( true );
	delete_site_transient( 'update_plugins' );

	if ( null === $release ) {
		return array( 'status' => 'error', 'version' => '' );
	}
	return array(
		'status'  => version_compare( $release['version'], KT_PLUGIN_VER, '>' ) ? 'available' : 'current',
		'version' => $release['version'],
	);
}

/**
 * Validates GitHub's release JSON. The download must be the "konser-takvimi-X.Y.Z.zip" asset of this repository,
 * served over https from github.com; anything else is ignored.
 */
function kt_parse_release( $data ) {
	if ( ! is_array( $data ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) || empty( $data['tag_name'] ) ) {
		return null;
	}
	$version = ltrim( (string) $data['tag_name'], 'vV' );
	if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
		return null;
	}

	$package = '';
	foreach ( isset( $data['assets'] ) && is_array( $data['assets'] ) ? $data['assets'] : array() as $asset ) {
		$url = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
		if ( isset( $asset['name'] ) && 'konser-takvimi-' . $version . '.zip' === $asset['name'] && 0 === strpos( $url, 'https://github.com/' . KT_UPDATE_REPO . '/releases/download/' ) ) {
			$package = $url;
			break;
		}
	}
	if ( '' === $package ) {
		return null;
	}

	return array(
		'version' => $version,
		'package' => $package,
		'url'     => 'https://github.com/' . KT_UPDATE_REPO . '/releases/tag/' . rawurlencode( (string) $data['tag_name'] ),
		'notes'   => isset( $data['body'] ) ? substr( (string) $data['body'], 0, 5000 ) : '',
	);
}

/**
 * WordPress asks this filter about every plugin whose "Update URI" host is github.com (WordPress 5.8+).
 * Returning an array offers the update; returning the unchanged value offers none.
 */
add_filter( 'update_plugins_github.com', 'kt_filter_plugin_update', 10, 3 );
function kt_filter_plugin_update( $update, $plugin_data, $plugin_file ) {
	if ( plugin_basename( KT_PLUGIN_FILE ) !== $plugin_file ) {
		return $update;
	}
	$release = kt_get_latest_release();
	if ( null === $release || ! version_compare( $release['version'], KT_PLUGIN_VER, '>' ) ) {
		return $update;
	}
	return array(
		'id'           => 'https://github.com/' . KT_UPDATE_REPO,
		'slug'         => 'konser-takvimi',
		'version'      => $release['version'],
		'url'          => $release['url'],
		'package'      => $release['package'],
		'tested'       => '',
		'requires_php' => '8.4',
	);
}

/**
 * Fills the "View details" pop-up on the Plugins screen with the release notes.
 */
add_filter( 'plugins_api', 'kt_filter_plugin_information', 10, 3 );
function kt_filter_plugin_information( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || ! isset( $args->slug ) || 'konser-takvimi' !== $args->slug ) {
		return $result;
	}
	$release = kt_get_latest_release();
	if ( null === $release ) {
		return $result;
	}
	return (object) array(
		'name'          => 'Konser Takvimi',
		'slug'          => 'konser-takvimi',
		'version'       => $release['version'],
		'author'        => '<a href="https://github.com/kinefi">kinefi</a>',
		'homepage'      => 'https://github.com/' . KT_UPDATE_REPO,
		'requires_php'  => '8.4',
		'download_link' => $release['package'],
		'sections'      => array(
			'changelog' => '<pre style="white-space: pre-wrap;">' . esc_html( $release['notes'] ) . '</pre>',
		),
	);
}

/**
 * "Check again" on the Updates screen (and a version change) must not wait for the daily cache.
 */
add_action( 'load-update-core.php', 'kt_maybe_clear_update_cache' );
function kt_maybe_clear_update_cache() {
	if ( isset( $_GET['force-check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only clears a cache; no data is changed.
		delete_transient( KT_UPDATE_CACHE );
	}
}
