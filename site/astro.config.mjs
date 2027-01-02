import { readFileSync } from 'node:fs';
import { defineConfig } from 'astro/config';
import starlight from '@astrojs/starlight';
import exquisitus from 'starlight-theme-exquisitus';
import linksValidator from 'starlight-links-validator';

const site = JSON.parse( readFileSync( new URL( './src/generated/site.json', import.meta.url ), 'utf8' ) );
const groups = site.groups.map( ( g ) => ( { label: g.label, items: g.pages } ) );
// The examples come right after the first group of the wiki's own sidebar.
groups.splice( 1, 0, { label: 'Examples', items: [ { autogenerate: { directory: 'examples' } } ] } );
groups.push( { label: 'Articles', items: [ { autogenerate: { directory: 'articles' } } ] } );

// The picture link previews show; the address must be absolute.
const image = 'https://normalized-fields.com/og.png';
const head = [
	{ tag: 'meta', attrs: { property: 'og:image', content: image } },
	{ tag: 'meta', attrs: { property: 'og:image:type', content: 'image/png' } },
	{ tag: 'meta', attrs: { property: 'og:image:width', content: '1200' } },
	{ tag: 'meta', attrs: { property: 'og:image:height', content: '630' } },
	{ tag: 'meta', attrs: { property: 'og:image:alt', content: 'Normalized Fields logo' } },
	{ tag: 'meta', attrs: { name: 'twitter:image', content: image } },
];

export default defineConfig( {
	site: 'https://normalized-fields.com',
	integrations: [
		starlight( {
			title: 'Normalized Fields',
			logo: { src: './src/assets/logo-dark.svg', alt: '' },
			favicon: '/favicon.svg',
			head,
			social: [ { icon: 'github', label: 'GitHub', href: 'https://github.com/gentecsys/normalized-fields' } ],
			sidebar: groups,
			routeMiddleware: './src/route-data.mjs',
			customCss: [ './src/styles/brand.css' ],
			components: {
				ThemeProvider: './src/components/ThemeProvider.astro',
				ThemeSelect: './src/components/ThemeSelect.astro',
				SiteTitle: './src/components/SiteTitle.astro',
				Banner: './src/components/Banner.astro',
				Footer: './src/components/Footer.astro',
			},
			expressiveCode: { themes: [ 'vitesse-dark' ] },
			plugins: [ exquisitus(), linksValidator() ],
		} ),
	],
} );
