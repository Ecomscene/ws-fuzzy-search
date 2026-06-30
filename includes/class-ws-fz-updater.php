<?php
/**
 * Lightweight GitHub releases updater for WS Fuzzy Search.
 *
 * Reads `https://api.github.com/repos/{repo}/releases/latest`, compares the
 * stripped `tag_name` (vX.Y.Z) against the installed version, and injects an
 * update entry into the WP plugin update transient. The extracted folder name
 * is normalised so the plugin directory stays `ws-fuzzy-search/` after upgrade.
 *
 * Public repo, no token required. Release latest is cached for 12 hours.
 *
 * @package WS_Fuzzy_Search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WS_FZ_Updater' ) ) {
	return;
}

class WS_FZ_Updater {

	const CACHE_KEY = 'ws_fz_github_release';
	const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/** @var string */
	private $plugin_file;

	/** @var string */
	private $basename;

	/** @var string */
	private $slug;

	/** @var string e.g. owner/repo */
	private $repo;

	/** @var string */
	private $current_version;

	public function __construct( $plugin_file, $repo, $current_version ) {
		$this->plugin_file     = $plugin_file;
		$this->basename        = plugin_basename( $plugin_file );
		$this->slug            = dirname( $this->basename );
		$this->repo            = trim( (string) $repo, '/' );
		$this->current_version = (string) $current_version;

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugins_api' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'fix_source_dir' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache' ), 10, 0 );
	}

	/**
	 * Hooked: GET latest release, decide if an update is available, set the slot.
	 */
	public function inject_update( $transient ) {
		if ( empty( $transient ) || ! is_object( $transient ) ) {
			return $transient;
		}
		$release = $this->get_latest_release();
		if ( ! $release ) {
			return $transient;
		}
		$remote_version = $this->normalize_version( $release['tag_name'] ?? '' );
		if ( '' === $remote_version ) {
			return $transient;
		}
		if ( version_compare( $remote_version, $this->current_version, '<=' ) ) {
			if ( isset( $transient->response[ $this->basename ] ) ) {
				unset( $transient->response[ $this->basename ] );
			}
			$transient->no_update[ $this->basename ] = $this->no_update_obj( $this->current_version );
			return $transient;
		}

		$package = $this->pick_zip_asset( $release );
		if ( ! $package ) {
			return $transient;
		}

		$obj                = new stdClass();
		$obj->id            = 'github.com/' . $this->repo;
		$obj->slug          = $this->slug;
		$obj->plugin        = $this->basename;
		$obj->new_version   = $remote_version;
		$obj->url           = 'https://github.com/' . $this->repo;
		$obj->package       = $package;
		$obj->tested        = $this->current_wp_version();
		$obj->requires      = '5.8';
		$obj->requires_php  = '7.4';
		$obj->icons         = array();
		$obj->banners       = array();
		$obj->banners_rtl   = array();
		$obj->compatibility = new stdClass();

		$transient->response[ $this->basename ] = $obj;
		return $transient;
	}

	/**
	 * Hooked: serve the "View details" modal content.
	 */
	public function plugins_api( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}
		if ( empty( $args->slug ) || $args->slug !== $this->slug ) {
			return $result;
		}
		$release = $this->get_latest_release();
		if ( ! $release ) {
			return $result;
		}
		$remote_version = $this->normalize_version( $release['tag_name'] ?? '' );

		$info                = new stdClass();
		$info->name          = 'WS Fuzzy Search';
		$info->slug          = $this->slug;
		$info->version       = $remote_version;
		$info->author        = '<a href="https://webshopschool.nl">Webshopschool</a>';
		$info->homepage      = 'https://github.com/' . $this->repo;
		$info->requires      = '5.8';
		$info->tested        = $this->current_wp_version();
		$info->requires_php  = '7.4';
		$info->download_link = $this->pick_zip_asset( $release );
		$info->last_updated  = ! empty( $release['published_at'] ) ? gmdate( 'Y-m-d H:i:s', strtotime( $release['published_at'] ) ) : '';
		$info->sections      = array(
			'description' => '<p>' . esc_html__( 'Typo-tolerante WooCommerce productzoek tegen het eigen catalogus-vocabulaire.', 'ws-fuzzy-search' ) . '</p>',
			'changelog'   => $this->markdown_to_html( $release['body'] ?? '' ),
		);
		return $info;
	}

	/**
	 * Hooked: rename the extracted folder so it stays `ws-fuzzy-search/`.
	 * GitHub release/source zips extract to `{repo}-{tag}/` or `{repo}-{sha}/`.
	 */
	public function fix_source_dir( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->basename ) {
			return $source;
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			return $source;
		}
		$source  = trailingslashit( $source );
		$desired = trailingslashit( $remote_source ) . $this->slug . '/';
		if ( $source === $desired ) {
			return $source;
		}
		if ( $wp_filesystem->exists( $desired ) ) {
			$wp_filesystem->delete( $desired, true );
		}
		if ( $wp_filesystem->move( $source, $desired ) ) {
			return $desired;
		}
		return $source;
	}

	public function clear_cache() {
		delete_transient( self::CACHE_KEY );
	}

	/* ---------- Internals ---------- */

	private function get_latest_release() {
		$cached = get_transient( self::CACHE_KEY );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached ? $cached : null;
		}
		if ( '' === $this->repo || false === strpos( $this->repo, '/' ) ) {
			return null;
		}
		$url      = 'https://api.github.com/repos/' . $this->repo . '/releases/latest';
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WS-FZ-Updater/' . $this->current_version,
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_transient( self::CACHE_KEY, array(), MINUTE_IN_SECONDS * 15 );
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return null;
		}
		set_transient( self::CACHE_KEY, $body, self::CACHE_TTL );
		return $body;
	}

	private function pick_zip_asset( array $release ) {
		// Prefer an uploaded release asset named *.zip (built by the GH Action).
		if ( ! empty( $release['assets'] ) && is_array( $release['assets'] ) ) {
			foreach ( $release['assets'] as $asset ) {
				$name = isset( $asset['name'] ) ? (string) $asset['name'] : '';
				$url  = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
				if ( '' !== $url && preg_match( '/\.zip$/i', $name ) ) {
					return $url;
				}
			}
		}
		// Fallback: GitHub's auto-generated source zip.
		if ( ! empty( $release['zipball_url'] ) ) {
			return $release['zipball_url'];
		}
		return null;
	}

	private function normalize_version( $tag ) {
		$tag = (string) $tag;
		if ( '' === $tag ) {
			return '';
		}
		if ( 'v' === $tag[0] || 'V' === $tag[0] ) {
			$tag = substr( $tag, 1 );
		}
		return $tag;
	}

	private function current_wp_version() {
		global $wp_version;
		return $wp_version;
	}

	private function no_update_obj( $version ) {
		$obj                = new stdClass();
		$obj->id            = 'github.com/' . $this->repo;
		$obj->slug          = $this->slug;
		$obj->plugin        = $this->basename;
		$obj->new_version   = $version;
		$obj->url           = 'https://github.com/' . $this->repo;
		$obj->package       = '';
		$obj->icons         = array();
		$obj->banners       = array();
		$obj->banners_rtl   = array();
		$obj->requires      = '5.8';
		$obj->tested        = $this->current_wp_version();
		$obj->requires_php  = '7.4';
		$obj->compatibility = new stdClass();
		return $obj;
	}

	/**
	 * Tiny Markdown->HTML for release notes (headings, bullets, inline code, bold).
	 */
	private function markdown_to_html( $md ) {
		$md = (string) $md;
		if ( '' === $md ) {
			return '<p>&mdash;</p>';
		}
		$md    = str_replace( "\r\n", "\n", $md );
		$out   = '';
		$in_ul = false;
		foreach ( explode( "\n", $md ) as $line ) {
			$line = rtrim( $line );
			if ( preg_match( '/^### (.+)$/', $line, $m ) ) {
				if ( $in_ul ) { $out .= "</ul>\n"; $in_ul = false; }
				$out .= '<h4>' . esc_html( $m[1] ) . "</h4>\n";
				continue;
			}
			if ( preg_match( '/^## (.+)$/', $line, $m ) ) {
				if ( $in_ul ) { $out .= "</ul>\n"; $in_ul = false; }
				$out .= '<h3>' . esc_html( $m[1] ) . "</h3>\n";
				continue;
			}
			if ( preg_match( '/^[-*] (.+)$/', $line, $m ) ) {
				if ( ! $in_ul ) { $out .= "<ul>\n"; $in_ul = true; }
				$out .= '<li>' . $this->inline_md( $m[1] ) . "</li>\n";
				continue;
			}
			if ( '' === trim( $line ) ) {
				if ( $in_ul ) { $out .= "</ul>\n"; $in_ul = false; }
				continue;
			}
			if ( $in_ul ) { $out .= "</ul>\n"; $in_ul = false; }
			$out .= '<p>' . $this->inline_md( $line ) . "</p>\n";
		}
		if ( $in_ul ) {
			$out .= "</ul>\n";
		}
		return $out;
	}

	private function inline_md( $s ) {
		$s = esc_html( $s );
		$s = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s );
		$s = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $s );
		return $s;
	}
}
