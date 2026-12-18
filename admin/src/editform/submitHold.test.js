const test = require( 'node:test' );
const assert = require( 'node:assert' );

/** Minimal form double: records listeners and submits. */
function fakeForm() {
	const listeners = [];
	return {
		listeners,
		submits: 0,
		addEventListener: ( t, fn ) => listeners.push( fn ),
		removeEventListener: ( t, fn ) =>
			listeners.splice( listeners.indexOf( fn ), 1 ),
		requestSubmit() {
			this.submits++;
		},
		submit() {
			this.submits++;
		},
	};
}

const load = () => import( './submitHold.js' );
const event = () => ( { preventDefault() {}, submitter: null } );

test( 'one listener per form, removed with the last hold', async () => {
	const { holdSubmit } = await load();
	const form = fakeForm();
	const a = holdSubmit( form, async () => true );
	const b = holdSubmit( form, async () => true );
	assert.strictEqual( form.listeners.length, 1 );
	a();
	assert.strictEqual( form.listeners.length, 1 );
	b();
	assert.strictEqual( form.listeners.length, 0 );
} );

test( 'resubmits once when every save succeeds', async () => {
	const { holdSubmit } = await load();
	const form = fakeForm();
	holdSubmit( form, async () => true );
	holdSubmit( form, async () => true );
	await form.listeners[ 0 ]( event() );
	assert.strictEqual( form.submits, 1 );
} );

test( 'a failed save blocks the submit and reveals only its own form', async () => {
	const { holdSubmit } = await load();
	const form = fakeForm();
	const revealed = [];
	holdSubmit(
		form,
		async () => true,
		() => revealed.push( 'ok' )
	);
	holdSubmit(
		form,
		async () => false,
		() => revealed.push( 'bad' )
	);
	await form.listeners[ 0 ]( event() );
	assert.strictEqual( form.submits, 0 );
	assert.deepStrictEqual( revealed, [ 'bad' ] );
} );
