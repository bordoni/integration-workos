import { afterEach, beforeEach, expect, mock, spyOn, test } from 'bun:test';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { isBehind, majorMinor, run, setTested, testedUpTo } from './wp-tested';

test( 'versions compare as numbers, by major.minor', () => {
	expect( isBehind( '6.9', '7.2' ) ).toBe( true );
	expect( isBehind( '7.2', '7.10' ) ).toBe( true );
	expect( isBehind( '7.2', '7.2' ) ).toBe( false );
	expect( isBehind( '7.3', '7.2' ) ).toBe( false );
	expect( majorMinor( '7.2.1' ) ).toBe( '7.2' );
	for ( const bad of [ '', '7', '7.3-RC1', '7.2.1-RC1', '7.2.1foo' ] ) {
		expect( majorMinor( bad ) ).toBeNull();
	}
} );

test( 'only a valid line in the readme header counts', () => {
	const readme = '=== Plugin ===\r\nTested up to: 6.9.1\r\nStable tag: 1.1.0\r\n';
	expect( testedUpTo( readme ) ).toBe( '6.9' );
	expect( setTested( readme, '7.2' ) ).toBe( '=== Plugin ===\r\nTested up to: 7.2\r\nStable tag: 1.1.0\r\n' );
	expect( testedUpTo( '=== Plugin ===\nTested up to: 6.9 (beta)\n' ) ).toBeNull();
	expect( testedUpTo( '=== Plugin ===\r\nStable tag: 1.1.0\r\n\r\nDescription.\r\nTested up to: 7.2\r\n' ) ).toBeNull();
} );

const STALE = '=== Plugin ===\nTested up to: 6.9\n';
let dir: string;
let readme: string;
let fetchSpy: ReturnType< typeof spyOn >;

beforeEach( () => {
	dir = mkdtempSync( join( tmpdir(), 'wp-tested-' ) );
	readme = join( dir, 'readme.txt' );
	writeFileSync( readme, STALE );
	spyOn( console, 'log' ).mockImplementation( () => {} );
	spyOn( console, 'error' ).mockImplementation( () => {} );
	fetchSpy = spyOn( globalThis, 'fetch' );
} );
afterEach( () => {
	rmSync( dir, { recursive: true } );
	mock.restore();
} );

test( 'a stale readme fails, --fix updates it, then it passes', async () => {
	fetchSpy.mockImplementation( async () => Response.json( { offers: [ { current: '7.2.1' } ] } ) );
	expect( await run( [ '--readme', readme ] ) ).toBe( 1 );
	expect( readFileSync( readme, 'utf8' ) ).toBe( STALE );
	expect( await run( [ '--readme', readme, '--fix' ] ) ).toBe( 0 );
	expect( readFileSync( readme, 'utf8' ) ).toBe( '=== Plugin ===\nTested up to: 7.2\n' );
	expect( await run( [ '--readme', readme ] ) ).toBe( 0 );
} );

test( 'an unknown WordPress version is a failure and changes nothing', async () => {
	for ( const reply of [
		async () => new Response( '', { status: 500 } ),
		async () => new Response( 'not json' ),
		async () => Response.json( { offers: [] } ),
		async () => Promise.reject( new Error( 'offline' ) ),
	] ) {
		fetchSpy.mockImplementation( reply );
		expect( await run( [ '--readme', readme, '--fix' ] ) ).toBe( 1 );
	}
	expect( readFileSync( readme, 'utf8' ) ).toBe( STALE );
} );
