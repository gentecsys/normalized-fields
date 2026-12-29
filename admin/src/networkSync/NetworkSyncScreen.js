import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Notice,
	RadioControl,
	Spinner,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import {
	KINDS,
	canSend,
	describeReport,
	itemsOfKind,
	selectionFrom,
	summarize,
} from './syncHelpers';

const BASE = '/nfields/v1/admin/network-sync';

function Badge( { tone, children } ) {
	return (
		<span className={ `nfields-badge nfields-badge--${ tone }` }>
			{ children }
		</span>
	);
}

function toggled( set, value, on ) {
	const next = new Set( set );
	if ( on ) {
		next.add( value );
	} else {
		next.delete( value );
	}
	return next;
}

export default function NetworkSyncScreen() {
	const [ overview, setOverview ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ actionError, setActionError ] = useState( '' );
	const [ chosen, setChosen ] = useState( new Set() );
	const [ sites, setSites ] = useState( new Set() );
	const [ conflict, setConflict ] = useState( 'skip' );
	const [ busy, setBusy ] = useState( '' );
	const [ outcome, setOutcome ] = useState( null );

	useEffect( () => {
		apiFetch( { path: BASE } )
			.then( setOverview )
			.catch( ( e ) =>
				setLoadError(
					e?.message ||
						__( 'Could not load the network.', 'normalized-fields' )
				)
			);
	}, [] );

	if ( loadError ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ loadError }
			</Notice>
		);
	}
	if ( ! overview ) {
		return <Spinner />;
	}

	const ready = overview.sites.filter( ( site ) => site.current );
	const siteIds = [ ...sites ];

	const send = ( action ) => {
		setBusy( action );
		setOutcome( null );
		setActionError( '' );
		apiFetch( {
			path: `${ BASE }/${ action }`,
			method: 'POST',
			data: {
				selection: selectionFrom( chosen ),
				sites: siteIds,
				on_conflict: conflict,
			},
		} )
			.then( ( data ) => {
				const text = summarize( data.reports, action === 'preview' );
				setOutcome( {
					dryRun: action === 'preview',
					reports: data.reports,
					text,
				} );
				speak( text );
			} )
			.catch( ( e ) =>
				setActionError(
					e?.message ||
						__( 'The request failed.', 'normalized-fields' )
				)
			)
			.finally( () => setBusy( '' ) );
	};

	const siteName = ( id ) => {
		const site = overview.sites.find( ( s ) => s.id === id );
		return (
			site?.name ||
			sprintf(
				/* translators: %d: site id. */
				__( 'Site %d', 'normalized-fields' ),
				id
			)
		);
	};

	return (
		<div className="nfields-network-sync">
			<p>
				{ sprintf(
					/* translators: %s: site name. */
					__(
						'Pushes post types, taxonomies and options pages stored on %s to other sites. Nothing is written until you push; preview shows what would change on each site.',
						'normalized-fields'
					),
					overview.source.name || overview.source.url
				) }
			</p>
			{ actionError && (
				<Notice status="error" onRemove={ () => setActionError( '' ) }>
					{ actionError }
				</Notice>
			) }
			<div className="nfields-card nfields-tools__panel">
				<h2 className="nfields-settings__title">
					{ __( 'What to push', 'normalized-fields' ) }
				</h2>
				{ overview.items.length === 0 && (
					<p className="nfields-muted">
						{ __(
							'This site has no stored post types, taxonomies or options pages.',
							'normalized-fields'
						) }
					</p>
				) }
				{ KINDS.map( ( [ kind, title ] ) => {
					const items = itemsOfKind( overview.items, kind );
					if ( items.length === 0 ) {
						return null;
					}
					return (
						<fieldset
							key={ kind }
							className="nfields-network-sync__group"
						>
							<legend>{ title }</legend>
							{ items.map( ( item ) => (
								<CheckboxControl
									key={ item.key }
									__nextHasNoMarginBottom
									label={ `${ item.label } (${ item.key })` }
									checked={ chosen.has(
										`${ kind }:${ item.key }`
									) }
									onChange={ ( on ) =>
										setChosen(
											toggled(
												chosen,
												`${ kind }:${ item.key }`,
												on
											)
										)
									}
								/>
							) ) }
						</fieldset>
					);
				} ) }
			</div>
			<div className="nfields-card nfields-tools__panel">
				<h2 className="nfields-settings__title">
					{ __( 'Where to push', 'normalized-fields' ) }
				</h2>
				{ overview.sites.length === 0 && (
					<p className="nfields-muted">
						{ __(
							'There is no other site in this network.',
							'normalized-fields'
						) }
					</p>
				) }
				<fieldset className="nfields-network-sync__group">
					<legend className="screen-reader-text">
						{ __( 'Sites', 'normalized-fields' ) }
					</legend>
					{ overview.sites.map( ( site ) => (
						<CheckboxControl
							key={ site.id }
							__nextHasNoMarginBottom
							label={ `${ site.name || site.url } (${ site.url })` }
							help={
								site.current
									? undefined
									: __(
											'The NF database on this site needs an update first.',
											'normalized-fields'
										)
							}
							disabled={ ! site.current }
							checked={ sites.has( site.id ) }
							onChange={ ( on ) =>
								setSites( toggled( sites, site.id, on ) )
							}
						/>
					) ) }
				</fieldset>
				{ ready.length > 1 && (
					<Button
						variant="tertiary"
						onClick={ () =>
							setSites( new Set( ready.map( ( s ) => s.id ) ) )
						}
					>
						{ __( 'Choose all ready sites', 'normalized-fields' ) }
					</Button>
				) }
				<RadioControl
					label={ __(
						'If a site already has an item',
						'normalized-fields'
					) }
					selected={ conflict }
					options={ [
						{
							label: __(
								'Keep the site’s copy',
								'normalized-fields'
							),
							value: 'skip',
						},
						{
							label: __(
								'Replace it with this site’s copy',
								'normalized-fields'
							),
							value: 'replace',
						},
					] }
					onChange={ setConflict }
				/>
				<div className="nfields-tools__actions">
					<Button
						variant="secondary"
						isBusy={ busy === 'preview' }
						disabled={ !! busy || ! canSend( chosen, siteIds ) }
						accessibleWhenDisabled
						onClick={ () => send( 'preview' ) }
					>
						{ __( 'Preview', 'normalized-fields' ) }
					</Button>
					<Button
						variant="primary"
						isBusy={ busy === 'push' }
						disabled={ !! busy || ! canSend( chosen, siteIds ) }
						accessibleWhenDisabled
						onClick={ () => send( 'push' ) }
					>
						{ __( 'Push', 'normalized-fields' ) }
					</Button>
				</div>
			</div>
			{ outcome && (
				<div className="nfields-card nfields-tools__panel">
					<h2 className="nfields-settings__title">
						{ outcome.text }
					</h2>
					<ul className="nfields-network-sync__reports">
						{ outcome.reports.map( ( report ) => {
							const view = describeReport( report );
							return (
								<li key={ report.site }>
									<strong>{ siteName( report.site ) }</strong>{ ' ' }
									<Badge tone={ view.tone }>
										{ view.label }
									</Badge>
									{ view.details.length > 0 && (
										<ul>
											{ view.details.map( ( line, i ) => (
												<li key={ i }>{ line }</li>
											) ) }
										</ul>
									) }
								</li>
							);
						} ) }
					</ul>
				</div>
			) }
		</div>
	);
}
