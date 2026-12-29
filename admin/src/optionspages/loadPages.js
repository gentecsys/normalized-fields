import apiFetch from '@wordpress/api-fetch';
import { parentLabel, withAdminMenus } from './optionsPageHelpers';

export const BASE = '/nfields/v1/admin/options-pages';

/**
 * Every options page with what the list and the edit page need beside it.
 *
 * @return {Promise<{items: Object[], parents: Object[], capabilities: string[]}>} Pages, parent choices, capabilities.
 */
export async function loadPages() {
	const res = await apiFetch( { path: BASE } );
	const parents = withAdminMenus(
		res.parents,
		window.nfieldsAdmin?.adminMenus
	);
	if ( window.nfieldsAdmin?.site ) {
		// The collection builder offers the pages as they are now.
		window.nfieldsAdmin.site.optionsPages = res.rule_choices;
	}
	return {
		parents,
		capabilities: res.capabilities,
		items: res.pages.map( ( p ) => ( {
			...p,
			status: p.active ? 'active' : 'inactive',
			parent_label: parentLabel( p.parent, parents ),
		} ) ),
	};
}
