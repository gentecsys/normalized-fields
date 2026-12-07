// k6 load test for the anonymous nf/v1 routes. Never loaded by the plugin.
// Run: k6 run -e BASE_URL=http://localhost:8888 bench/k6/rest-load.js
// Scenarios: bootstrap (cache-busted request with no query, measures plugin boot),
// list (profile-shaped /query), facets (/facets), cold (varied valid queries that miss caches).
import http from 'k6/http';
import { check } from 'k6';
import { Counter, Trend } from 'k6/metrics';

const BASE = (__ENV.BASE_URL || 'http://localhost:8888').replace(/\/$/, '');
const TYPE = __ENV.POST_TYPE || 'nf_bench_event';
const FACETS = __ENV.FACETS || 'categories';
const RATE = Number(__ENV.RATE || 5);
const DURATION = __ENV.DURATION || '60s';
const PREFIX = __ENV.REST_PREFIX || '/wp-json';

const degraded = new Counter('nf_degraded_503');
const limited = new Counter('nf_limited_429');
const facetTime = new Trend('nf_facets_ms', true);
const bootTime = new Trend('nf_bootstrap_ms', true);

function scenario(exec) {
	return {
		executor: 'constant-arrival-rate',
		rate: RATE,
		timeUnit: '1s',
		duration: DURATION,
		preAllocatedVUs: 10,
		maxVUs: 50,
		exec,
	};
}

export const options = {
	scenarios: {
		bootstrap: scenario('bootstrap'),
		list: scenario('list'),
		facets: scenario('facets'),
		cold: scenario('cold'),
	},
	thresholds: {
		http_req_failed: [ 'rate<0.01' ],
		'http_req_duration{scenario:list}': [ 'p(95)<1500' ],
		'http_req_duration{scenario:facets}': [ 'p(95)<2500' ],
	},
	summaryTrendStats: [ 'avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max' ],
};

const url = ( route, qs ) => `${ BASE }${ PREFIX }/nf/v1/${ route }/${ TYPE }?${ qs }`;

function run( res, trend ) {
	if ( res.status === 503 ) degraded.add( 1 );
	if ( res.status === 429 ) limited.add( 1 );
	if ( trend ) trend.add( res.timings.duration );
	check( res, { 'ok or degraded as specified': ( r ) => [ 200, 429, 503 ].includes( r.status ) } );
}

// A cache-busting parameter changes the full-page cache key but not the query.
const bust = () => `_b=${ Math.random().toString( 36 ).slice( 2 ) }`;

export function bootstrap() {
	run( http.get( `${ BASE }${ PREFIX }/nf/v1/collections?${ bust() }` ), bootTime );
}

export function list() {
	run( http.get( url( 'query', `per_page=20&count=capped&${ bust() }` ) ) );
}

export function facets() {
	run( http.get( url( 'facets', `facets=${ FACETS }&${ bust() }` ) ), facetTime );
}

export function cold() {
	const lo = Math.floor( Math.random() * 90 );
	run( http.get( url( 'query', `where[price][between]=${ lo },${ lo + 10 }&per_page=10&count=none&${ bust() }` ) ) );
}
