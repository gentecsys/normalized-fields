<?php
/**
 * Background jobs: port or verify the values of ACF field groups, wherever they are.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Acf\Bridge;
use NFields\Core\Jobs\JobInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the posts (of any type), terms, users, comments and options pages that hold values of a field group and copies
 * the values into NF, or compares them. The database finds the objects by ACF's references (`_name` meta rows), so
 * location rules do not matter and objects without values cost next to nothing. Resumable and safe to repeat.
 *
 * Arguments: group (field group key, or ALL), chunk (int, optional).
 * State: `counts` holds the objects with values by kind; `unsupported` the options pages NF cannot store.
 */
final class GroupPortJob implements JobInterface {

	public const PORT   = 'port_group';
	public const VERIFY = 'verify_group';

	/**
	 * The group argument that stands for every portable field group.
	 */
	public const ALL = 'all';

	public const CHUNK    = 50;
	public const MAX_LIST = 100;

	/**
	 * Object kinds in the order they are walked.
	 */
	private const KINDS = array( 'post', 'term', 'user', 'comment', 'option' );

	/**
	 * Constructor.
	 *
	 * @param string       $action   PORT or VERIFY.
	 * @param AcfSource    $source   Field source.
	 * @param AcfCopier    $copier   Value copier.
	 * @param PortVerifier $verifier Verifier.
	 */
	public function __construct( private readonly string $action, private readonly AcfSource $source, private readonly AcfCopier $copier, private readonly PortVerifier $verifier ) {}

	/**
	 * Job type.
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->action;
	}

	/**
	 * Initial state.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	public function init( array $args ): array {
		return array(
			'group'       => (string) ( $args['group'] ?? '' ),
			'chunk'       => max( 1, absint( $args['chunk'] ?? self::CHUNK ) ),
			'kind'        => 0,
			'after'       => 0,
			'objects'     => 0,
			'counts'      => array(),
			'unsupported' => 0,
			'values'      => 0,
			'mismatches'  => 0,
			'list'        => array(),
			'error'       => '',
			'done'        => false,
		);
	}

	/**
	 * Handle the next chunk of one kind.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public function step( array $state ): array {
		if ( ! $this->source->available() ) {
			return array(
				'error' => 'acf_unavailable',
				'done'  => true,
			) + $state;
		}
		$fields = $this->source->portableFields( $this->source->only( (string) $state['group'] ) );
		if ( array() === $fields ) {
			return array(
				'error' => 'no_group',
				'done'  => true,
			) + $state;
		}
		$kind  = self::KINDS[ absint( $state['kind'] ) ];
		$chunk = max( 1, absint( $state['chunk'] ) );
		if ( 'option' === $kind ) {
			foreach ( ObjectPortJob::optionPages() as $acf_id ) {
				$state = $this->handle( $state, $kind, $acf_id, $fields );
			}
			$state['done'] = true;
		} else {
			$ids = $this->listIds( $kind, $fields, absint( $state['after'] ), $chunk );
			if ( array() !== $ids ) {
				update_meta_cache( $kind, $ids );
			}
			foreach ( $ids as $id ) {
				$state          = $this->handle( $state, $kind, 'post' === $kind ? $id : $kind . '_' . $id, $fields );
				$state['after'] = $id;
			}
			if ( count( $ids ) < $chunk ) {
				$state['kind']  = absint( $state['kind'] ) + 1;
				$state['after'] = 0;
			}
		}
		if ( self::PORT === $this->action ) {
			$this->copier->flush();
		}
		return $state;
	}

	/**
	 * Port or verify one object.
	 *
	 * @param array<string,mixed>            $state  State.
	 * @param string                         $kind   Object kind.
	 * @param int|string                     $acf_id ACF object ID.
	 * @param array<int,array<string,mixed>> $fields Fields of the group.
	 * @return array<string,mixed>
	 */
	private function handle( array $state, string $kind, int|string $acf_id, array $fields ): array {
		$held = array_values( array_filter( $fields, fn( array $field ): bool => $this->copier->holds( $acf_id, $field ) ) );
		if ( array() === $held ) {
			return $state;
		}
		if ( null === Bridge::decode( $acf_id ) ) {
			// An options page with an ID of its own that NF cannot store: counted, never reported as ported.
			$state['unsupported'] = absint( $state['unsupported'] ) + 1;
			return $state;
		}
		$state['objects']         = absint( $state['objects'] ) + 1;
		$state['counts'][ $kind ] = absint( $state['counts'][ $kind ] ?? 0 ) + 1;
		if ( self::PORT === $this->action ) {
			foreach ( $held as $field ) {
				$state['values'] = absint( $state['values'] ) + ( $this->copier->copy( $acf_id, $field ) ? 1 : 0 );
			}
			return $state;
		}
		foreach ( $this->verifier->verify( $acf_id, $held ) as $mismatch ) {
			$state['mismatches'] = absint( $state['mismatches'] ) + 1;
			if ( count( (array) $state['list'] ) < self::MAX_LIST ) {
				$state['list'][] = $mismatch;
			}
		}
		return $state;
	}

	/**
	 * IDs after an ID, ascending, of objects with an ACF reference for one of the fields.
	 *
	 * @param string                         $kind   post, term, user or comment.
	 * @param array<int,array<string,mixed>> $fields Fields.
	 * @param int                            $after  Last ID done.
	 * @param int                            $limit  Chunk size.
	 * @return int[]
	 */
	private function listIds( string $kind, array $fields, int $after, int $limit ): array {
		global $wpdb;
		[ $table, $id, $meta, $ref ] = match ( $kind ) {
			'term'    => array( $wpdb->terms, 'term_id', $wpdb->termmeta, 'term_id' ),
			'user'    => array( $wpdb->users, 'ID', $wpdb->usermeta, 'user_id' ),
			'comment' => array( $wpdb->comments, 'comment_ID', $wpdb->commentmeta, 'comment_id' ),
			default   => array( $wpdb->posts, 'ID', $wpdb->postmeta, 'post_id' ),
		};
		$names = array_values( array_unique( array_map( static fn( array $f ): string => '_' . $f['name'], $fields ) ) );
		$in    = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		// Revisions are not ported, and auto-drafts hold no values worth porting.
		$where = 'post' === $kind ? "AND o.post_type <> 'revision' AND o.post_status <> 'auto-draft'" : '';
		// Core tables, so $wpdb (ADR-0009). In ID order, so that the limit ends the walk early on large sites.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT o.%i FROM %i o WHERE o.%i > %d {$where} AND EXISTS ( SELECT 1 FROM %i m WHERE m.%i = o.%i AND m.meta_key IN ({$in}) ) ORDER BY o.%i ASC LIMIT %d",
				array_merge( array( $id, $table, $id, $after, $meta, $ref, $id ), $names, array( $id, $limit ) )
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
	}
}
