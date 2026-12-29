<?php
/**
 * NF's own record of AI calls.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * Core's before and after events do not fire on WordPress 7.0, so every call is recorded here. The log keeps the
 * latest entries in an option and holds no prompts or values.
 */
final class CallLog {

	/**
	 * Option key.
	 */
	public const OPTION = 'nfields_ai_log';

	/**
	 * Most entries kept.
	 */
	public const KEEP = 200;

	/**
	 * Add an entry.
	 *
	 * @param string   $feature Feature slug.
	 * @param int      $user_id Acting user, 0 for WP-CLI or a job.
	 * @param string   $target  Object the call was about, such as `post:12`.
	 * @param int|null $tokens  Token count when the provider gave one.
	 * @param string   $status  `ok` or an error code.
	 * @return void
	 */
	public function record( string $feature, int $user_id, string $target, ?int $tokens, string $status ): void {
		$entries   = $this->entries();
		$entries[] = array(
			'time'    => time(),
			'feature' => sanitize_key( $feature ),
			'user'    => $user_id,
			'object'  => sanitize_text_field( $target ),
			'tokens'  => $tokens,
			'status'  => sanitize_text_field( $status ),
		);
		update_option( self::OPTION, array_slice( $entries, -self::KEEP ), false );
	}

	/**
	 * Entries, oldest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function entries(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? array_values( $stored ) : array();
	}
}
