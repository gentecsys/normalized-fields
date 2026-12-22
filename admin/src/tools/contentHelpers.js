import { __ } from '@wordpress/i18n';

export const TYPE_LABELS = {
	post: __( 'Posts', 'normalized-fields' ),
	term: __( 'Terms', 'normalized-fields' ),
	user: __( 'Users', 'normalized-fields' ),
	comment: __( 'Comments', 'normalized-fields' ),
};

/**
 * Rows for the match table of a content import report.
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
 * Whether the report has values that a real run would write.
 *
 * @param {Object} report Import report from a dry run.
 * @return {boolean} True when there is something to import.
 */
export function canRunImport( report ) {
	return !! report && report.dry_run === true && report.written > 0;
}
