import { TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import CollectionsList from './CollectionsList';

const TABS = [
	{ name: 'collections', title: __( 'Collections', 'normalized-fields' ) },
	{ name: 'tools', title: __( 'Tools', 'normalized-fields' ) },
	{ name: 'health', title: __( 'Health', 'normalized-fields' ) },
];

function Placeholder() {
	return (
		<section className="nf-admin__panel">
			<p>
				{ __(
					'This screen is not available yet.',
					'normalized-fields'
				) }
			</p>
		</section>
	);
}

export default function App() {
	return (
		<div className="nf-admin">
			<TabPanel
				className="nf-admin__tabs"
				tabs={ TABS }
				orientation="horizontal"
			>
				{ ( tab ) =>
					tab.name === 'collections' ? (
						<CollectionsList />
					) : (
						<Placeholder />
					)
				}
			</TabPanel>
		</div>
	);
}
