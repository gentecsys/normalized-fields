import { __ } from '@wordpress/i18n';

/**
 * Area names, by the scanner's area key.
 */
export const AREAS = {
	seo: __( 'SEO', 'normalized-fields' ),
	translation: __( 'Translation', 'normalized-fields' ),
	search: __( 'Search and filters', 'normalized-fields' ),
	import: __( 'Import', 'normalized-fields' ),
	editing: __( 'Editing', 'normalized-fields' ),
	builder: __( 'Page builder', 'normalized-fields' ),
	commerce: __( 'Shop and forms', 'normalized-fields' ),
};

/**
 * Badge tone and label, by status.
 */
export const STATUS = {
	on: [ 'success', __( 'Adapter on', 'normalized-fields' ) ],
	off: [ 'warning', __( 'Adapter off', 'normalized-fields' ) ],
	missing: [ 'warning', __( 'No adapter yet', 'normalized-fields' ) ],
	covered: [ 'neutral', __( 'Works with NF', 'normalized-fields' ) ],
};

/**
 * Where a detected plugin stands.
 *
 * @param {Object} plugin Plugin from the scanner report.
 * @return {string} on, off, missing or covered.
 */
export function pluginStatus( plugin ) {
	if ( plugin.available ) {
		return plugin.enabled ? 'on' : 'off';
	}
	return ( plugin.cover ?? [] ).includes( 'adapter' ) ? 'missing' : 'covered';
}

/**
 * One sentence on how NF works with the plugin.
 *
 * @param {Object} plugin Plugin from the scanner report.
 * @return {string} Text.
 */
export function pluginText( plugin ) {
	const status = pluginStatus( plugin );
	const cover = plugin.cover ?? [];
	if ( status === 'on' ) {
		return __(
			'NF hands this plugin its field values directly.',
			'normalized-fields'
		);
	}
	if ( status === 'off' ) {
		return __(
			'NF has an adapter for this plugin, but it is switched off, so the plugin does not see NF values.',
			'normalized-fields'
		);
	}
	if ( status === 'missing' ) {
		return __(
			'NF has no adapter for this plugin yet. Fields it reads through WordPress meta functions still work.',
			'normalized-fields'
		);
	}
	if ( cover.includes( 'mirror' ) ) {
		return __(
			'This plugin reads some fields with its own database queries. Copy those fields to the meta table (postmeta mirror).',
			'normalized-fields'
		);
	}
	if ( cover.includes( 'shim' ) ) {
		return __(
			"This plugin calls ACF's functions. NF answers them, so it keeps working without ACF.",
			'normalized-fields'
		);
	}
	return __(
		'This plugin reads fields through WordPress meta functions, which NF answers.',
		'normalized-fields'
	);
}

/**
 * Plugins grouped by area, in the order of AREAS.
 *
 * @param {Object[]} plugins Plugins from the scanner report.
 * @return {Array<[string, Object[]]>} Area key and its plugins.
 */
export function byArea( plugins ) {
	const groups = new Map();
	for ( const plugin of plugins ) {
		const list = groups.get( plugin.area ) ?? [];
		list.push( plugin );
		groups.set( plugin.area, list );
	}
	const order = Object.keys( AREAS );
	return [ ...groups.entries() ].sort(
		( a, b ) =>
			( order.indexOf( a[ 0 ] ) + 1 || 99 ) -
			( order.indexOf( b[ 0 ] ) + 1 || 99 )
	);
}
