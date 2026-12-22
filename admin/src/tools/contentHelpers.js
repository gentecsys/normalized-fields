import { __, _n, sprintf } from '@wordpress/i18n';

export const TYPE_LABELS = {
	post: __( 'Posts', 'normalized-fields' ),
	term: __( 'Terms', 'normalized-fields' ),
	user: __( 'Users', 'normalized-fields' ),
	comment: __( 'Comments', 'normalized-fields' ),
	option: __( 'Options pages', 'normalized-fields' ),
};

/**
 * Rows for the match summary of a content import report.
 *
 * @param {Object} report Import report from the REST route.
 * @return {Array<{type:string,label:string,matched:number,unmatched:number}>} Rows with at least one object.
 */
export function matchRows( report ) {
	return Object.keys( TYPE_LABELS )
		.map( ( type ) => ( {
			type,
			label: TYPE_LABELS[ type ],
			matched: report?.matched?.[ type ] ?? 0,
			unmatched: report?.unmatched?.[ type ] ?? 0,
		} ) )
		.filter( ( row ) => row.matched + row.unmatched > 0 );
}

/**
 * Summary tiles: values to write, objects found per type, objects not on this site, references without a match.
 *
 * @param {Object} report Import report from the REST route.
 * @return {Array<{key:string,value:number,label:string}>} Tiles; the last two only when not zero.
 */
export function summaryTiles( report ) {
	if ( ! report ) {
		return [];
	}
	const rows = matchRows( report );
	const missing = rows.reduce( ( sum, row ) => sum + row.unmatched, 0 );
	const tiles = [
		{
			key: 'written',
			value: report.written ?? 0,
			label: report.dry_run
				? __( 'Values to write', 'normalized-fields' )
				: __( 'Values written', 'normalized-fields' ),
		},
		...rows.map( ( row ) => ( {
			key: row.type,
			value: row.matched,
			label: sprintf(
				/* translators: %s: object type, such as Posts. */
				__( '%s found here', 'normalized-fields' ),
				row.label
			),
		} ) ),
	];
	if ( missing > 0 ) {
		tiles.push( {
			key: 'missing',
			value: missing,
			label: __( 'Not on this site', 'normalized-fields' ),
		} );
	}
	if ( ( report.unresolved_total ?? 0 ) > 0 ) {
		tiles.push( {
			key: 'unresolved',
			value: report.unresolved_total,
			label: __( 'References without a match', 'normalized-fields' ),
		} );
	}
	return tiles;
}

/**
 * One sentence on what the import did or would do.
 *
 * @param {Object} report Import report from the REST route.
 * @return {string} Sentence.
 */
export function summaryText( report ) {
	const n = report?.written ?? 0;
	if ( report?.dry_run ) {
		return n > 0
			? sprintf(
					/* translators: %d: number of values. */
					_n(
						'%d value would be written. Nothing has been changed yet.',
						'%d values would be written. Nothing has been changed yet.',
						n,
						'normalized-fields'
					),
					n
				)
			: __(
					'Nothing in this package matches this site, so there is nothing to import.',
					'normalized-fields'
				);
	}
	return sprintf(
		/* translators: %d: number of values. */
		_n( '%d value written.', '%d values written.', n, 'normalized-fields' ),
		n
	);
}

/**
 * Whether the report has values that a real run would write.
 *
 * @param {Object} report Import report from a dry run.
 * @return {boolean} True when there is something to import.
 */
export function canRunImport( report ) {
	return !! report && report.dry_run === true && report.written > 0;
}
