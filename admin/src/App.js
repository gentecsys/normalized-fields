import {
	createPortal,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Icon, category, tool } from '@wordpress/icons';
import CollectionsList from './CollectionsList';

const pulse = (
	<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
		<path
			d="M3 12h4l2.5-6 5 12 2.5-6h4"
			fill="none"
			stroke="currentColor"
			strokeWidth="1.5"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</svg>
);

const SECTIONS = [
	{
		name: 'collections',
		title: __( 'Collections', 'normalized-fields' ),
		icon: category,
	},
	{ name: 'tools', title: __( 'Tools', 'normalized-fields' ), icon: tool },
	{ name: 'health', title: __( 'Health', 'normalized-fields' ), icon: pulse },
];

const DEFAULT_SECTION = SECTIONS[ 0 ].name;

/**
 * The section named in the URL (`?page=nf&tab=tools`), or the first one.
 *
 * @return {string} Section name.
 */
function sectionFromUrl() {
	const tab = new URLSearchParams( window.location.search ).get( 'tab' );
	return SECTIONS.some( ( s ) => s.name === tab ) ? tab : DEFAULT_SECTION;
}

function urlFor( name ) {
	const url = new URL( window.location.href );
	if ( name === DEFAULT_SECTION ) {
		url.searchParams.delete( 'tab' );
	} else {
		url.searchParams.set( 'tab', name );
	}
	return url.pathname + url.search;
}

function Nav( { current, onNavigate } ) {
	return (
		<nav
			className="nf-nav"
			aria-label={ __(
				'Normalized Fields sections',
				'normalized-fields'
			) }
		>
			<ul className="nf-nav__list">
				{ SECTIONS.map( ( section ) => (
					<li key={ section.name }>
						<a
							className="nf-nav__item"
							href={ urlFor( section.name ) }
							aria-current={
								section.name === current ? 'page' : undefined
							}
							onClick={ ( event ) => {
								if (
									event.metaKey ||
									event.ctrlKey ||
									event.shiftKey ||
									event.button !== 0
								) {
									return;
								}
								event.preventDefault();
								onNavigate( section.name );
							} }
						>
							<Icon
								className="nf-nav__icon"
								icon={ section.icon }
								size={ 20 }
							/>
							<span>{ section.title }</span>
						</a>
					</li>
				) ) }
			</ul>
		</nav>
	);
}

function Placeholder( { section } ) {
	return (
		<section className="nf-admin__panel">
			<div className="nf-card nf-empty">
				<Icon
					className="nf-empty__icon"
					icon={ section.icon }
					size={ 32 }
				/>
				<h2 className="nf-empty__title">{ section.title }</h2>
				<p className="nf-empty__text">
					{ __(
						'This screen is not available yet.',
						'normalized-fields'
					) }
				</p>
			</div>
		</section>
	);
}

export default function App() {
	const [ current, setCurrent ] = useState( sectionFromUrl );

	useEffect( () => {
		const onPop = () => setCurrent( sectionFromUrl() );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [] );

	const navigate = useCallback(
		( name ) => {
			if ( name !== current ) {
				window.history.pushState( null, '', urlFor( name ) );
				setCurrent( name );
			}
		},
		[ current ]
	);

	const section = SECTIONS.find( ( s ) => s.name === current );
	const navMount = document.getElementById( 'nf-admin-nav' );
	const nav = <Nav current={ current } onNavigate={ navigate } />;

	return (
		<div className="nf-admin">
			{ navMount ? createPortal( nav, navMount ) : nav }
			{ current === 'collections' ? (
				<CollectionsList />
			) : (
				<Placeholder section={ section } />
			) }
		</div>
	);
}
