import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	getBlockType,
	registerBlockType,
	unregisterBlockType,
} from '@wordpress/blocks';
import {
	BlockControls,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Notice,
	PanelBody,
	Placeholder,
	Spinner,
	ToolbarButton,
	ToolbarGroup,
} from '@wordpress/components';
import { RawHTML, useEffect, useRef, useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';
import FieldControl from '../editform/FieldControl';
import {
	blockMode,
	newBlockId,
	splitFields,
	valueOf,
	withValue,
} from './blockHelpers';
import './acf-blocks.css';

const forms = new Map();

/**
 * Field definitions of one block, fetched once per block type.
 *
 * @param {string} name Block name.
 * @return {Promise<Object[]>} Collections.
 */
function loadForm( name ) {
	if ( ! forms.has( name ) ) {
		forms.set(
			name,
			apiFetch( { path: `/nfields/v1/admin/blocks/${ name }/form` } )
				.then( ( res ) => res.collections ?? [] )
				.catch( ( error ) => {
					forms.delete( name );
					throw error;
				} )
		);
	}
	return forms.get( name );
}

/**
 * The block's fields as controls.
 *
 * @param {Object}                 props          Props.
 * @param {string}                 props.name     Block name.
 * @param {Object}                 props.data     Block data attribute.
 * @param {(data: Object) => void} props.onChange Called with the new data.
 * @param {string}                 props.idBase   Prefix for element ids.
 * @return {Element} The fields, or a notice.
 */
function Fields( { name, data, onChange, idBase } ) {
	const [ state, setState ] = useState( { loading: true } );
	useEffect( () => {
		let live = true;
		loadForm( name ).then(
			( collections ) =>
				live &&
				setState( { collections, ...splitFields( collections ) } ),
			() => live && setState( { failed: true } )
		);
		return () => {
			live = false;
		};
	}, [ name ] );

	if ( state.loading ) {
		return (
			<>
				<Spinner />
				<span className="screen-reader-text">
					{ __( 'Loading fields…', 'normalized-fields' ) }
				</span>
			</>
		);
	}
	if ( state.failed ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ __(
					'The block fields could not be loaded.',
					'normalized-fields'
				) }
			</Notice>
		);
	}
	if ( ! state.editable.length && ! state.skipped.length ) {
		return (
			<p>
				{ __(
					'No collection is placed on this block.',
					'normalized-fields'
				) }
			</p>
		);
	}
	return (
		<>
			{ state.editable.map( ( field ) => (
				<FieldControl
					key={ field.key }
					idBase={ idBase }
					field={ field }
					value={ valueOf( field, data ) }
					errors={ {} }
					path={ field.key }
					onChange={ ( next ) =>
						onChange( withValue( data, field, next ) )
					}
				/>
			) ) }
			{ state.skipped.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Series and Group fields cannot be edited in a block yet.',
						'normalized-fields'
					) }
				</Notice>
			) }
		</>
	);
}

/**
 * Server-rendered preview, refreshed shortly after the data stops changing.
 *
 * @param {Object} props            Props.
 * @param {string} props.name       Block name.
 * @param {Object} props.attributes Block attributes.
 * @return {Element} The preview.
 */
function Preview( { name, attributes } ) {
	const postId = useSelect(
		( select ) => select( 'core/editor' )?.getCurrentPostId?.() ?? 0,
		[]
	);
	const [ html, setHtml ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const seq = useRef( 0 );
	const body = JSON.stringify( attributes );
	useEffect( () => {
		const mine = ++seq.current;
		const timer = setTimeout( () => {
			apiFetch( {
				path: `/wp/v2/block-renderer/${ name }?context=edit`,
				method: 'POST',
				data: { attributes: JSON.parse( body ), post_id: postId },
			} ).then(
				( res ) => {
					if ( mine === seq.current ) {
						setFailed( false );
						setHtml( res.rendered ?? '' );
					}
				},
				() => mine === seq.current && setFailed( true )
			);
		}, 400 );
		return () => clearTimeout( timer );
	}, [ name, body, postId ] );

	if ( failed ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ __(
					'The preview could not be loaded.',
					'normalized-fields'
				) }
			</Notice>
		);
	}
	if ( null === html ) {
		return <Spinner />;
	}
	return (
		<div className="nfields-acf-block-preview">
			{ '' === html.trim() ? (
				<Placeholder
					label={ __( 'Empty block', 'normalized-fields' ) }
					instructions={ __(
						'Fill in the fields in the sidebar.',
						'normalized-fields'
					) }
				/>
			) : (
				<RawHTML>{ html }</RawHTML>
			) }
		</div>
	);
}

