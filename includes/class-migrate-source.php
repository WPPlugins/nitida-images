<?php
/**
 * Migration source: one other image plugin whose WebP/AVIF files Nitida Images can keep.
 *
 * A source only describes where its plugin keeps things and reads the filesystem and options to find out. It never
 * writes, moves or deletes anything of that plugin: not its files, not its backups, not its options, not its
 * rewrite rules. Subclasses are named Nitida_Images_Migrate_Source_<Slug> (file class-migrate-source-<slug>.php).
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Base class: detection, delivery rules, backups and path helpers shared by every source.
 */
abstract class Nitida_Images_Migrate_Source {

	/** Most directory entries looked at per backup location (a big uploads folder must not stall the scan). */
	const WALK_MAX = 20000;

	/** Largest .htaccess file we read when looking for another plugin's block. */
	const HTACCESS_MAX = 1048576;

	/** Short key (a-z, digits, dashes). It is kept in the record of an adopted file as the "adopted" label. */
	abstract public function slug();

	/** Plugin name shown to people. */
	abstract public function label();

	/**
	 * Plugin basenames (folder/file.php) of the plugin, free and Pro variants included.
	 *
	 * @return string[]
	 */
	abstract public function plugin_files();

	/**
	 * Where this plugin may keep the WebP/AVIF of a source file, most likely first. Pure path maths: nothing is
	 * checked on disk. Empty for a format the plugin does not make.
	 *
	 * @param string $source_path Absolute path of the JPEG/PNG (the file a sidecar belongs to).
	 * @param string $format      webp or avif.
	 * @return string[] Absolute paths.
	 */
	abstract public function candidates( $source_path, $format );

	/**
	 * Plain sentences that describe the layout, the backups of originals the plugin keeps and the delivery rules it
	 * leaves behind. Describe only: Nitida Images never changes any of it.
	 *
	 * @return string[]
	 */
	abstract public function notes();

	/** Formats this plugin can make. */
	public function formats() {
		return array( 'webp', 'avif' );
	}

	/**
	 * Option names that exist once the plugin has been used (only their existence is checked).
	 *
	 * @return string[]
	 */
	public function options() {
		return array();
	}

	/**
	 * Absolute folders only this plugin creates (their existence counts as "was used here").
	 *
	 * @return string[]
	 */
	public function folders() {
		return array();
	}

	/**
	 * Names of the "# BEGIN <name>" blocks the plugin writes into .htaccess files.
	 *
	 * @return string[]
	 */
	public function markers() {
		return array();
	}

	/**
	 * Where backups of originals live: list of array( 'dir' => absolute folder, 'pattern' => file name regex or '' ).
	 * With a pattern only matching files are counted (backups kept next to the originals).
	 *
	 * @return array<int,array{dir:string,pattern?:string}>
	 */
	public function backup_locations() {
		return array();
	}

	/**
	 * Short text when the plugin delivers through page output (picture tags, JavaScript, PHP) according to its
	 * options, or ''. Only asked while the plugin is active.
	 *
	 * @return string
	 */
	public function picture_delivery() {
		return '';
	}

	/* ------------------------------------------------------------- detection */

