import { TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const TABS = [
	{ name: 'collections', title: __( 'Collections', 'normalized-fields' ) },
	{ name: 'tools', title: __( 'Tools', 'normalized-fields' ) },
	{ name: 'health', title: __( 'Health', 'normalized-fields' ) },
];

function Placeholder( { title } ) {
	return (
		<section className="nf-admin__panel">
			<h2>{ title }</h2>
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
			<h1 className="nf-admin__title">
				{ __( 'Normalized Fields', 'normalized-fields' ) }
			</h1>
			<TabPanel
				className="nf-admin__tabs"
				tabs={ TABS }
				orientation="horizontal"
			>
				{ ( tab ) => <Placeholder title={ tab.title } /> }
			</TabPanel>
		</div>
	);
}