/**
 * Editor component of an ACF-style block: fields in the inspector, preview (or the fields) on the canvas.
 *
 * @param {Object}                       props               Props.
 * @param {string}                       props.name          Block name.
 * @param {string}                       props.clientId      Client id.
 * @param {Object}                       props.attributes    Attributes.
 * @param {(attributes: Object) => void} props.setAttributes Attribute setter.
 * @return {Element} The block.
 */
function Edit( { name, clientId, attributes, setAttributes } ) {
	const fallback = window.nfieldsAcfBlocks?.modes?.[ name ];
	const [ editing, setEditing ] = useState(
		'edit' === blockMode( attributes, fallback )
	);
	const mode = blockMode( attributes, fallback );
	const props = useBlockProps( { className: 'nfields-acf-block' } );

	useEffect( () => {
		if ( ! attributes.id || ! attributes.name ) {
			setAttributes( {
				name,
				id: attributes.id || newBlockId( clientId ),
			} );
		}
	}, [ name, clientId, attributes.id, attributes.name, setAttributes ] );

	const onChange = ( data ) => setAttributes( { data } );
	const idBase = `nfields-block-${ clientId }`;
	const showFields = 'edit' === mode || ( 'auto' === mode && editing );

	return (
		<div { ...props }>
			{ 'auto' === mode && (
				<BlockControls>
					<ToolbarGroup>
						<ToolbarButton
							onClick={ () => setEditing( ! editing ) }
							isPressed={ editing }
						>
							{ __( 'Edit fields', 'normalized-fields' ) }
						</ToolbarButton>
					</ToolbarGroup>
				</BlockControls>
			) }
			<InspectorControls>
				<PanelBody
					title={ __( 'Fields', 'normalized-fields' ) }
					initialOpen
				>
					<Fields
						name={ name }
						data={ attributes.data }
						onChange={ onChange }
						idBase={ idBase }
					/>
				</PanelBody>
			</InspectorControls>
			{ showFields ? (
				<Fields
					name={ name }
					data={ attributes.data }
					onChange={ onChange }
					idBase={ `${ idBase }-canvas` }
				/>
			) : (
				<Preview name={ name } attributes={ attributes } />
			) }
		</div>
	);
}

/**
 * Give every ACF-style block this editor component. The server registers the blocks and the editor receives only
 * their definitions, so a block nothing has registered in the editor yet is registered here (the server definition
 * fills in its title, icon and attributes, and the filter below adds `edit` and a null `save`); one that is already
 * registered is registered again with them.
 */
function install() {
	const names = Object.keys( window.nfieldsAcfBlocks?.modes ?? {} );
	for ( const name of names ) {
		const type = getBlockType( name );
		if ( type?.edit?.nfieldsAcf ) {
			continue;
		}
		if ( ! type ) {
			registerBlockType( name, {} );
			continue;
		}
		const { name: _unused, ...settings } = type;
		unregisterBlockType( name );
		registerBlockType( name, settings );
	}
}

/**
 * Registration filter: runs for blocks registered after this script loads, whatever the order.
 *
 * @param {Object} settings Block settings.
 * @param {string} name     Block name.
 * @return {Object} Settings with the NF editor component.
 */
function withEditor( settings, name ) {
	if (
		! window.nfieldsAcfBlocks?.modes?.[ name ] ||
		settings.edit?.nfieldsAcf
	) {
		return settings;
	}
	const component = ( props ) => <Edit { ...props } name={ name } />;
	component.nfieldsAcf = true;
	return { ...settings, edit: component, save: () => null };
}
addFilter( 'blocks.registerBlockType', 'nfields/acf-blocks', withEditor );

// Right away, not on DOMContentLoaded: the editor parses the post's content when the DOM is ready, and a block
// that is not registered by then shows as unsupported.
install();
