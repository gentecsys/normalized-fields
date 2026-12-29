<?php
/**
 * Time to register many custom post types on a request: NF's compiled registry against ACF's post type loader.
 *
 * @package NFields\Bench
 */

declare(strict_types=1);

namespace NFields\Bench;

/**
 * Creates a set of post type definitions on whichever plugin is active, then times what a request does to register them:
 * every run starts with an empty object cache and with the types unregistered, as a page request does.
 */
final class PostTypeBenchmark {

	/**
	 * Key prefix of the benchmark's types; every key stays under 20 characters.
	 */
	public const PREFIX = 'nfb_pt_';

	/**
	 * Constructor.
	 *
	 * @param int $count Post types to register.
	 * @param int $runs  Timed runs.
	 */
	public function __construct( private readonly int $count = 50, private readonly int $runs = 11 ) {}

	/**
	 * Keys of the benchmark's types.
	 *
	 * @return string[]
	 */
	public function keys(): array {
		$keys = array();
		for ( $i = 1; $i <= $this->count; $i++ ) {
			$keys[] = self::PREFIX . $i;
		}
		return $keys;
	}

	/**
	 * Create the types, time the registration, remove the types.
	 *
	 * @return array{side:string,types:int,runs:int,median_ms:float,min_ms:float,sql:int,registered:int}|array{error:string}
	 */
	public function run(): array {
		global $wpdb;
		$acf = defined( 'ACF_VERSION' );
		if ( ! $acf && ! class_exists( '\\NFields\\PostTypes\\PostTypeRegistry' ) ) {
			return array( 'error' => 'Neither ACF nor NF is active.' );
		}
		$saved = $acf ? array() : self::snapshot();
		try {
			$error = $acf ? $this->createAcf() : $this->createNf();
			if ( null !== $error ) {
				return array( 'error' => $error );
			}
			$times      = array();
			$sql        = 0;
			$registered = 0;
			for ( $i = 0; $i < $this->runs; $i++ ) {
				$this->unregister();
				wp_cache_flush();
				\NFields\Definitions\DefinitionReader::forget();
				if ( $acf && function_exists( 'acf_get_store' ) && acf_get_store( 'post-types' ) ) {
					acf_get_store( 'post-types' )->reset();
				}
				$before = (int) $wpdb->num_queries;
				$start  = hrtime( true );
				$error  = $acf ? $this->loadAcf() : null;
				if ( ! $acf ) {
					$this->loadNf();
				}
				$times[] = ( hrtime( true ) - $start ) / 1e6;
				if ( null !== $error ) {
					return array( 'error' => $error );
				}
				$sql        = (int) $wpdb->num_queries - $before;
				$registered = count( array_filter( $this->keys(), 'post_type_exists' ) );
				if ( $registered < $this->count ) {
					return array( 'error' => sprintf( 'Only %d of %d post types were registered.', $registered, $this->count ) );
				}
			}
		} finally {
			$this->unregister();
			if ( $acf ) {
				$this->removeAcf();
			} else {
				$this->removeNf();
				self::restore( $saved );
			}
		}
		return array(
			'side'       => $acf ? 'acf' : 'nfields',
			'types'      => $this->count,
			'runs'       => $this->runs,
			'median_ms'  => round( self::median( $times ), 3 ),
			'min_ms'     => round( min( $times ), 3 ),
			'sql'        => $sql,
			'registered' => $registered,
		);
	}

	/**
	 * NF's post type definitions and rewrite flag as they are before the run; a null flag marks an option that does not exist.
	 *
	 * @return array{defs:array<string,array<string,mixed>>,flush:mixed}
	 */
	private static function snapshot(): array {
		return array(
			'defs'  => \NFields\Definitions\DefinitionReader::all( \NFields\Definitions\DefinitionKind::PostType ),
			'flush' => get_option( \NFields\PostTypes\PostTypeRegistry::FLUSH, null ),
		);
	}

	/**
	 * Put NF's post type definitions and flag back as they were, so the run leaves no trace on the site.
	 *
	 * @param array{defs:array<string,array<string,mixed>>,flush:mixed} $saved Result of snapshot().
	 * @return void
	 */
	private static function restore( array $saved ): void {
		\NFields\Definitions\DefinitionReader::replace( \NFields\Definitions\DefinitionKind::PostType, $saved['defs'] );
		if ( null === $saved['flush'] ) {
			delete_option( \NFields\PostTypes\PostTypeRegistry::FLUSH );
		} else {
			update_option( \NFields\PostTypes\PostTypeRegistry::FLUSH, $saved['flush'], true );
		}
	}

