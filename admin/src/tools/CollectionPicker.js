import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl } from '@wordpress/components';
import { chosenKeys } from './schemaHelpers';

/**
 * The collections an export can include, loaded once per screen.
 *
 * @return {{collections: Array<{key:string,title:string,fields:number}>|null, failed: boolean}} State.
 */
export function useExportCollections() {
	const [ collections, setCollections ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	useEffect( () => {
		apiFetch( { path: '/nfields/v1/admin/tools/schema/collections' } )
			.then( ( r ) => setCollections( r.collections ?? [] ) )
			.catch( () => setFailed( true ) );
	}, [] );
	return { collections, failed };
}

/**
 * Tick the collections to export. Every collection starts ticked.
 *
 * @param {Object}                                         props
 * @param {Array<{key:string,title:string,fields:number}>} props.collections Collections offered.
 * @param {Object<string,boolean>}                         props.unticked    Keys unticked.
 * @param {(next: Object<string,boolean>) => void}         props.onChange    New unticked map.
 */
export default function CollectionPicker( {
	collections,
	unticked,
	onChange,
} ) {
	if ( ! collections || collections.length < 2 ) {
		return null;
	}
	const n = chosenKeys( collections, unticked ).length;
	return (
		<fieldset className="nfields-tools__pick">
			<legend className="nfields-tools__label">
				{ __( 'Collections', 'normalized-fields' ) }
			</legend>
			<div className="nfields-tools__pick-head">
				<span className="nfields-muted">
					{ sprintf(
						/* translators: 1: collections ticked, 2: collections on the site. */
						_n(
							'%1$d of %2$d collection',
							'%1$d of %2$d collections',
							collections.length,
							'normalized-fields'
						),
						n,
						collections.length
					) }
				</span>
				<Button
					variant="link"
					onClick={ () => onChange( {} ) }
					disabled={ n === collections.length }
					accessibleWhenDisabled
				>
					{ __( 'Select all', 'normalized-fields' ) }
				</Button>
				<Button
					variant="link"
					onClick={ () =>
						onChange(
							Object.fromEntries(
								collections.map( ( c ) => [ c.key, true ] )
							)
						)
					}
					disabled={ n === 0 }
					accessibleWhenDisabled
				>
					{ __( 'Select none', 'normalized-fields' ) }
				</Button>
			</div>
			<ul className="nfields-tools__pick-list">
				{ collections.map( ( c ) => (
					<li key={ c.key }>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ c.title || c.key }
							help={ sprintf(
								/* translators: 1: collection key, 2: number of fields. */
								_n(
									'%1$s · %2$d field',
									'%1$s · %2$d fields',
									c.fields,
									'normalized-fields'
								),
								c.key,
								c.fields
							) }
							checked={ ! unticked[ c.key ] }
							onChange={ ( on ) =>
								onChange( { ...unticked, [ c.key ]: ! on } )
							}
						/>
					</li>
				) ) }
			</ul>
		</fieldset>
	);
}
