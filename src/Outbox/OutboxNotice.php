<?php
/**
 * Admin notice while writes wait in the outbox.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Outbox;

defined( 'ABSPATH' ) || exit;

/**
 * Tells administrators that saved values could not reach PostgreSQL and are queued. The flag option is set by the
 * Store when it queues a write; the notice clears it once the outbox is empty.
 */
final class OutboxNotice {

	/**
	 * Constructor.
	 *
	 * @param OutboxStore|null $outbox Outbox; defaults to a new OutboxStore.
	 */
	public function __construct( private ?OutboxStore $outbox = null ) {}

	/**
	 * Hook the notice.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Print the notice while entries wait.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( OutboxStore::QUEUED_OPTION ) ) {
			return;
		}
		$outbox = $this->outbox ??= new OutboxStore();
		$count  = $outbox->count();
		if ( 0 === $count ) {
			delete_option( OutboxStore::QUEUED_OPTION );
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of queued writes. */
					_n(
						'%d saved change could not reach the Normalized Fields database and is queued. It will be applied when the connection is back.',
						'%d saved changes could not reach the Normalized Fields database and are queued. They will be applied when the connection is back.',
						$count,
						'normalized-fields'
					),
					$count
				)
			)
		);
	}
}
