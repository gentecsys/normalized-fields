/**
 * One-line summary of how many rows editors can add to a Series on a post.
 * Min and max limit rows on the post, never sub-fields in the builder. The minimum applies once a row
 * exists or the field is required, so the line never says editors must add rows.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * @param {Object} field Series definition.
 * @return {string} Summary such as "Editors can add 1 to 3 rows".
 */
export function rowLimitSummary( field ) {
	const min = Math.max( 0, Number( field?.min ) || 0 );
	const max = Math.max( 0, Number( field?.max ) || 0 );

	if ( max === 0 && min === 0 ) {
		return __( 'Editors can add any number of rows', 'normalized-fields' );
	}
	if ( max === 0 ) {
		return sprintf(
			/* translators: %d: minimum number of rows. */
			_n(
				'Editors can add %d or more row',
				'Editors can add %d or more rows',
				min,
				'normalized-fields'
			),
			min
		);
	}
	if ( min === max ) {
		return sprintf(
			/* translators: %d: exact number of rows. */
			_n(
				'Editors can add exactly %d row',
				'Editors can add exactly %d rows',
				max,
				'normalized-fields'
			),
			max
		);
	}
	if ( min === 0 ) {
		return sprintf(
			/* translators: %d: maximum number of rows. */
			_n(
				'Editors can add up to %d row',
				'Editors can add up to %d rows',
				max,
				'normalized-fields'
			),
			max
		);
	}
	return sprintf(
		/* translators: 1: minimum number of rows, 2: maximum number of rows. */
		__( 'Editors can add %1$d to %2$d rows', 'normalized-fields' ),
		min,
		max
	);
}
