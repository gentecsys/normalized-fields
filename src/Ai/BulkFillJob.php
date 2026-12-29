<?php
/**
 * Background job: fill chosen fields on many posts with AI.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

use NFields\Core\Jobs\JobInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Fills the target fields of every post of one type, a few posts per step, as the capable user who queued the job.
 * Each value goes through the edit form's validation before it is written; the value it replaces is kept for undo.
 * The run stops at the post limit or the token budget, and can be paused and resumed: progress lives in the
 * option `nfields_ai_bulk_<id>`, so a restarted job carries on after the last post it finished.
 */
final class BulkFillJob implements JobInterface {

	public const KEY = 'ai_bulk_fill';

	/**
	 * Posts per step.
	 */
	public const CHUNK = 3;

	/**
	 * Error code for a post whose target fields all hold values already (not counted as a failure).
	 */
	public const NOT_EMPTY = 'nfields_ai_bulk_not_empty';

	/**
	 * Post IDs per option of replaced values.
	 */
	private const UNDO_RANGE = 200;

	/**
	 * Errors that would fail every post the same way (AI off, no provider, not allowed). The run stops at the first
	 * one, keeps that post for a resume, and records the code as the reason it stopped.
	 */
	public const STOPPING = array( 'nfields_ai_off', 'nfields_ai_forbidden', 'nfields_ai_post_type', 'nfields_ai_context', 'nfields_ai_unavailable' );

	/**
	 * Characters per token, for the budget when the provider reports no usage.
	 */
	private const CHARS_PER_TOKEN = 4;

	/**
	 * Constructor.
	 *
	 * @param FillService    $fill   Fill service.
	 * @param BulkFillSource $source Posts, values and writes.
	 * @param FieldGuard     $guard  Field filter.
	 */
	public function __construct(
		private readonly FillService $fill,
		private readonly BulkFillSource $source,
		private readonly FieldGuard $guard
	) {}

	/**
	 * Job key.
	 *
	 * @return string
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * Option that holds a run's progress.
	 *
	 * @param string $id Job id.
	 * @return string
	 */
	public static function progressOption( string $id ): string {
		return 'nfields_ai_bulk_' . sanitize_key( $id );
	}

