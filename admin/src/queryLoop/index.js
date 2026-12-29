import { InspectorControls } from '@wordpress/block-editor';
import { registerBlockVariation } from '@wordpress/blocks';
import {
	Button,
	PanelBody,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useEffect, useRef, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import {
	CORE_SORTS,
	OPERATORS,
	buildNf,
	newCondition,
	parseNf,
	typeEntry,
	variationFor,
	withoutNf,
} from './queryLoopHelpers';
import './query-loop.css';

/*
 * Query Loop (core/query) for NF: one variation per post type that has filterable fields, and an inspector panel that
 * saves its settings as `query.nfields`. The server maps the attribute on the front end and in the editor preview, so both
 * return the same posts in the same order. Per-page and the pager stay core's own controls.
 */
const postTypes = window.nfieldsQueryLoop?.postTypes ?? [];

const OPERATOR_LABELS = {
	eq: __( 'is', 'normalized-fields' ),
	ne: __( 'is not', 'normalized-fields' ),
	lt: __( 'is less than', 'normalized-fields' ),
	lte: __( 'is at most', 'normalized-fields' ),
	gt: __( 'is greater than', 'normalized-fields' ),
	gte: __( 'is at least', 'normalized-fields' ),
	like: __( 'starts with', 'normalized-fields' ),
};

const CORE_SORT_LABELS = {
	date: __( 'Date', 'normalized-fields' ),
	modified: __( 'Last modified', 'normalized-fields' ),
	title: __( 'Title', 'normalized-fields' ),
	menu_order: __( 'Menu order', 'normalized-fields' ),
};

for ( const type of postTypes ) {
	const base = variationFor( type );
	registerBlockVariation( 'core/query', {
		name: base.name,
		title: sprintf(
			/* translators: %s: post type label, for example "Events". */
			__( '%s (NF filters)', 'normalized-fields' ),
			type.label
		),
		description: sprintf(
			/* translators: %s: post type label. */
			__(
				'List %s and filter or sort them by Normalized Fields values.',
				'normalized-fields'
			),
			type.label
		),
		icon: 'filter',
		scope: [ 'inserter' ],
		attributes: { namespace: base.namespace, query: base.query },
		isActive: ( blockAttributes ) =>
			blockAttributes?.namespace === base.namespace,
		innerBlocks: [
			[
				'core/post-template',
				{},
				[ [ 'core/post-title', { isLink: true } ] ],
			],
			[ 'core/query-pagination' ],
			[ 'core/query-no-results' ],
		],
	} );
}

/**
 * Inspector panel of one Query Loop block.
 *
 * @param {Object} props               Props.
 * @param {Object} props.type          Post type entry from the server.
 * @param {Object} props.query         The block's `query` attribute.
 * @param {Object} props.setAttributes Block setAttributes (a function taking an attributes object).
 * @return {Element} Panel.
 */
function NfPanel( { type, query, setAttributes } ) {
	const saved = parseNf( query?.nfields );
	// Rows still without a value live only here; they are saved once complete.
	const [ conditions, setConditions ] = useState( saved.conditions );
	const state = { ...saved, conditions };
	const fields = type.fields;
	const fieldOptions = fields.map( ( f ) => ( {
		value: f.name,
		label: f.label,
	} ) );
	const save = ( next, orderby, order ) => {
		setConditions( next );
		setAttributes( {
			query: {
				...query,
				nfields: buildNf( next, orderby, order ),
			},
		} );
	};
	const update = ( index, patch ) =>
		save(
			state.conditions.map( ( c, i ) =>
				i === index ? { ...c, ...patch } : c
			),
			state.orderby,
			state.order
		);
	const sortOptions = [
		{ value: '', label: __( 'Block default', 'normalized-fields' ) },
		...CORE_SORTS.map( ( s ) => ( {
			value: s,
			label: CORE_SORT_LABELS[ s ],
		} ) ),
		...fieldOptions,
	];

	return (
		<PanelBody
			title={ __( 'NF filters and sort', 'normalized-fields' ) }
			initialOpen
		>
			{ state.conditions.map( ( c, index ) => {
				const field = fields.find( ( f ) => f.name === c.field );
				const choices = Object.entries( field?.choices ?? {} );
				const n = index + 1;
				return (
					<fieldset
						key={ index }
						className="nfields-query-loop__condition"
					>
						<legend className="screen-reader-text">
							{ sprintf(
								/* translators: %d: filter number. */
								__( 'Filter %d', 'normalized-fields' ),
								n
							) }
						</legend>
						<SelectControl
							__nextHasNoMarginBottom
							label={ __( 'Field', 'normalized-fields' ) }
							value={ c.field }
							options={ fieldOptions }
							onChange={ ( v ) =>
								update( index, { field: v, value: '' } )
							}
						/>
						<SelectControl
							__nextHasNoMarginBottom
							label={ __( 'Condition', 'normalized-fields' ) }
							value={ c.op }
							options={ OPERATORS.map( ( op ) => ( {
								value: op,
								label: OPERATOR_LABELS[ op ],
							} ) ) }
							onChange={ ( v ) => update( index, { op: v } ) }
						/>
						{ choices.length > 0 &&
						[ 'eq', 'ne' ].includes( c.op ) ? (
							<SelectControl
								__nextHasNoMarginBottom
								label={ __( 'Value', 'normalized-fields' ) }
								value={ c.value }
								options={ [
									{ value: '', label: '' },
									...choices.map( ( [ value, label ] ) => ( {
										value,
										label,
									} ) ),
								] }
								onChange={ ( v ) =>
									update( index, { value: v } )
								}
							/>
						) : (
							<TextControl
								__nextHasNoMarginBottom
								label={ __( 'Value', 'normalized-fields' ) }
								value={ c.value }
								onChange={ ( v ) =>
									update( index, { value: v } )
								}
							/>
						) }
						<Button
							variant="link"
							isDestructive
							onClick={ () =>
								save(
									state.conditions.filter(
										( _, i ) => i !== index
									),
									state.orderby,
									state.order
								)
							}
						>
							{ sprintf(
								/* translators: %d: filter number. */
								__( 'Remove filter %d', 'normalized-fields' ),
								n
							) }
						</Button>
					</fieldset>
				);
			} ) }
			<Button
				variant="secondary"
				onClick={ () =>
					save(
						[
							...state.conditions,
							newCondition( fields[ 0 ].name ),
						],
						state.orderby,
						state.order
					)
				}
			>
				{ __( 'Add filter', 'normalized-fields' ) }
			</Button>
			<div className="nfields-query-loop__sort">
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Sort by', 'normalized-fields' ) }
					value={ state.orderby }
					options={ sortOptions }
					onChange={ ( v ) =>
						save( state.conditions, v, state.order )
					}
				/>
				{ state.orderby !== '' && (
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Sort order', 'normalized-fields' ) }
						value={ state.order }
						options={ [
							{
								value: 'asc',
								label: __( 'Ascending', 'normalized-fields' ),
							},
							{
								value: 'desc',
								label: __( 'Descending', 'normalized-fields' ),
							},
						] }
						onChange={ ( v ) =>
							save( state.conditions, state.orderby, v )
						}
					/>
				) }
			</div>
		</PanelBody>
	);
}

/**
 * The NF part of a Query Loop block's editor: drops the NF settings when the post type changes, and shows the panel
 * for post types with filterable fields.
 *
 * @param {Object}   props               Block edit props.
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Block setAttributes.
 * @return {?Element} Inspector panel.
 */
function NfQueryLoopControls( { attributes, setAttributes } ) {
	const postType = attributes?.query?.postType;
	const previous = useRef( postType );
	useEffect( () => {
		if ( previous.current === postType ) {
			return;
		}
		previous.current = postType;
		if ( attributes?.query?.nfields ) {
			setAttributes( { query: withoutNf( attributes.query ) } );
		}
	}, [ postType, attributes?.query, setAttributes ] );
	const type = typeEntry( postTypes, postType );
	if ( ! type ) {
		return null;
	}
	return (
		<InspectorControls>
			<NfPanel
				key={ type.name }
				type={ type }
				query={ attributes.query }
				setAttributes={ setAttributes }
			/>
		</InspectorControls>
	);
}

const withNfPanel = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		if ( props.name !== 'core/query' ) {
			return <BlockEdit { ...props } />;
		}
		return (
			<>
				<BlockEdit { ...props } />
				<NfQueryLoopControls
					attributes={ props.attributes }
					setAttributes={ props.setAttributes }
				/>
			</>
		);
	},
	'withNfQueryLoopPanel'
);

addFilter( 'editor.BlockEdit', 'nfields/query-loop-panel', withNfPanel );
