import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl } from '@wordpress/components';
import { notify } from '../toasts/store';

const PATH = '/nf/v1/admin/ai/guide';

/**
 * A Markdown guide that people give to their AI agents so the agents can discover NF's abilities. The guide is built on
 * the server from the registered abilities. Collection and field names are left out unless the box is ticked.
 */
export default function AgentGuideCard() {
	const [ withNames, setWithNames ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	const load = async () => {
		setBusy( true );
		try {
			return await apiFetch( {
				path: `${ PATH }?collections=${ withNames ? 'true' : 'false' }`,
			} );
		} catch {
			notify(
				'error',
				__( 'The guide could not be loaded.', 'normalized-fields' )
			);
			return null;
		} finally {
			setBusy( false );
		}
	};

	const download = async () => {
		const guide = await load();
		if ( ! guide ) {
			return;
		}
		const url = URL.createObjectURL(
			new Blob( [ guide.markdown ], { type: 'text/markdown' } )
		);
		const link = document.createElement( 'a' );
		link.href = url;
		link.download = guide.filename;
		link.click();
		URL.revokeObjectURL( url );
	};

	const copy = async () => {
		const guide = await load();
		if ( ! guide ) {
			return;
		}
		try {
			await window.navigator.clipboard.writeText( guide.markdown );
			notify( 'success', __( 'Guide copied.', 'normalized-fields' ) );
		} catch {
			notify(
				'error',
				__( 'The guide could not be copied.', 'normalized-fields' )
			);
		}
	};

	return (
		<div className="nf-card nf-settings">
			<h2 className="nf-settings__title">
				{ __( 'Agent guide', 'normalized-fields' ) }
			</h2>
			<p className="nf-muted">
				{ __(
					'A Markdown file that tells an AI agent which NF abilities this site offers and how to call them. It holds no secrets and no field values.',
					'normalized-fields'
				) }
			</p>
			<CheckboxControl
				label={ __(
					"Include this site's collections and field names",
					'normalized-fields'
				) }
				checked={ withNames }
				onChange={ setWithNames }
			/>
			<div className="nf-settings__actions">
				<Button
					variant="primary"
					onClick={ download }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Download .md', 'normalized-fields' ) }
				</Button>{ ' ' }
				<Button
					variant="secondary"
					onClick={ copy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Copy', 'normalized-fields' ) }
				</Button>
			</div>
		</div>
	);
}
