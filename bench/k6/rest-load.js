// k6 load test for the anonymous nfields/v1 routes. Never loaded by the plugin.
// Run: k6 run -e BASE_URL=http://localhost:8888 bench/k6/rest-load.js
// Scenarios: bootstrap (REST bootstrap plus the collection list; not guard-covered, may be edge-cached on a hosted site),
// list (profile-shaped /query), facets (/facets), cold (varied valid queries that miss caches).
import http from 'k6/http';
import { check } from 'k6';
import { Counter, Trend } from 'k6/metrics';

// 429 and 503 are the specified degradation, not failures; a 308 is a script error.
http.setResponseCallback( http.expectedStatuses( 200, 429, 503 ) );

const BASE = (__ENV.BASE_URL || 'http://localhost:8888').replace(/\/$/, '');
const TYPE = __ENV.POST_TYPE || 'nfields_bench_event';
const FACETS = __ENV.FACETS || 'categories';
const RATE = Number(__ENV.RATE || 5);
const DURATION = __ENV.DURATION || '60s';
const PREFIX = __ENV.REST_PREFIX || '/wp-json';

const degraded = new Counter('nfields_degraded_503');
const limited = new Counter('nfields_limited_429');
const facetTime = new Trend('nfields_facets_ms', true);
const bootTime = new Trend('nfields_bootstrap_ms', true);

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

const url = ( route, qs ) => `${ BASE }${ PREFIX }/nfields/v1/${ route }/${ TYPE }?${ qs }`;

function run( res, trend ) {
	if ( res.status === 503 ) degraded.add( 1 );
	if ( res.status === 429 ) limited.add( 1 );
	if ( trend && res.status === 200 && ! res.headers[ 'X-Nfields-Degraded' ] ) trend.add( res.timings.duration );
	check( res, { '200, 429 or 503 (no redirect)': ( r ) => [ 200, 429, 503 ].includes( r.status ) } );
}

// Cache variation uses valid parameter values only: the early guard refuses unknown parameters
// and redirects (308) any non-canonical URL. URLs below have sorted keys, no default values and
// encoded brackets and commas. Range values must align with the collection profile's buckets.
const rnd = ( n ) => Math.floor( Math.random() * n );
const get = ( u ) => http.get( u, { redirects: 0 } );

export function bootstrap() {
	run( get( `${ BASE }${ PREFIX }/nfields/v1/collections` ), bootTime );
}

export function list() {
	// per_page 11..100 (10 is the default and is omitted from canonical URLs).
	run( get( url( 'query', `per_page=${ 11 + rnd( 90 ) }` ) ) );
}

export function facets() {
	run( get( url( 'facets', `facets=${ FACETS }&where%5Bprice%5D%5Bgte%5D=${ rnd( 10 ) * 10 }` ) ), facetTime );
}

export function cold() {
	const lo = rnd( 9 ) * 10;
	run( get( url( 'query', `count=none&per_page=${ 11 + rnd( 90 ) }&where%5Bprice%5D%5Bbetween%5D=${ lo }%2C${ lo + 10 }` ) ) );
}