	/**
	 * Option that holds the values a run replaced in one range of post IDs, so no option grows with the whole run.
	 *
	 * @param string $id      Job id.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public static function undoOption( string $id, int $post_id ): string {
		return 'nfields_ai_undo_' . sanitize_key( $id ) . '_b' . intdiv( $post_id, self::UNDO_RANGE );
	}

	/**
	 * Every option with replaced values of a run.
	 *
	 * @param string $id Job id.
	 * @return string[]
	 */
	public static function undoOptions( string $id ): array {
		global $wpdb;
		$like = $wpdb->esc_like( 'nfields_ai_undo_' . sanitize_key( $id ) . '_b' ) . '%';
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id", $like ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Initial state; carries on from saved progress when the same job ran before.
	 *
	 * @param array<string,mixed> $args `post_type`, `fields` (names), `template`, `limit`, `token_budget`, `user`.
	 * @return array<string,mixed>
	 */
	public function init( array $args ): array {
		$id    = \NFields\Core\Jobs\JobRunner::idFor( self::KEY, $args );
		$saved = get_option( self::progressOption( $id ), null );
		$state = array(
			'id'           => $id,
			'post_type'    => sanitize_key( (string) ( $args['post_type'] ?? '' ) ),
			'fields'       => BulkFill::names( $args['fields'] ?? array() ),
			'template'     => (string) ( $args['template'] ?? '' ),
			'limit'        => max( 0, (int) ( $args['limit'] ?? 0 ) ),
			'token_budget' => max( 0, (int) ( $args['token_budget'] ?? 0 ) ),
			'user'         => (int) ( $args['user'] ?? 0 ),
			'overwrite'    => ! empty( $args['overwrite'] ),
			'after'        => 0,
			'seen'         => 0,
			'filled'       => 0,
			'failed'       => 0,
			'skipped'      => 0,
			'tokens'       => 0,
			'stopped'      => '',
			'done'         => false,
		);
		if ( is_array( $saved ) ) {
			foreach ( array( 'after', 'seen', 'filled', 'failed', 'skipped', 'tokens' ) as $key ) {
				$state[ $key ] = (int) ( $saved[ $key ] ?? 0 );
			}
		}
		return $state;
	}

	/**
	 * One chunk of posts.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public function step( array $state ): array {
		$id = (string) $state['id'];
		if ( (bool) get_option( self::pauseOption( $id ), 0 ) ) {
			return $this->finish( $state, 'paused' );
		}
		$user = (int) $state['user'];
		if ( $user < 1 || ! user_can( $user, 'manage_options' ) ) {
			return $this->finish( $state, 'no_user' );
		}
		$previous_user = get_current_user_id();
		wp_set_current_user( $user );
		try {
			$state = $this->process( $state );
		} finally {
			wp_set_current_user( $previous_user );
		}
		return $state;
	}

	/**
	 * Option that pauses a run.
	 *
	 * @param string $id Job id.
	 * @return string
	 */
	public static function pauseOption( string $id ): string {
		return 'nfields_ai_bulk_pause_' . sanitize_key( $id );
	}

	/**
	 * Work through the next posts as the queuing user.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	private function process( array $state ): array {
		$limit  = (int) $state['limit'];
		$budget = (int) $state['token_budget'];
		$room   = $limit > 0 ? min( self::CHUNK, $limit - (int) $state['seen'] ) : self::CHUNK;
		if ( $room < 1 ) {
			return $this->finish( $state, 'limit' );
		}
		$ids = $this->source->ids( (string) $state['post_type'], (int) $state['after'], $room );
		if ( array() === $ids ) {
			return $this->finish( $state, 'complete' );
		}
		foreach ( $ids as $post_id ) {
			if ( $budget > 0 && (int) $state['tokens'] >= $budget ) {
				return $this->finish( $state, 'budget' );
			}
			$outcome = $this->fillPost( $state, $post_id );
			if ( in_array( $outcome['error'], self::STOPPING, true ) ) {
				// Every next post would fail the same way: stop now, and leave this post for the resume.
				return $this->finish( $state, $outcome['error'] );
			}
			$state['after'] = $post_id;
			++$state['seen'];
			$state['tokens'] += $outcome['tokens'];
			if ( $outcome['skipped'] ) {
				++$state['skipped'];
			} elseif ( $outcome['ok'] ) {
				++$state['filled'];
			} else {
				++$state['failed'];
			}
		}
		$this->saveProgress( $state );
		return $state;
	}

	/**
	 * Fill one post.
	 *
	 * @param array<string,mixed> $state   State.
	 * @param int                 $post_id Post ID.
	 * @return array{ok:bool,tokens:int,skipped:bool,error:string}
	 */
	private function fillPost( array $state, int $post_id ): array {
		$run = $this->compute( $state, $post_id );
		if ( null === $run['values'] ) {
			return array(
				'ok'      => false,
				'tokens'  => $run['tokens'],
				'skipped' => self::NOT_EMPTY === $run['error'],
				'error'   => $run['error'],
			);
		}
		$values = $run['values'];
		$used   = $run['tokens'];
		$before = array();
		foreach ( array_keys( $values ) as $key ) {
			$before[ (string) $key ] = $this->source->read( $post_id, (string) $key );
		}
		if ( ! $this->remember( (string) $state['id'], $post_id, $before ) ) {
			// Without the old values the run could not be undone: leave the post as it is.
			return array(
				'ok'      => false,
				'tokens'  => $used,
				'skipped' => false,
				'error'   => 'nfields_ai_bulk_undo',
			);
		}
		$this->source->write( $post_id, $values );
		/**
		 * Fires after an AI bulk fill wrote values to a post.
		 *
		 * @param int                 $post_id Post ID.
		 * @param array<string,mixed> $values  Values written, by field key.
		 * @param int                 $user    User who queued the run.
		 * @param string              $job     Job id.
		 */
		do_action( 'nfields/ai/write', $post_id, $values, (int) $state['user'], (string) $state['id'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return array(
			'ok'      => true,
			'tokens'  => $used,
			'skipped' => false,
			'error'   => '',
		);
	}

	/**
	 * What a run would write to one post, without writing it (for the dry run).
	 *
	 * @param array<string,mixed> $args    Normalised job arguments.
	 * @param int                 $post_id Post ID.
	 * @return array{post_id:int,values:array<string,mixed>|null,error:string,skipped:string[]}
	 */
	public function preview( array $args, int $post_id ): array {
		$state = $this->init( $args );
		$run   = $this->compute( $state, $post_id );
		return array(
			'post_id' => $post_id,
			'values'  => $run['values'],
			'error'   => $run['error'],
			'skipped' => $run['skipped'],
		);
	}

	/**
	 * Ask the model and validate its answer for one post.
	 *
	 * @param array<string,mixed> $state   State.
	 * @param int                 $post_id Post ID.
	 * @return array{values:array<string,mixed>|null,tokens:int,error:string,skipped:string[]}
	 */
	private function compute( array $state, int $post_id ): array {
		$all     = $this->source->fields( $post_id );
		$target  = array();
		$skipped = array();
		foreach ( $all as $key => $field ) {
			if ( ! in_array( (string) ( $field['name'] ?? '' ), $state['fields'], true ) ) {
				continue;
			}
			if ( empty( $state['overwrite'] ) && ! self::isEmpty( $this->source->read( $post_id, (string) $key ) ) ) {
				$skipped[] = (string) ( $field['name'] ?? '' );
				continue;
			}
			$target[ (string) $key ] = $field;
		}
		if ( array() === $target && array() !== $skipped ) {
			return array(
				'values'  => null,
				'tokens'  => 0,
				'error'   => self::NOT_EMPTY,
				'skipped' => $skipped,
			);
		}
		$text = $this->render( (string) $state['template'], $post_id, $all );
		if ( array() === $target || '' === trim( $text ) ) {
			return array(
				'values'  => null,
				'tokens'  => 0,
				'error'   => 'nfields_ai_bulk_nothing',
				'skipped' => $skipped,
			);
		}
		$result = $this->fill->fill( (string) $state['post_type'], $post_id, $text, $target, null, true );
		$used   = (int) ceil( strlen( $text ) / self::CHARS_PER_TOKEN );
		if ( $result instanceof \WP_Error ) {
			return array(
				'values'  => null,
				'tokens'  => $used,
				'error'   => $result->get_error_code(),
				'skipped' => $skipped,
			);
		}
		$used  += (int) ceil( strlen( (string) wp_json_encode( $result['values'] ) ) / self::CHARS_PER_TOKEN );
		$values = $this->source->check( $post_id, $result['values'] );
		if ( $values instanceof \WP_Error ) {
			// One bad value rejects the whole answer for this post; nothing is half-written.
			return array(
				'values'  => null,
				'tokens'  => $used,
				'error'   => $values->get_error_code(),
				'skipped' => $skipped,
			);
		}
		return array(
			'values'  => array() === $values ? null : $values,
			'tokens'  => $used,
			'error'   => array() === $values ? 'nfields_ai_bulk_nothing' : '',
			'skipped' => $skipped,
		);
	}

	/**
	 * Whether a stored value counts as empty (nothing a person would lose).
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function isEmpty( mixed $value ): bool {
		return null === $value || '' === $value || false === $value || array() === $value;
	}

	/**
	 * Put source field values into the template. Excluded fields give an empty string.
	 *
	 * @param string                            $template Template with `{field_name}` placeholders.
	 * @param int                               $post_id  Post ID.
	 * @param array<string,array<string,mixed>> $fields   Fields of the post by key.
	 * @return string
	 */
	private function render( string $template, int $post_id, array $fields ): string {
		$by_name = array();
		foreach ( $fields as $key => $field ) {
			$by_name[ (string) ( $field['name'] ?? '' ) ] = array( (string) $key, $field );
		}
		return (string) preg_replace_callback(
			'/\{([a-z0-9_-]+)\}/i',
			function ( array $m ) use ( $by_name, $post_id ): string {
				if ( 'post_title' === $m[1] ) {
					return get_the_title( $post_id );
				}
				if ( 'post_content' === $m[1] ) {
					return wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) );
				}
				if ( ! isset( $by_name[ $m[1] ] ) || ! $this->guard->allows( $by_name[ $m[1] ][1] ) ) {
					return '';
				}
				$value = $this->source->read( $post_id, $by_name[ $m[1] ][0] );
				return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
			},
			$template
		);
	}

	/**
	 * Keep the values a post had before the run changed them, once per post.
	 *
	 * @param string              $id      Job id.
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $before  Previous values by field key.
	 * @return bool Whether the old values are stored.
	 */
	private function remember( string $id, int $post_id, array $before ): bool {
		$name  = self::undoOption( $id, $post_id );
		$saved = get_option( $name, array() );
		$saved = is_array( $saved ) ? $saved : array();
		if ( isset( $saved[ $post_id ] ) ) {
			return true;
		}
		$saved[ $post_id ] = $before;
		return update_option( $name, $saved, false );
	}

	/**
	 * Save progress so a paused or stopped run can carry on.
	 *
	 * @param array<string,mixed> $state State.
	 * @return void
	 */
	private function saveProgress( array $state ): void {
		$keep = array();
		foreach ( array( 'after', 'seen', 'filled', 'failed', 'skipped', 'tokens' ) as $key ) {
			$keep[ $key ] = (int) $state[ $key ];
		}
		$keep['stopped'] = (string) $state['stopped'];
		update_option( self::progressOption( (string) $state['id'] ), $keep, false );
	}

	/**
	 * Stop the run and say why.
	 *
	 * @param array<string,mixed> $state  State.
	 * @param string              $reason `complete`, `limit`, `budget`, `paused`, `no_user`, or one of STOPPING.
	 * @return array<string,mixed>
	 */
	private function finish( array $state, string $reason ): array {
		$state['stopped'] = $reason;
		$state['done']    = true;
		$this->saveProgress( $state );
		return $state;
	}
}
