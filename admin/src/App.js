import {
	createPortal,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Icon,
	category,
	cog,
	connection,
	page,
	postList,
	tag,
	tool,
} from '@wordpress/icons';
import CollectionsList from './CollectionsList';
import CollectionBuilder from './CollectionBuilder';
import NoticeBar from './NoticeBar';
import OptionsPageEditor from './optionspages/OptionsPageEditor';
import OptionsPagesScreen from './optionspages/OptionsPagesScreen';
import PostTypeEditor from './posttypes/PostTypeEditor';
import PostTypesScreen from './posttypes/PostTypesScreen';
import TaxonomiesScreen from './taxonomies/TaxonomiesScreen';
import TaxonomyEditor from './taxonomies/TaxonomyEditor';
import SettingsScreen from './settings/SettingsScreen';
import ToastRegion from './toasts/ToastRegion';
import ToolsScreen from './tools/ToolsScreen';
import HealthScreen from './health/HealthScreen';
import BackendScreen from './backend/BackendScreen';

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
	{
		name: 'options-pages',
		title: __( 'Options pages', 'normalized-fields' ),
		icon: page,
		standaloneOnly: true,
	},
	{
		name: 'post-types',
		title: __( 'Post types', 'normalized-fields' ),
		icon: postList,
		standaloneOnly: true,
	},
	{
		name: 'taxonomies',
		title: __( 'Taxonomies', 'normalized-fields' ),
		icon: tag,
		standaloneOnly: true,
	},
	{ name: 'tools', title: __( 'Tools', 'normalized-fields' ), icon: tool },
	{
		name: 'settings',
		title: __( 'Settings', 'normalized-fields' ),
		icon: cog,
	},
	{ name: 'health', title: __( 'Health', 'normalized-fields' ), icon: pulse },
	{
		name: 'backend',
		title: __( 'Backend', 'normalized-fields' ),
		icon: connection,
	},
];

const DEFAULT_SECTION = SECTIONS[ 0 ].name;

/**
 * The section named in the URL (`?page=nfields&tab=tools`), or the first one.
 *
 * @return {string} Section name.
 */
function sectionFromUrl() {
	const tab = new URLSearchParams( window.location.search ).get( 'tab' );
	return SECTIONS.some( ( s ) => s.name === tab ) ? tab : DEFAULT_SECTION;
}

// Sections with an edit page: the address parameter naming the open item, and what it may hold.
const ITEMS = {
	collections: { param: 'collection', pattern: /^(new|group_[a-z0-9_]+)$/ },
	'options-pages': {
		param: 'options_page',
		pattern: /^(\.new|[a-z0-9_-]+)$/,
	},
	// Not `post_type`: WordPress reads that on admin pages and would switch the highlighted menu.
	'post-types': { param: 'nfields_post_type', pattern: /^[a-z0-9_-]{1,20}$/ },
	taxonomies: { param: 'nfields_taxonomy', pattern: /^[a-z0-9_-]{1,32}$/ },
};

/**
 * The item open in the section's edit page (`?collection=group_x`, `?tab=options-pages&options_page=x`), or an empty string.
 *
 * @return {string} Collection key or options page slug.
 */
function itemFromUrl() {
	const { param, pattern } = ITEMS[ sectionFromUrl() ] ?? {};
	const key = param
		? new URLSearchParams( window.location.search ).get( param )
		: '';
	return key && pattern.test( key ) ? key : '';
}

function urlFor( name, item = '' ) {
	const url = new URL( window.location.href );
	if ( name === DEFAULT_SECTION ) {
		url.searchParams.delete( 'tab' );
	} else {
		url.searchParams.set( 'tab', name );
	}
	Object.entries( ITEMS ).forEach( ( [ section, { param } ] ) => {
		if ( item && name === section ) {
			url.searchParams.set( param, item );
		} else {
			url.searchParams.delete( param );
		}
	} );
	return url.pathname + url.search;
}

