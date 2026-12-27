import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Why a row was not put back, by the reason the route gives.
 */
const REASONS = {
	has_value: __( 'it has a value again', 'normalized-fields' ),
	id_taken: __( 'its row ID is taken', 'normalized-fields' ),
	failed: __( 'the row could not be written', 'normalized-fields' ),
};

/**
 * Whether an answer is a list of backups (anything else is a load error, never rendered).
 *
 * @param {unknown} data Answer.
 * @return {boolean} Whether it is a list.
 */
export const isBackupList = ( data ) =>
	Array.isArray( data ) &&
	data.every(
		( item ) =>
			typeof item?.collection === 'string' &&
			Number.isInteger( item.rows )
	);

/**
 * The reason text for a skipped row.
 *
 * @param {string} reason Reason from the route.
 * @return {string} Text.
 */
export const reasonText = ( reason ) =>
	REASONS[ reason ] ?? __( 'it could not be restored', 'normalized-fields' );

/**
 * The sentence after a restore.
 *
 * @param {Object} result Answer of the restore route.
 * @return {string} Text.
 */
export function restoreText( result ) {
	const done = sprintf(
		/* translators: %d: number of meta rows. */
		_n(
			'Restored %d row.',
			'Restored %d rows.',
			result.restored,
			'normalized-fields'
		),
		result.restored
	);
	if ( ! result.skipped_total ) {
		return done;
	}
	return (
		done +
		' ' +
		sprintf(
			/* translators: %d: number of meta rows. */
			_n(
				'%d row was skipped and stays in the backup.',
				'%d rows were skipped and stay in the backup.',
				result.skipped_total,
				'normalized-fields'
			),
			result.skipped_total
		)
	);
}

/**
 * When and by whom a backup was taken, as one phrase.
 *
 * @param {Object} item Backup from the list.
 * @return {string} Text.
 */
export function takenText( item ) {
	// The route gives the time in UTC (`Y-m-d H:i:s`).
	const when = item.taken ? item.taken.slice( 0, 16 ) + ' UTC' : '';
	if ( when && item.taken_by ) {
		return sprintf(
			/* translators: 1: date and time, 2: user name. */
			__( 'Taken %1$s by %2$s', 'normalized-fields' ),
			when,
			item.taken_by
		);
	}
	return when
		? sprintf(
				/* translators: %s: date and time. */
				__( 'Taken %s', 'normalized-fields' ),
				when
			)
		: '';
}
