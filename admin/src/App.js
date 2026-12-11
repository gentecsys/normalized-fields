import { TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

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
				{ ( tab ) => <Placeholder /> }
			</TabPanel>
		</div>
	);
}