	/**
	 * Median.
	 *
	 * @param float[] $values Values.
	 * @return float
	 */
	public static function median( array $values ): float {
		sort( $values );
		return array() === $values ? 0.0 : $values[ intdiv( count( $values ), 2 ) ];
	}

	/**
	 * A definition with the same labels and settings on both sides.
	 *
	 * @param string $key Post type key.
	 * @return array<string,mixed>
	 */
	public static function definition( string $key ): array {
		return array(
			'key'          => $key,
			'singular'     => 'Bench item',
			'plural'       => 'Bench items ' . $key,
			'rewrite_slug' => str_replace( '_', '-', $key ),
			'public'       => true,
			'has_archive'  => true,
			'hierarchical' => false,
			'show_in_rest' => true,
			'supports'     => array( 'title', 'editor', 'thumbnail' ),
		);
	}

	/**
	 * Unregister the benchmark's types.
	 *
	 * @return void
	 */
	private function unregister(): void {
		foreach ( $this->keys() as $key ) {
			if ( post_type_exists( $key ) ) {
				unregister_post_type( $key );
			}
		}
	}

	/**
	 * Store the definitions in NF.
	 *
	 * @return string|null Error message.
	 */
	private function createNf(): ?string {
		$registry = new \NFields\PostTypes\PostTypeRegistry();
		foreach ( $this->keys() as $key ) {
			$saved = $registry->save( self::definition( $key ) );
			if ( is_wp_error( $saved ) ) {
				return $saved->get_error_message();
			}
		}
		return null;
	}

	/**
	 * What NF does on `init`.
	 *
	 * @return void
	 */
	private function loadNf(): void {
		( new \NFields\PostTypes\PostTypeRegistrar() )->registerTypes();
	}

	/**
	 * Remove the definitions from NF.
	 *
	 * @return void
	 */
	private function removeNf(): void {
		$registry = new \NFields\PostTypes\PostTypeRegistry();
		foreach ( $this->keys() as $key ) {
			$registry->delete( $key );
		}
	}

	/**
	 * Store the definitions in ACF as `acf-post-type` posts.
	 *
	 * @return string|null Error message.
	 */
	private function createAcf(): ?string {
		if ( ! function_exists( 'acf_update_post_type' ) || ! function_exists( 'acf_get_internal_post_type_instance' ) ) {
			return 'This ACF version has no post type registration.';
		}
		foreach ( $this->keys() as $key ) {
			$saved = acf_update_post_type(
				array(
					'key'          => 'post_type_' . $key,
					'title'        => 'Bench items',
					'post_type'    => $key,
					'active'       => true,
					'public'       => true,
					'has_archive'  => true,
					'hierarchical' => false,
					'show_in_rest' => true,
					'supports'     => array( 'title', 'editor', 'thumbnail' ),
					'labels'       => array(
						'name'          => 'Bench items',
						'singular_name' => 'Bench item',
					),
				)
			);
			if ( empty( $saved['ID'] ) ) {
				return 'ACF refused a post type.';
			}
		}
		return null;
	}

	/**
	 * What ACF does on `init`.
	 *
	 * @return string|null Error message.
	 */
	private function loadAcf(): ?string {
		$instance = function_exists( 'acf_get_internal_post_type_instance' ) ? acf_get_internal_post_type_instance( 'acf-post-type' ) : null;
		if ( ! is_object( $instance ) || ! method_exists( $instance, 'register_post_types' ) ) {
			return 'This ACF version has no post type loader.';
		}
		$instance->register_post_types();
		return null;
	}

	/**
	 * Remove the definitions from ACF.
	 *
	 * @return void
	 */
	private function removeAcf(): void {
		if ( ! function_exists( 'acf_get_internal_post_type' ) || ! function_exists( 'acf_delete_post_type' ) ) {
			return;
		}
		foreach ( $this->keys() as $key ) {
			$found = acf_get_internal_post_type( 'post_type_' . $key, 'acf-post-type' );
			if ( is_array( $found ) && ! empty( $found['ID'] ) ) {
				acf_delete_post_type( $found['ID'] );
			}
		}
	}
}
