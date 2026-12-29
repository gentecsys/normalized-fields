import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	CheckboxControl,
	ComboboxControl,
	TextControl,
} from '@wordpress/components';
import {
	canAdd,
	fromIds,
	linkKind,
	linkKinds,
	linkValue,
	mapValue,
	mediaLimitError,
	moveId,
	searchPath,
	startIds,
	switchLinkKind,
	toIds,
	toOption,
} from './controlHelpers';
import { isLocked } from './formHelpers';

/**
 * Selected IDs as a list, whatever the field holds.
 *
 * @param {Object}  field Field definition.
 * @param {unknown} value Current value.
 * @return {number[]} IDs.
 */
const idsOf = ( field, value ) => toIds( startIds( field, value ) );

/**
 * Hook: labels (and thumbnails for media) of the selected IDs, by ID.
 *
 * @param {Object}   field Field definition.
 * @param {number[]} ids   Selected IDs.
 * @param {string}   base  REST base of the taxonomy.
 * @return {Object} `{ [id]: { label, url } }`.
 */
function useLabels( field, ids, base ) {
	const [ labels, setLabels ] = useState( {} );
	const key = ids.join( ',' );
	useEffect( () => {
		const missing = ids.filter( ( id ) => ! labels[ id ] );
		if ( ! missing.length ) {
			return;
		}
		const include = `include=${ missing.join( ',' ) }&per_page=${ missing.length }`;
		let path;
		if ( [ 'image', 'file', 'gallery' ].includes( field.type ) ) {
			path = `/wp/v2/media?${ include }&_fields=id,title,source_url,mime_type,media_details`;
		} else if ( field.type === 'user' ) {
			path = `/wp/v2/users?${ include }&context=view`;
		} else if ( field.type === 'taxonomy' ) {
			path = `/wp/v2/${ base || 'categories' }?${ include }`;
		} else {
			path = `/wp/v2/search?type=post&${ include }`;
		}
		let live = true;
		apiFetch( { path } )
			.then( ( items ) => {
				if ( ! live || ! Array.isArray( items ) ) {
					return;
				}
				const next = {};
				for ( const item of items ) {
					const option = toOption( item );
					if ( option ) {
						next[ option.value ] = {
							label: option.label,
							url:
								item.media_details?.sizes?.thumbnail
									?.source_url ?? item.source_url,
							image: String( item.mime_type ?? '' ).startsWith(
								'image/'
							),
						};
					}
				}
				setLabels( ( old ) => ( { ...old, ...next } ) );
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
		// `labels` is read to skip IDs already fetched; the key covers the selection.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ key, base, field.type ] );
	return labels;
}

/**
 * The list of selected items with move and remove buttons.
 *
 * @param {Object}                   props          Props.
 * @param {number[]}                 props.ids      Selected IDs.
 * @param {Object}                   props.labels   Labels by ID.
 * @param {boolean}                  props.list     Whether the order matters (more than one value allowed).
 * @param {(value: unknown) => void} props.onChange Called with the new IDs.
 * @return {Element|null} The list.
 */
function Selected( { ids, labels, list, onChange } ) {
	if ( ! ids.length ) {
		return null;
	}
	return (
		// Not ul and li: Appearance > Menus counts every li inside a menu as a menu item.
		<div className="nfields-picked" role="list">
			{ ids.map( ( id, i ) => {
				const item = labels[ id ];
				const name = item?.label || `#${ id }`;
				return (
					<div
						key={ id }
						className="nfields-picked__item"
						role="listitem"
					>
						{ item?.image && item.url && (
							<img
								src={ item.url }
								alt=""
								width="40"
								height="40"
							/>
						) }
						<span className="nfields-picked__label">{ name }</span>
						{ list && (
							<>
								<Button
									size="small"
									icon="arrow-up-alt2"
									label={ sprintf(
										/* translators: %s: item name. */
										__( 'Move %s up', 'normalized-fields' ),
										name
									) }
									disabled={ i === 0 }
									accessibleWhenDisabled
									onClick={ () =>
										onChange( moveId( ids, i, -1 ) )
									}
								/>
								<Button
									size="small"
									icon="arrow-down-alt2"
									label={ sprintf(
										/* translators: %s: item name. */
										__(
											'Move %s down',
											'normalized-fields'
										),
										name
									) }
									disabled={ i === ids.length - 1 }
									accessibleWhenDisabled
									onClick={ () =>
										onChange( moveId( ids, i, 1 ) )
									}
								/>
							</>
						) }
						<Button
							size="small"
							isDestructive
							variant="tertiary"
							onClick={ () =>
								onChange( ids.filter( ( x ) => x !== id ) )
							}
						>
							{ __( 'Remove', 'normalized-fields' ) }
							<span className="screen-reader-text">
								{ ' ' + name }
							</span>
						</Button>
					</div>
				);
			} ) }
		</div>
	);
}

/**
 * Button text for adding media.
 *
 * @param {string} type Field type.
 * @return {string} Label.
 */
function addLabel( type ) {
	if ( type === 'gallery' ) {
		return __( 'Add images', 'normalized-fields' );
	}
	return type === 'image'
		? __( 'Select image', 'normalized-fields' )
		: __( 'Select file', 'normalized-fields' );
}

/**
 * Image, file and gallery: pick from the media library.
 *
 * @param {Object}                   props             Props.
 * @param {Object}                   props.field       Field definition.
 * @param {unknown}                  props.value       Current value.
 * @param {(value: unknown) => void} props.onChange    Called with the new value.
 * @param {string}                   props.label       Label.
 * @param {string}                   props.help        Help text.
 * @param {string}                   props.describedBy Id of the error text.
 * @return {Element} The control.
 */
export function MediaControl( {
	field,
	value,
	onChange,
	label,
	help,
	describedBy,
} ) {
	const ids = idsOf( field, value );
	const labels = useLabels( field, ids, '' );
	const list = field.type === 'gallery';
	const [ limitErrors, setLimitErrors ] = useState( [] );
	const open = () => {
		setLimitErrors( [] );
		const media = window.wp?.media;
		if ( ! media ) {
			return;
		}
		const library = {};
		if ( field.type === 'image' || field.type === 'gallery' ) {
			library.type = 'image';
		}
		const frame = media( {
			title:
				{
					gallery: __( 'Select images', 'normalized-fields' ),
					image: __( 'Select an image', 'normalized-fields' ),
				}[ field.type ] ?? __( 'Select a file', 'normalized-fields' ),
			multiple: list ? 'add' : false,
			library,
		} );
		frame.on( 'select', () => {
			const problems = [];
			const picked = [];
			frame
				.state()
				.get( 'selection' )
				.forEach( ( a ) => {
					const problem = mediaLimitError( field, a.toJSON() );
					if ( problem ) {
						problems.push( problem );
					} else {
						picked.push( a.id );
					}
				} );
			setLimitErrors( problems );
			if ( ! picked.length ) {
				return;
			}
			onChange(
				fromIds( field, list ? toIds( [ ...ids, ...picked ] ) : picked )
			);
		} );
		frame.open();
	};
	return (
		<fieldset
			className="nfields-edit-field__set"
			aria-describedby={ describedBy }
		>
			<legend className="nfields-edit-field__label">{ label }</legend>
			<Selected
				ids={ ids }
				labels={ labels }
				list={ list }
				onChange={ ( next ) => onChange( fromIds( field, next ) ) }
			/>
			{ canAdd( field, ids ) && (
				<Button variant="secondary" onClick={ open }>
					{ addLabel( field.type ) }
				</Button>
			) }
			{ limitErrors.length > 0 && (
				<div role="alert">
					{ limitErrors.map( ( text ) => (
						<p key={ text } className="nfields-edit-field__error">
							{ text }
						</p>
					) ) }
				</div>
			) }
			{ help && <p className="description">{ help }</p> }
		</fieldset>
	);
}

/**
 * Post object, page link, relationship, user and taxonomy: search and pick.
 *
 * @param {Object}                   props             Props.
 * @param {Object}                   props.field       Field definition.
 * @param {unknown}                  props.value       Current value.
 * @param {(value: unknown) => void} props.onChange    Called with the new value.
 * @param {string}                   props.label       Label.
 * @param {string}                   props.help        Help text.
 * @param {string}                   props.id          Element id.
 * @param {string}                   props.describedBy Id of the error text.
 * @return {Element} The control.
 */
export function RelationControl( {
	field,
	value,
	onChange,
	label,
	help,
	id,
	describedBy,
} ) {
	const ids = idsOf( field, value );
	const [ base, setBase ] = useState( '' );
	const [ options, setOptions ] = useState( [] );
	const labels = useLabels( field, ids, base );
	const list = Array.isArray( startIds( field, value ) );
	const seq = useRef( 0 );

	useEffect( () => {
		if ( field.type !== 'taxonomy' ) {
			return;
		}
		const tax = [].concat( field.taxonomy || 'category' )[ 0 ];
		apiFetch( {
			path: `/wp/v2/taxonomies/${ encodeURIComponent( tax ) }`,
		} )
			.then( ( t ) => setBase( t.rest_base || '' ) )
			.catch( () => {} );
	}, [ field.type, field.taxonomy ] );

	const search = ( term ) => {
		const mine = ++seq.current;
		apiFetch( { path: searchPath( field, term, base ) } )
			.then( ( items ) => {
				if ( mine === seq.current && Array.isArray( items ) ) {
					setOptions(
						items
							.map( toOption )
							.filter( ( o ) => o && ! ids.includes( o.value ) )
					);
				}
			} )
			.catch( () => {} );
	};
	useEffect( () => {
		search( '' );
		// Reload the first page when the taxonomy base arrives or the selection changes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ base, ids.join( ',' ) ] );

	return (
		<div
			className="nfields-edit-field__relation"
			aria-describedby={ describedBy }
		>
			<Selected
				ids={ ids }
				labels={ labels }
				list={ list }
				onChange={ ( next ) => onChange( fromIds( field, next ) ) }
			/>
			{ canAdd( field, ids ) && (
				<ComboboxControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					id={ id }
					label={ label }
					help={ help }
					value={ null }
					options={ options.map( ( o ) => ( {
						value: o.value,
						label: o.label,
					} ) ) }
					onFilterValueChange={ search }
					onChange={ ( picked ) => {
						const n = Number.parseInt( picked, 10 );
						if ( n > 0 ) {
							onChange( fromIds( field, [ ...ids, n ] ) );
						}
					} }
				/>
			) }
			{ ! canAdd( field, ids ) && (
				<>
					<span className="nfields-edit-field__label">{ label }</span>
					{ help && <p className="description">{ help }</p> }
				</>
			) }
		</div>
	);
}

/**
 * Internal link: search a post and pick it; the link stores the post ID.
 *
 * @param {Object}               props        Props.
 * @param {Object}               props.field  Link field definition (`post_type` limits the search).
 * @param {number}               props.postId Picked post ID, or 0.
 * @param {(id: number) => void} props.onPick Called with the post ID, or 0 when removed.
 * @param {string}               props.id     Element id.
 * @return {Element} The control.
 */
function InternalPicker( { field, postId, onPick, id } ) {
	const search = { type: 'post_object', post_type: field.post_type };
	const ids = postId > 0 ? [ postId ] : [];
	const labels = useLabels( search, ids, '' );
	const [ options, setOptions ] = useState( [] );
	const seq = useRef( 0 );
	const find = ( term ) => {
		const mine = ++seq.current;
		apiFetch( { path: searchPath( search, term, '' ) } )
			.then( ( items ) => {
				if ( mine === seq.current && Array.isArray( items ) ) {
					setOptions( items.map( toOption ).filter( Boolean ) );
				}
			} )
			.catch( () => {} );
	};
	useEffect( () => {
		find( '' );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	return (
		<>
			{ postId > 0 && (
				<p className="nfields-edit-field__selected">
					<strong>
						{ labels[ postId ]?.label || `#${ postId }` }
					</strong>{ ' ' }
					<Button
						variant="link"
						isDestructive
						onClick={ () => onPick( 0 ) }
					>
						{ __( 'Remove', 'normalized-fields' ) }
					</Button>
				</p>
			) }
			<ComboboxControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				id={ id }
				label={ __( 'Page or post', 'normalized-fields' ) }
				value={ null }
				options={ options.map( ( o ) => ( {
					value: o.value,
					label: o.label,
				} ) ) }
				onFilterValueChange={ find }
				onChange={ ( picked ) => {
					const n = Number.parseInt( picked, 10 );
					if ( n > 0 ) {
						onPick( n );
					}
				} }
			/>
		</>
	);
}

/**
 * Link: an Internal / External switch (when the field allows both), then a post search or a URL, plus the
 * link text and "open in a new tab".
 *
 * @param {Object}                   props             Props.
 * @param {Object}                   props.field       Field definition.
 * @param {unknown}                  props.value       Current value.
 * @param {(value: unknown) => void} props.onChange    Called with the new value.
 * @param {string}                   props.label       Label.
 * @param {string}                   props.help        Help text.
 * @param {string}                   props.id          Element id.
 * @param {string}                   props.describedBy Id of the error text.
 * @return {Element} The control.
 */
export function LinkControl( {
	field,
	value,
	onChange,
	label,
	help,
	id,
	describedBy,
} ) {
	const link = linkValue( value );
	const kinds = linkKinds( field );
	// The kind the editor clicked: an internal link with no post yet is blank, so the value cannot hold it.
	const [ picked, setPicked ] = useState( '' );
	const kind = linkKind( field, link, picked );
	const set = ( part ) => onChange( { ...link, type: kind, ...part } );
	const names = {
		internal: __( 'Internal', 'normalized-fields' ),
		external: __( 'External', 'normalized-fields' ),
	};
	return (
		<fieldset
			className="nfields-edit-field__set nfields-edit-field__set--parts"
			aria-describedby={ describedBy }
		>
			<legend className="nfields-edit-field__label">{ label }</legend>
			{ kinds.length > 1 && (
				<div
					className="nfields-link-kind"
					role="group"
					aria-label={ __( 'Link type', 'normalized-fields' ) }
				>
					{ kinds.map( ( k ) => (
						<Button
							key={ k }
							variant={ k === kind ? 'primary' : 'secondary' }
							aria-pressed={ k === kind }
							onClick={ () => {
								if ( k !== kind ) {
									setPicked( k );
									onChange( switchLinkKind( link, k ) );
								}
							} }
						>
							{ names[ k ] }
						</Button>
					) ) }
				</div>
			) }
			{ kind === 'internal' ? (
				<InternalPicker
					field={ field }
					postId={ link.post_id }
					id={ `${ id }-post` }
					onPick={ ( postId ) =>
						set( { post_id: postId, url: '', type: 'internal' } )
					}
				/>
			) : (
				<TextControl
					__nextHasNoMarginBottom
					id={ `${ id }-url` }
					label={ __( 'URL', 'normalized-fields' ) }
					type="url"
					value={ link.url }
					onChange={ ( url ) => set( { url, post_id: 0 } ) }
				/>
			) }
			<TextControl
				__nextHasNoMarginBottom
				id={ `${ id }-title` }
				label={ __( 'Link text', 'normalized-fields' ) }
				value={ link.title }
				onChange={ ( title ) => set( { title } ) }
			/>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __( 'Open in a new tab', 'normalized-fields' ) }
				checked={ link.target === '_blank' }
				onChange={ ( on ) => set( { target: on ? '_blank' : '' } ) }
			/>
			{ help && <p className="description">{ help }</p> }
		</fieldset>
	);
}

/**
 * Google Map: address and coordinates as plain inputs (no map script is loaded).
 *
 * @param {Object}                   props             Props.
 * @param {unknown}                  props.value       Current value.
 * @param {(value: unknown) => void} props.onChange    Called with the new value.
 * @param {string}                   props.label       Label.
 * @param {string}                   props.help        Help text.
 * @param {string}                   props.id          Element id.
 * @param {string}                   props.describedBy Id of the error text.
 * @return {Element} The control.
 */
export function MapControl( {
	value,
	onChange,
	label,
	help,
	id,
	describedBy,
} ) {
	const map = mapValue( value );
	const set = ( part ) => onChange( { ...map, ...part } );
	return (
		<fieldset
			className="nfields-edit-field__set nfields-edit-field__set--parts"
			aria-describedby={ describedBy }
		>
			<legend className="nfields-edit-field__label">{ label }</legend>
			<TextControl
				__nextHasNoMarginBottom
				id={ `${ id }-address` }
				label={ __( 'Address', 'normalized-fields' ) }
				value={ map.address }
				onChange={ ( address ) => set( { address } ) }
			/>
			<div className="nfields-edit-field__row">
				<TextControl
					__nextHasNoMarginBottom
					id={ `${ id }-lat` }
					label={ __( 'Latitude', 'normalized-fields' ) }
					inputMode="decimal"
					value={ map.lat }
					onChange={ ( lat ) => set( { lat } ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					id={ `${ id }-lng` }
					label={ __( 'Longitude', 'normalized-fields' ) }
					inputMode="decimal"
					value={ map.lng }
					onChange={ ( lng ) => set( { lng } ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					id={ `${ id }-zoom` }
					label={ __( 'Zoom', 'normalized-fields' ) }
					inputMode="numeric"
					value={ map.zoom }
					onChange={ ( zoom ) => set( { zoom } ) }
				/>
			</div>
			{ help && <p className="description">{ help }</p> }
		</fieldset>
	);
}

/**
 * Rich text: the classic editor (TinyMCE and quicktags) from `wp.editor`, falling back to a plain textarea.
 *
 * @param {Object}                   props             Props.
 * @param {Object}                   props.field       Field definition.
 * @param {unknown}                  props.value       Current value.
 * @param {(value: unknown) => void} props.onChange    Called with the new HTML.
 * @param {string}                   props.label       Label.
 * @param {string}                   props.help        Help text.
 * @param {string}                   props.id          Element id.
 * @param {string}                   props.describedBy Id of the error text.
 * @return {Element} The control.
 */
export function RichTextControl( {
	field,
	value,
	onChange,
	label,
	help,
	id: currentId,
	describedBy,
} ) {
	// Keep the first id: a row's id holds its position and changes when the row moves, and WordPress finds the editor and
	// its textarea by id. The row's own key in the id keeps it unique.
	const [ id ] = useState( currentId );
	const ref = useRef( null );
	const change = useRef( onChange );
	change.current = onChange;
	const text = String( value ?? '' );
	const tabs = field.tabs ?? 'all';

	useEffect( () => {
		const editor = window.wp?.editor;
		const node = ref.current;
		if ( ! editor?.initialize || ! node ) {
			return;
		}
		const start = () =>
			editor.initialize( id, {
				tinymce: tabs !== 'text' && {
					readonly: isLocked( field ) ? 1 : 0,
					toolbar1:
						'bold,italic,underline,bullist,numlist,link,unlink,undo,redo',
					setup: ( ed ) => {
						ed.on( 'change keyup input undo redo', () => {
							ed.save();
							change.current( ed.getContent() );
						} );
						ed.on( 'init', () =>
							ed.iframeElement?.addEventListener( 'load', () =>
								restart( ed )
							)
						);
					},
				},
				quicktags: tabs !== 'visual',
				mediaButtons:
					Number( field.media_upload ) !== 0 && ! isLocked( field ),
			} );
		// Moving the control in the page (a menu item or a row reordered) reloads the editor's iframe empty: build the
		// editor again from the text kept in the textarea.
		const restart = ( ed ) => {
			if (
				ed.removed ||
				ed.iframeElement?.contentDocument?.body?.id === 'tinymce'
			) {
				return;
			}
			const kept = node.value;
			editor.remove( id );
			node.value = kept;
			start();
		};
		start();
		const sync = () => change.current( node.value );
		node.addEventListener( 'input', sync );
		return () => {
			node.removeEventListener( 'input', sync );
			editor.remove?.( id );
		};
		// The editor is created once per control.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ id ] );

	return (
		<div className="nfields-edit-field__rich">
			<label className="nfields-edit-field__label" htmlFor={ id }>
				{ label }
			</label>
			<textarea
				ref={ ref }
				id={ id }
				className="nfields-edit-field__textarea"
				rows={ 8 }
				defaultValue={ text }
				aria-describedby={ describedBy }
				onChange={ ( e ) => onChange( e.target.value ) }
			/>
			{ help && <p className="description">{ help }</p> }
		</div>
	);
}
