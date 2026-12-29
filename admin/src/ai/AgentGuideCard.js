import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl } from '@wordpress/components';
import { notify } from '../toasts/store';

const PATH = '/nfields/v1/admin/ai/guide';

/**
 * Copy text. Browsers offer the clipboard API only on https pages, so a plain http site falls back to a hidden text area.
 *
 * @param {string} text Text to copy.
 * @return {Promise<boolean>} Whether the text was copied.
 */
async function copyText( text ) {
	try {
		if ( window.navigator.clipboard?.writeText ) {
			await window.navigator.clipboard.writeText( text );
			return true;
		}
	} catch {
		// Fall through to the text area.
	}
	const area = document.createElement( 'textarea' );
	area.value = text;
	area.setAttribute( 'readonly', '' );
	area.style.position = 'fixed';
	area.style.opacity = '0';
	document.body.appendChild( area );
	area.select();
	let copied = false;
	try {
		copied = document.execCommand( 'copy' );
	} catch {
		copied = false;
	}
	area.remove();
	return copied;
}

/**
 * The Agent guide group of the AI card: a Markdown guide that people give to their AI agents so the agents can discover NF's abilities. The guide is built on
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
		if ( await copyText( guide.markdown ) ) {
			notify( 'success', __( 'Guide copied.', 'normalized-fields' ) );
			return;
		}
		notify(
			'error',
			__(
				'This browser did not allow copying here. Use Download .md instead.',
				'normalized-fields'
			)
		);
	};

	return (
		<div className="nfields-settings__group">
			<h3 className="nfields-settings__sub">
				{ __( 'Agent guide', 'normalized-fields' ) }
			</h3>
			<p className="nfields-muted">
				{ __(
					'A Markdown file that tells an AI agent which NF abilities this site offers and how to call them. It holds no secrets and no field values.',
					'normalized-fields'
				) }
			</p>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					"Include this site's collections and field names",
					'normalized-fields'
				) }
				checked={ withNames }
				onChange={ setWithNames }
			/>
			<div className="nfields-settings__actions">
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
