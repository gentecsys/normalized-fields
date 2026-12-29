import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Whether post types, taxonomies and options pages are read-only here (production site, editing not allowed).
 *
 * @return {boolean} True when the editors are locked.
 */
export const definitionsLocked = () =>
	Boolean( window.nfieldsAdmin?.definitionsLocked );

// Explains the lock on the three definition screens.
export function LockedNotice() {
	return (
		<Notice status="info" isDismissible={ false }>
			{ __(
				'This is a production site, so post types, taxonomies and options pages are read-only here. Change them in code, import them, use WP-CLI, or allow editing in Settings.',
				'normalized-fields'
			) }
		</Notice>
	);
}