function Nav( { current, onNavigate } ) {
	return (
		<nav
			className="nfields-nav"
			aria-label={ __(
				'Normalized Fields sections',
				'normalized-fields'
			) }
		>
			<ul className="nfields-nav__list">
				{ SECTIONS.filter(
					( section ) =>
						! section.standaloneOnly ||
						window.nfieldsAdmin?.collectionsEditable
				).map( ( section ) => (
					<li key={ section.name }>
						<a
							className="nfields-nav__item"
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
								className="nfields-nav__icon"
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
		<section className="nfields-admin__panel">
			<div className="nfields-card nfields-empty">
				<Icon
					className="nfields-empty__icon"
					icon={ section.icon }
					size={ 32 }
				/>
				<h2 className="nfields-empty__title">{ section.title }</h2>
				<p className="nfields-empty__text">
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
	const [ item, setItem ] = useState( itemFromUrl );
	const dirty = useRef( false );
	const shown = useRef( { section: current, item } );
	shown.current = { section: current, item };

	const leave = useCallback(
		() =>
			! dirty.current ||
			// eslint-disable-next-line no-alert
			window.confirm(
				__(
					'You have unsaved changes. Leave without saving?',
					'normalized-fields'
				)
			),
		[]
	);

	useEffect( () => {
		const onPop = () => {
			if ( dirty.current && ! leave() ) {
				// Stay on the builder: put the address back.
				window.history.pushState(
					null,
					'',
					urlFor( shown.current.section, shown.current.item )
				);
				return;
			}
			dirty.current = false;
			setCurrent( sectionFromUrl() );
			setItem( itemFromUrl() );
		};
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ leave ] );

	const navigate = useCallback(
		( name, key = '', replace = false ) => {
			if ( name === current && key === item ) {
				return;
			}
			if ( ! replace && ! leave() ) {
				return;
			}
			dirty.current = false;
			window.history[ replace ? 'replaceState' : 'pushState' ](
				null,
				'',
				urlFor( name, key )
			);
			setCurrent( name );
			setItem( key );
		},
		[ current, item, leave ]
	);

	const setDirty = useCallback( ( value ) => {
		dirty.current = value;
	}, [] );

	const section = SECTIONS.find( ( s ) => s.name === current );
	const navMount = document.getElementById( 'nfields-admin-nav' );
	const nav = <Nav current={ current } onNavigate={ navigate } />;

	// Screen-level messages, shown as bars under the nav.
	const notices = [];
	const readOnly =
		current === 'collections' && ! window.nfieldsAdmin?.collectionsEditable;
	const fieldGroups = {
		label: __( 'Go to field groups', 'normalized-fields' ),
		href: 'edit.php?post_type=acf-field-group',
	};
	if ( window.nfieldsAdmin?.bridge ) {
		notices.push(
			<NoticeBar
				key="bridge"
				id="nfields-notice-bridge"
				action={ readOnly ? fieldGroups : undefined }
			>
				<strong>{ __( 'Bridge mode.', 'normalized-fields' ) }</strong>{ ' ' }
				{ __(
					'ACF or Secure Custom Fields is active, so Normalized Fields runs beside it to port your existing field groups and their values. Bridge mode is for porting, not a performance mode: run Normalized Fields on its own for full speed.',
					'normalized-fields'
				) }
				{ readOnly &&
					' ' +
						__(
							'Until then, collections are created and edited in ACF or Secure Custom Fields.',
							'normalized-fields'
						) }
			</NoticeBar>
		);
	} else if ( readOnly ) {
		notices.push(
			<NoticeBar
				key="read-only"
				id="nfields-notice-collections-read-only"
				action={ fieldGroups }
			>
				{ __(
					'Collections cannot be added here while ACF or Secure Custom Fields is active: create and edit field groups there, and Normalized Fields picks them up.',
					'normalized-fields'
				) }
			</NoticeBar>
		);
	}

	let screen = <Placeholder section={ section } />;
	if ( current === 'collections' ) {
		screen = item ? (
			<CollectionBuilder
				key={ item }
				collection={ item }
				onBack={ () => navigate( 'collections' ) }
				onSaved={ ( key ) => navigate( 'collections', key, true ) }
				onDirty={ setDirty }
			/>
		) : (
			<CollectionsList
				onOpen={ ( key ) => navigate( 'collections', key ) }
			/>
		);
	}

	if ( current === 'options-pages' ) {
		screen = item ? (
			<OptionsPageEditor
				key={ item }
				slug={ item }
				onBack={ () => navigate( 'options-pages' ) }
				onSaved={ ( slug ) => navigate( 'options-pages', slug, true ) }
				onDirty={ setDirty }
			/>
		) : (
			<OptionsPagesScreen
				onOpen={ ( slug ) => navigate( 'options-pages', slug ) }
			/>
		);
	}

	if ( current === 'post-types' ) {
		screen = item ? (
			<PostTypeEditor
				key={ item }
				typeKey={ item }
				onBack={ () => navigate( 'post-types' ) }
				onSaved={ ( key ) => navigate( 'post-types', key, true ) }
				onDirty={ setDirty }
			/>
		) : (
			<PostTypesScreen
				onOpen={ ( key ) => navigate( 'post-types', key ) }
			/>
		);
	}

	if ( current === 'taxonomies' ) {
		screen = item ? (
			<TaxonomyEditor
				key={ item }
				taxKey={ item }
				onBack={ () => navigate( 'taxonomies' ) }
				onDirty={ setDirty }
			/>
		) : (
			<TaxonomiesScreen
				onOpen={ ( key ) => navigate( 'taxonomies', key ) }
			/>
		);
	}

	if ( current === 'tools' ) {
		screen = <ToolsScreen />;
	}

	if ( current === 'settings' ) {
		screen = <SettingsScreen />;
	}

	if ( current === 'health' ) {
		screen = <HealthScreen />;
	}

	if ( current === 'backend' ) {
		screen = <BackendScreen />;
	}

	return (
		<>
			{ notices.length > 0 && (
				<div className="nfields-notice-bars">{ notices }</div>
			) }
			<ToastRegion />
			<div className="nfields-admin">
				{ navMount ? createPortal( nav, navMount ) : nav }
				{ screen }
			</div>
		</>
	);
}
