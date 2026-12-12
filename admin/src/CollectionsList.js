import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Notice, Spinner } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

function sourceLabel( source ) {
	switch ( source ) {
		case 'database':
			return __( 'Database', 'normalized-fields' );
		case 'json':
			return __( 'JSON file', 'normalized-fields' );
		case 'php':
			return __( 'PHP code', 'normalized-fields' );
		case 'code':
			return __( 'Registered', 'normalized-fields' );
		default:
			return source;
	}
}

export default function CollectionsList() {
	const [ state, setState ] = useState( { status: 'loading', items: [] } );

	useEffect( () => {
		let live = true;
		apiFetch( { path: '/nf/v1/admin/collections' } )
			.then( ( res ) => {
				if ( live ) {
					setState( { status: 'ready', items: res.collections } );
				}
			} )
			.catch( () => {
				if ( live ) {
					setState( { status: 'error', items: [] } );
				}
			} );
		return () => {
			live = false;
		};
	}, [] );

	if ( state.status === 'loading' ) {
		return (
			<section className="nf-admin__panel">
				<Spinner />
				<span className="screen-reader-text" role="status">
					{ __( 'Loading collections…', 'normalized-fields' ) }
				</span>
			</section>
		);
	}
	if ( state.status === 'error' ) {
		return (
			<section className="nf-admin__panel">
				<Notice status="error" isDismissible={ false }>
					{ __(
						'The collections could not be loaded.',
						'normalized-fields'
					) }
				</Notice>
			</section>
		);
	}
	if ( state.items.length === 0 ) {
		return (
			<section className="nf-admin__panel">
				<p>{ __( 'No collections yet.', 'normalized-fields' ) }</p>
			</section>
		);
	}
	return (
		<section className="nf-admin__panel">
			<table className="wp-list-table widefat striped">
				<caption className="screen-reader-text">
					{ __( 'Collections', 'normalized-fields' ) }
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Title', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Key', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Fields', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Location', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Source', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Values held by', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Status', 'normalized-fields' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ state.items.map( ( c ) => (
						<tr key={ c.key }>
							<th scope="row">{ c.title }</th>
							<td>
								<code>{ c.key }</code>
							</td>
							<td>
								{ sprintf(
									/* translators: %d: number of fields */
									_n(
										'%d field',
										'%d fields',
										c.field_count,
										'normalized-fields'
									),
									c.field_count
								) }
							</td>
							<td>
								{ c.location.length
									? c.location.join( '; ' )
									: __( 'None', 'normalized-fields' ) }
							</td>
							<td>{ sourceLabel( c.source ) }</td>
							<td>
								{ c.owner === 'acf'
									? __( 'ACF', 'normalized-fields' )
									: __(
											'Normalized Fields',
											'normalized-fields'
										) }
							</td>
							<td>
								{ c.active
									? __( 'Active', 'normalized-fields' )
									: __( 'Inactive', 'normalized-fields' ) }
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</section>
	);
}
