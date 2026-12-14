/**
 * Compare `Tested up to` in readme.txt with the current WordPress release.
 *
 *   bun tools/wp-tested.ts                   fail when the readme is behind
 *   bun tools/wp-tested.ts --fix             set it to the current major.minor
 *   bun tools/wp-tested.ts --readme <path>   check another readme.txt
 *
 * Run it for every release (`bun run check:wp-tested`). svn-deploy.yml runs it
 * on the built ZIP before it ships a stable version. It also fails when
 * api.wordpress.org can't be reached: an unknown version isn't a pass.
 */

import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const API = 'https://api.wordpress.org/core/version-check/1.7/';
const TESTED = /^(Tested up to:[ \t]*)(\S+)/im;

/** `7.2.1` → `7.2`; null when it isn't a version. */
export function majorMinor( version: string ): string | null {
	return version.match( /^\d+\.\d+(?=$|\.\d)/ )?.[ 0 ] ?? null;
}

/** The readme's `Tested up to` as major.minor; null when missing or malformed. */
export function testedUpTo( readme: string ): string | null {
	return majorMinor( readme.match( TESTED )?.[ 2 ] ?? '' );
}

export function isBehind( tested: string, current: string ): boolean {
	const [ major, minor ] = tested.split( '.' ).map( Number );
	const [ currentMajor, currentMinor ] = current.split( '.' ).map( Number );
	return major < currentMajor || ( major === currentMajor && minor < currentMinor );
}

export function setTested( readme: string, version: string ): string {
	return readme.replace( TESTED, ( _, label ) => label + version );
}

async function currentWordPress(): Promise< string > {
	const response = await fetch( API, { signal: AbortSignal.timeout( 15_000 ) } );
	if ( ! response.ok ) {
		throw new Error( `HTTP ${ response.status }` );
	}
	const data = ( await response.json() ) as { offers?: { current?: string }[] };
	const version = majorMinor( data.offers?.[ 0 ]?.current ?? '' );
	if ( ! version ) {
		throw new Error( 'no version in the response' );
	}
	return version;
}

function fail( message: string ): never {
	console.error( `✗ ${ message }` );
	process.exit( 1 );
}

if ( import.meta.main ) {
	const args = process.argv.slice( 2 );
	const readmeArg = args.indexOf( '--readme' );
	if ( readmeArg !== -1 && ! args[ readmeArg + 1 ] ) {
		fail( '--readme needs a path.' );
	}
	const file = readmeArg === -1 ? resolve( import.meta.dir, '..', 'readme.txt' ) : args[ readmeArg + 1 ];
	const readme = readFileSync( file, 'utf8' );

	const tested = testedUpTo( readme );
	if ( ! tested ) {
		fail( `No valid "Tested up to:" line in ${ file }.` );
	}

	const current = await currentWordPress().catch( ( error: Error ) =>
		fail( `Couldn't get the current WordPress version from ${ API } (${ error.message }), so "Tested up to: ${ tested }" is unchecked. Try again.` )
	);

	if ( ! isBehind( tested, current ) ) {
		console.log( `✓ Tested up to: ${ tested } (current WordPress: ${ current }).` );
	} else if ( args.includes( '--fix' ) ) {
		writeFileSync( file, setTested( readme, current ) );
		console.log( `✓ Tested up to: ${ tested } → ${ current }. Confirm the plugin runs on WordPress ${ current } before you ship it.` );
	} else {
		fail( `readme.txt says "Tested up to: ${ tested }", but WordPress ${ current } is out. Confirm the plugin runs on it, then run \`bun run check:wp-tested --fix\`.` );
	}
}
