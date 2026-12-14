import { expect, test } from 'bun:test';
import { isBehind, majorMinor, setTested, testedUpTo } from './wp-tested';

test( 'versions compare as numbers, by major.minor', () => {
	expect( isBehind( '6.9', '7.2' ) ).toBe( true );
	expect( isBehind( '7.2', '7.10' ) ).toBe( true );
	expect( isBehind( '7.2', '7.2' ) ).toBe( false );
	expect( isBehind( '7.3', '7.2' ) ).toBe( false );
	expect( majorMinor( '7.2.1' ) ).toBe( '7.2' );
	expect( majorMinor( '7' ) ).toBeNull();
	expect( majorMinor( '7.3-RC1' ) ).toBeNull();
} );

test( 'only the Tested up to line changes', () => {
	const readme = '=== Plugin ===\r\nTested up to: 6.9.1\r\nStable tag: 1.1.0\r\n';
	expect( testedUpTo( readme ) ).toBe( '6.9' );
	expect( setTested( readme, '7.2' ) ).toBe( '=== Plugin ===\r\nTested up to: 7.2\r\nStable tag: 1.1.0\r\n' );
	expect( testedUpTo( 'Stable tag: 1.1.0\n' ) ).toBeNull();
} );
