import { canRunImport, matchRows } from './contentHelpers';

describe( 'matchRows', () => {
	it( 'lists only types with objects', () => {
		const rows = matchRows( {
			matched: { post: 3, term: 0, user: 0, comment: 0 },
			unmatched: { post: 1, term: 0, user: 0, comment: 0 },
		} );
		expect( rows.map( ( r ) => r.type ) ).toEqual( [ 'post' ] );
		expect( rows[ 0 ].matched ).toBe( 3 );
		expect( rows[ 0 ].unmatched ).toBe( 1 );
	} );
	it( 'copes with an empty report', () => {
		expect( matchRows( null ) ).toEqual( [] );
	} );
} );

describe( 'canRunImport', () => {
	it( 'needs a dry run with values to write', () => {
		expect( canRunImport( { dry_run: true, written: 4 } ) ).toBe( true );
		expect( canRunImport( { dry_run: true, written: 0 } ) ).toBe( false );
		expect( canRunImport( { dry_run: false, written: 4 } ) ).toBe( false );
		expect( canRunImport( null ) ).toBe( false );
	} );
} );
