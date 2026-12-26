import { __, _n, sprintf } from '@wordpress/i18n';

/** Kinds in the order the screen lists them. */
export const KINDS = [
	[ 'post_types', __( 'Post types', 'normalized-fields' ) ],
	[ 'taxonomies', __( 'Taxonomies', 'normalized-fields' ) ],
	[ 'options_pages', __( 'Options pages', 'normalized-fields' ) ],
];

/**
 * Request body selection (kind => keys) from a set of `kind:key` ids. A kind with nothing chosen is left out.
 *
 * @param {Iterable<string>} chosen Chosen `kind:key` ids.
 * @return {Object<string,string[]>} Selection.
 */
export function selectionFrom( chosen ) {
	const out = {};
	for ( const id of chosen ) {
		const at = id.indexOf( ':' );
		if ( at > 0 ) {
			const kind = id.slice( 0, at );
			out[ kind ] = [ ...( out[ kind ] ?? [] ), id.slice( at + 1 ) ];
		}
	}
	return out;
}

/**
 * Items of one kind.
 *
 * @param {Object[]} items Items from the overview.
 * @param {string}   kind  Kind.
 * @return {Object[]} Items.
 */
export function itemsOfKind( items, kind ) {
	return ( items ?? [] ).filter( ( item ) => item.kind === kind );
}

/**
 * Whether a push can be sent: something chosen and at least one site that is ready.
 *
 * @param {Set<string>} chosen Chosen item ids.
 * @param {number[]}    sites  Chosen site ids.
 * @return {boolean} Whether to enable the buttons.
 */
export function canSend( chosen, sites ) {
	return chosen.size > 0 && sites.length > 0;
}

/**
 * Plain words for a site report.
 *
 * @param {Object} report Report from the server: `status`, `message`, `result`.
 * @return {{tone:string,label:string,details:string[]}} Badge tone, headline and lines.
 */
export function describeReport( report ) {
	const result = report?.result ?? {};
	const details = [];
	if ( report?.message ) {
		details.push( report.message );
	}
	if ( report?.status === 'dry_run' ) {
		const counts = {};
		for ( const row of result.items ?? [] ) {
			counts[ row.status ] = ( counts[ row.status ] ?? 0 ) + 1;
		}
		const names = {
			new: __( 'new', 'normalized-fields' ),
			changed: __( 'changed', 'normalized-fields' ),
			identical: __( 'identical', 'normalized-fields' ),
			invalid: __( 'not valid', 'normalized-fields' ),
		};
		for ( const [ status, name ] of Object.entries( names ) ) {
			if ( counts[ status ] ) {
				details.push( `${ name }: ${ counts[ status ] }` );
			}
		}
		for ( const row of result.items ?? [] ) {
			for ( const error of row.errors ?? [] ) {
				details.push( `${ row.kind }:${ row.key }: ${ error }` );
			}
		}
		const valid = result.valid !== false;
		return {
			tone: valid ? 'success' : 'error',
			label: valid
				? __( 'Would push', 'normalized-fields' )
				: __( 'Would fail', 'normalized-fields' ),
			details,
		};
	}
	const saved = result.saved ?? [];
	const skipped = result.skipped ?? [];
	if ( report?.status === 'ok' ) {
		details.push(
			sprintf(
				/* translators: %d: number of items. */
				_n(
					'%d item saved',
					'%d items saved',
					saved.length,
					'normalized-fields'
				),
				saved.length
			)
		);
		if ( skipped.length ) {
			details.push(
				sprintf(
					/* translators: %d: number of items. */
					_n(
						'%d item skipped',
						'%d items skipped',
						skipped.length,
						'normalized-fields'
					),
					skipped.length
				)
			);
		}
		return {
			tone: 'success',
			label: __( 'Pushed', 'normalized-fields' ),
			details,
		};
	}
	for ( const [ id, messages ] of Object.entries( result.errors ?? {} ) ) {
		for ( const message of messages ) {
			details.push( `${ id }: ${ message }` );
		}
	}
	if ( report?.status === 'skipped' ) {
		return {
			tone: 'warning',
			label: __( 'Skipped', 'normalized-fields' ),
			details,
		};
	}
	return {
		tone: 'error',
		label: __( 'Failed', 'normalized-fields' ),
		details,
	};
}

/**
 * A heading line for the result list.
 *
 * @param {Object[]} reports Reports.
 * @param {boolean}  dryRun  Whether the reports come from a preview.
 * @return {string} Text for the screen reader and the page.
 */
export function summarize( reports, dryRun ) {
	const bad = reports.filter(
		( r ) =>
			r.status === 'failed' ||
			r.status === 'skipped' ||
			( r.status === 'dry_run' && r.result?.valid === false )
	).length;
	const total = reports.length;
	if ( dryRun ) {
		return sprintf(
			/* translators: 1: sites that could take the items, 2: number of sites. */
			__(
				'Preview: %1$d of %2$d sites can take the items.',
				'normalized-fields'
			),
			total - bad,
			total
		);
	}
	return sprintf(
		/* translators: 1: sites that took the items, 2: number of sites. */
		__( 'Pushed to %1$d of %2$d sites.', 'normalized-fields' ),
		total - bad,
		total
	);
}