	/** Is the plugin active (site or network)? */
	public function is_active() {
		$active = (array) get_option( 'active_plugins', array() );
		$net    = array();
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) ) {
			$net = (array) get_site_option( 'active_sitewide_plugins', array() );
		}
		foreach ( $this->plugin_files() as $file ) {
			if ( in_array( $file, $active, true ) || isset( $net[ $file ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Is the plugin's file on disk (active or not)? */
	public function is_installed() {
		$dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : self::content_dir() . 'plugins';
		foreach ( $this->plugin_files() as $file ) {
			if ( is_file( trailingslashit( wp_normalize_path( $dir ) ) . $file ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Was this plugin used on the site: it is active or installed, or it left options, folders or rules behind.
	 * Cheap: no scan of the media library.
	 */
	public function detected() {
		if ( $this->is_active() || $this->is_installed() ) {
			return true;
		}
		foreach ( $this->options() as $name ) {
			if ( '__nt_none__' !== get_option( $name, '__nt_none__' ) ) {
				return true;
			}
		}
		foreach ( $this->folders() as $dir ) {
			if ( is_dir( $dir ) ) {
				return true;
			}
		}
		return (bool) $this->delivery_rules();
	}

	/* --------------------------------------------------------------- sidecars */

	/**
	 * The file this plugin made for a source file: the first candidate that exists, or '' when there is none.
	 *
	 * @param string $source_path Absolute path of the JPEG/PNG.
	 * @param string $format      webp or avif.
	 * @return string Absolute path of an existing file, or ''.
	 */
	public function sidecar_for( $source_path, $format ) {
		foreach ( $this->candidates( (string) $source_path, (string) $format ) as $path ) {
			if ( is_string( $path ) && '' !== $path && is_file( $path ) ) {
				return $path;
			}
		}
		return '';
	}

	/* --------------------------------------------------------------- delivery */

	/**
	 * Rewrite blocks of this plugin that are still in a .htaccess file (read only).
	 *
	 * @return array<int,array{file:string,marker:string}> file is shown relative to the site root.
	 */
	public function delivery_rules() {
		$out = array();
		foreach ( $this->markers() as $marker ) {
			foreach ( $this->htaccess_files() as $file ) {
				$text = self::read_small( $file );
				if ( '' !== $text && self::block_has_rules( $text, $marker ) ) {
					$out[] = array( 'file' => self::display_path( $file ), 'marker' => $marker );
				}
			}
		}
		return $out;
	}

	/**
	 * Human lines for "their delivery is still on": rewrite rules found, and page output while the plugin is active.
	 *
	 * @return string[]
	 */
	public function delivery_lines() {
		$lines = array();
		foreach ( $this->delivery_rules() as $rule ) {
			/* translators: 1: rule block name, 2: file path, for example "Imagify: rewrite rules for webp", "wp-content/uploads/.htaccess" */
			$lines[] = sprintf( __( 'rewrite rules "%1$s" in %2$s', 'nitida-images' ), $rule['marker'], $rule['file'] );
		}
		if ( $this->is_active() ) {
			$text = $this->picture_delivery();
			if ( '' !== $text ) {
				$lines[] = $text;
			}
		}
		return $lines;
	}

	/* ---------------------------------------------------------------- backups */

	/**
	 * Backups of originals this plugin keeps (read only, bounded by entries and time).
	 *
	 * @param float $deadline microtime( true ) value after which the walk stops.
	 * @return array<int,array{path:string,files:int,bytes:int,partial:bool}>
	 */
	public function backups( $deadline ) {
		$out = array();
		foreach ( $this->backup_locations() as $loc ) {
			$dir = isset( $loc['dir'] ) ? (string) $loc['dir'] : '';
			if ( '' === $dir || ! is_dir( $dir ) ) {
				continue;
			}
			$r = self::walk( $dir, isset( $loc['pattern'] ) ? (string) $loc['pattern'] : '', (float) $deadline );
			if ( $r['files'] > 0 ) {
				$out[] = array(
					'path'    => self::display_path( $dir ),
					'files'   => $r['files'],
					'bytes'   => $r['bytes'],
					'partial' => $r['partial'],
				);
			}
		}
		return $out;
	}

	/**
	 * Counts files below a folder without following symlinks.
	 *
	 * @return array{files:int,bytes:int,partial:bool}
	 */
	protected static function walk( $dir, $pattern, $deadline ) {
		$files   = 0;
		$bytes   = 0;
		$seen    = 0;
		$partial = false;
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
			foreach ( $it as $file ) {
				if ( ++$seen > self::WALK_MAX || microtime( true ) > $deadline ) {
					$partial = true;
					break;
				}
				if ( ! $file->isFile() || $file->isLink() ) {
					continue;
				}
				if ( '' !== $pattern && ! preg_match( $pattern, $file->getFilename() ) ) {
					continue;
				}
				++$files;
				$bytes += (int) $file->getSize();
			}
		} catch ( Exception $e ) {
			$partial = true;
		}
		return array( 'files' => $files, 'bytes' => $bytes, 'partial' => $partial );
	}

	/* ---------------------------------------------------------------- helpers */

	/** An option of the other plugin, from the site or, on a network, from the network options. */
	protected function option_value( $name, $default = '' ) {
		$value = get_option( $name, '__nt_none__' );
		if ( '__nt_none__' === $value && function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) ) {
			$value = get_site_option( $name, '__nt_none__' );
		}
		return '__nt_none__' === $value ? $default : $value;
	}

	/** Uploads folder, resolved, with a trailing slash ('' when unknown). */
	protected static function uploads_dir() {
		return Nitida_Images_Variants::base_dir();
	}

	/** wp-content, with a trailing slash. */
	protected static function content_dir() {
		$dir = defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : dirname( untrailingslashit( self::uploads_dir() ) );
		$real = '' !== $dir ? realpath( $dir ) : false;
		return trailingslashit( wp_normalize_path( $real ? $real : $dir ) );
	}

	/** The folder that holds uploads (usually wp-content), with a trailing slash. */
	protected static function uploads_parent() {
		if ( '' === self::uploads_dir() ) {
			return ''; // Never a relative path when the uploads folder is unknown.
		}
		return trailingslashit( wp_normalize_path( dirname( untrailingslashit( self::uploads_dir() ) ) ) );
	}

	/**
	 * Path of $path below $base, without a leading slash; '' when it is not inside. Symlinks are resolved when the
	 * plain prefix does not match.
	 */
	protected static function relative( $path, $base ) {
		$path = wp_normalize_path( (string) $path );
		$base = trailingslashit( wp_normalize_path( (string) $base ) );
		if ( '' === $path || '/' === $base ) {
			return '';
		}
		if ( 0 === strpos( $path, $base ) ) {
			return substr( $path, strlen( $base ) );
		}
		$real_path = realpath( $path );
		$real_base = realpath( $base );
		if ( false !== $real_path && false !== $real_base ) {
			$real_path = wp_normalize_path( $real_path );
			$real_base = trailingslashit( wp_normalize_path( $real_base ) );
			if ( 0 === strpos( $real_path, $real_base ) ) {
				return substr( $real_path, strlen( $real_base ) );
			}
		}
		return '';
	}

	/** $path without its .jpg/.jpeg/.png ending ('' when it has none). */
	protected static function without_extension( $path ) {
		return preg_match( '/\.(jpe?g|png)$/i', (string) $path ) ? (string) preg_replace( '/\.(jpe?g|png)$/i', '', (string) $path ) : '';
	}

	/** A path as shown to people: relative to the folder that holds wp-content when it lies inside. */
	public static function display_path( $path ) {
		$root = trailingslashit( wp_normalize_path( dirname( untrailingslashit( self::content_dir() ) ) ) );
		$path = wp_normalize_path( (string) $path );
		return 0 === strpos( $path, $root ) ? substr( $path, strlen( $root ) ) : $path;
	}

	/**
	 * .htaccess files that may hold the plugin's block: site root, wp-content, uploads and the plugin's own folders.
	 *
	 * @return string[]
	 */
	protected function htaccess_files() {
		$dirs = array( ABSPATH, dirname( untrailingslashit( self::content_dir() ) ), self::content_dir(), self::uploads_dir() );
		// WordPress in a subfolder of the site root: the root .htaccess is one level up from ABSPATH. get_home_path()
		// reads the script path, which is only right in wp-admin (front end, cron and WP-CLI give other folders).
		if ( is_admin() ) {
			if ( ! function_exists( 'get_home_path' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( function_exists( 'get_home_path' ) ) {
				$dirs[] = get_home_path();
			}
		}
		if ( class_exists( 'Nitida_Images_Delivery' ) ) {
			$dirs[] = Nitida_Images_Delivery::root_dir(); // The same folder from the URLs: get_home_path() guesses wrong under WP-CLI.
		}
		foreach ( $this->folders() as $dir ) {
			$dirs[] = $dir;
		}
		$files = array();
		foreach ( $dirs as $dir ) {
			if ( '' !== (string) $dir ) {
				$files[ trailingslashit( wp_normalize_path( (string) $dir ) ) . '.htaccess' ] = true;
			}
		}
		return array_keys( $files );
	}

	/** Content of a small readable file, or ''. */
	protected static function read_small( $file ) {
		if ( ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > self::HTACCESS_MAX ) {
			return '';
		}
		$text = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- read-only look at a local .htaccess.
		return is_string( $text ) ? $text : '';
	}

	/**
	 * Does "# BEGIN <marker>" ... "# END <marker>" hold a real directive? WordPress leaves comment lines inside such
	 * blocks and an emptied block is only the two marker lines.
	 */
	protected static function block_has_rules( $text, $marker ) {
		$q = preg_quote( (string) $marker, '/' );
		if ( ! preg_match_all( '/^[ \t]*# BEGIN ' . $q . '[ \t]*\R(.*?)^[ \t]*# END ' . $q . '/ms', (string) $text, $blocks ) ) {
			return false;
		}
		foreach ( $blocks[1] as $block ) {
			foreach ( preg_split( '/\R/', $block ) as $line ) {
				$line = trim( $line );
				if ( '' !== $line && '#' !== $line[0] ) {
					return true;
				}
			}
		}
		return false;
	}
}
