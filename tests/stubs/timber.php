<?php
/**
 * Timber 2 stub for PHPStan: the parts NF calls, with Timber 2.5's names and signatures.
 *
 * @package NF
 */

// phpcs:disable

namespace Timber\Integration {

	interface IntegrationInterface {
		public function should_init(): bool;
		public function init(): void;
	}
}

namespace Timber {

	class Timber {
		/** @return mixed */
		public static function get_post( mixed $query = false, $options = array() ) {}
		/** @return mixed */
		public static function get_attachment( mixed $query = false, $options = array() ) {}
		/** @return mixed */
		public static function get_image( mixed $query = false, $options = array() ) {}
		/** @return mixed */
		public static function get_posts( mixed $query = false, $options = array() ) {}
		/** @return iterable<mixed> */
		public static function get_terms( $args = null, array $options = array() ): iterable {}
		/** @return mixed */
		public static function get_term( $term = null ) {}
		/**
		 * @param array<mixed> $query
		 * @param array<mixed> $options
		 * @return iterable<mixed>
		 */
		public static function get_users( array $query = array(), array $options = array() ): iterable {}
		/** @return mixed */
		public static function get_user( $user = null ) {}
	}
}
